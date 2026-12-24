<?php
/**
 * One browser connection. Runs the same agent loop chat.php used to run
 * (OpenAI -> MCP tools -> OpenAI ...), but over a single OpenAI WebSocket per
 * turn so the user can steer the model while it is still working.
 *
 * Events sent to the browser: token, activity, steer, error, done.
 *
 * Each session runs in its own OpenSwoole coroutine (see run()). Reader
 * coroutines push browser messages and OpenAI events into one channel, and
 * run() handles them one at a time, so the turn state below is never touched
 * by two coroutines at once. Slow calls (MCP over curl, the OpenAI connect)
 * pause only this session.
 */
use OpenSwoole\Coroutine;
use OpenSwoole\Coroutine\Channel;

class AgentSession
{
    private const INSTRUCTIONS = 'Use available tools when needed.

            When an MCP tool is needed:
            - First call report_progress with a short, context-specific title and description.
            - Wait for the report_progress result.
            - Then call the required MCP tool.
            - After receiving the tool result, report another meaningful progress update if needed.

            Never claim a tool was used unless it was actually called.

            Explain results clearly.';

    private const MAX_ROUNDS = 20;

    /** @var Channel queue of [source, turn, raw message or null when that socket closed] */
    private Channel $events;
    private int $turn = 0;                // tags OpenAI events so a finished turn's are ignored

    // State of the current turn (reset by endTurn()).
    private ?WebSocket $openai = null;
    private ?McpClient $mcp = null;
    private array $tools = [];
    private int $round = 0;
    private ?string $responseId = null;   // latest response id, used for steering and tool results
    private bool $responding = false;     // true between response.created and its end
    private bool $wroteText = false;      // current response already streamed some text
    private bool $awaitingContinuation = false; // finished, but OpenAI will continue with a steer

    // Steering bookkeeping: browser ids are echoed back so the UI can update each bubble.
    private array $heldSteers = [];       // [[id, text]] waiting for a response to steer
    private array $sentSteers = [];       // browser ids sent to OpenAI, awaiting accepted/failed
    private array $acceptedSteers = [];   // OpenAI steer id => [browser id, targeted response id]

    public function __construct(public WebSocket $browser, private array $config)
    {
    }

    /** Handle this browser connection until it closes. Call inside a coroutine. */
    public function run(): void
    {
        $this->events = new Channel(256);
        $this->listen($this->browser, 'browser', 0);

        while (true) {
            [$source, $turn, $raw] = $this->events->pop();

            if ($source === 'browser') {
                if ($raw === null) {
                    break;      // the browser went away
                }
                $this->handle(fn() => $this->onBrowserMessage(json_decode($raw, true) ?? []));
                continue;
            }

            if ($turn !== $this->turn || !$this->openai) {
                continue;       // left over from a turn that already ended
            }
            $this->handle(function () use ($raw) {
                if ($raw === null) {
                    throw new RuntimeException('The connection to OpenAI was closed.');
                }
                $this->onOpenAiEvent(json_decode($raw, true) ?? []);
            });
        }

        $this->endTurn();
        $this->events->close();     // readers still pushing give up instead of waiting
        $this->browser->close();
    }

    /** Start a coroutine that forwards a socket's messages to run(). */
    private function listen(WebSocket $socket, string $source, int $turn): void
    {
        Coroutine::create(function () use ($socket, $source, $turn) {
            while (!$socket->closed) {
                foreach ($socket->read() as $raw) {
                    if (!$this->events->push([$source, $turn, $raw])) {
                        return;     // session finished
                    }
                }
            }
            $this->events->push([$source, $turn, null]);
        });
    }

    private function handle(callable $handler): void
    {
        try {
            $handler();
        } catch (Throwable $e) {
            $this->send('error', ['message' => $e->getMessage()]);
            $this->endTurn();
        }
    }

    // ---------------------------------------------------------------- browser

    private function onBrowserMessage(array $message): void
    {
        $type = $message['type'] ?? '';
        $text = trim((string)($message['message'] ?? ''));

        if ($type === 'chat') {
            $this->startTurn($text);
            return;
        }

        if ($type === 'steer') {
            $id = (string)($message['id'] ?? '');
            if (!$this->openai) {
                $this->send('steer', ['id' => $id, 'status' => 'failed', 'message' => 'The answer had already finished.']);
            } elseif ($text !== '') {
                $this->heldSteers[] = [$id, $text];
                $this->flushSteers();
            }
        }
    }

    private function startTurn(string $message): void
    {
        if ($this->openai) {
            $this->send('error', ['message' => 'Please wait for the current answer to finish.']);
            return;
        }
        if ($message === '') {
            $this->send('error', ['message' => 'Please enter a message.']);
            return;
        }
        if (!$this->config['openai_key'] || !$this->config['model'] || !$this->config['mcp_token']) {
            $this->send('error', ['message' => 'Configure OpenAI and MCP credentials in backend/.env.']);
            return;
        }

        $this->mcp = new McpClient($this->config['mcp_url'], $this->config['mcp_token']);
        $this->tools = $this->buildTools($this->mcp->listTools());
        $this->openai = WebSocket::connect($this->config['openai_ws_url'], [
            'Authorization: Bearer ' . $this->config['openai_key'],
        ]);
        $this->listen($this->openai, 'openai', ++$this->turn);

        $this->createResponse([['role' => 'user', 'content' => $message]]);
    }

    // ----------------------------------------------------------------- OpenAI

    private function onOpenAiEvent(array $event): void
    {
        switch ($event['type'] ?? '') {
            case 'response.created':
                $this->responseId = $event['response']['id'] ?? $this->responseId;
                if ($this->acceptedSteers && $this->wroteText) {
                    $this->send('token', ['text' => "\n\n"]);   // a steered continuation starts a new paragraph
                }
                $this->responding = true;
                $this->wroteText = false;
                $this->awaitingContinuation = false;
                // Steers accepted for an earlier response are now part of this one.
                foreach ($this->acceptedSteers as $steerId => [, $target]) {
                    if ($target !== $this->responseId) {
                        unset($this->acceptedSteers[$steerId]);
                    }
                }
                $this->flushSteers();
                break;

            case 'response.output_text.delta':
                $this->wroteText = true;
                $this->send('token', ['text' => $event['delta'] ?? '']);
                break;

            case 'response.steer.accepted':
                $browserId = array_shift($this->sentSteers);
                $steer = $event['steer'] ?? [];
                $this->acceptedSteers[$steer['id'] ?? uniqid()] = [$browserId, $steer['previous_response_id'] ?? null];
                $this->send('steer', ['id' => $browserId, 'status' => 'accepted']);
                break;

            case 'response.steer.failed':
                $steerId = $event['steer']['id'] ?? '';
                if (isset($this->acceptedSteers[$steerId])) {
                    $browserId = $this->acceptedSteers[$steerId][0];
                    unset($this->acceptedSteers[$steerId]);
                } else {
                    $browserId = array_shift($this->sentSteers);
                }
                $this->send('steer', [
                    'id' => $browserId,
                    'status' => 'failed',
                    'message' => $event['error']['message'] ?? 'The update could not be applied.',
                ]);
                if ($this->awaitingContinuation && !$this->acceptedSteers) {
                    $this->send('done', ['message' => 'completed']);
                    $this->endTurn();   // nothing left to continue with
                }
                break;

            case 'response.incomplete':
                $this->responding = false;
                if (($event['response']['incomplete_details']['reason'] ?? '') === 'steered') {
                    break;  // expected: OpenAI continues automatically with the user's update
                }
                throw new RuntimeException($event['response']['incomplete_details']['reason'] ?? 'OpenAI response was incomplete.');

            case 'response.completed':
                $this->responding = false;
                $this->onResponseCompleted($event['response'] ?? []);
                break;

            case 'response.failed':
            case 'error':
                throw new RuntimeException(
                    $event['response']['error']['message']
                    ?? $event['error']['message']
                    ?? $event['message']
                    ?? 'OpenAI streaming failed.'
                );
        }
    }

    private function onResponseCompleted(array $response): void
    {
        $calls = array_values(array_filter(
            $response['output'] ?? [],
            fn($item) => ($item['type'] ?? '') === 'function_call'
        ));

        if (!$calls) {
            if ($this->acceptedSteers) {
                $this->awaitingContinuation = true;   // OpenAI continues with the update
                return;
            }
            if ($this->heldSteers) {
                $this->createResponse($this->takeHeldSteersAsInput(), $response['id'] ?? null);
                return;
            }
            $this->send('done', ['message' => 'completed']);
            $this->endTurn();
            return;
        }

        if (++$this->round > self::MAX_ROUNDS) {
            throw new RuntimeException('Maximum function-call rounds exceeded.');
        }

        $outputs = array_map(fn($call) => $this->runTool($call), $calls);

        // Accepted steers are added by OpenAI automatically, so they are not repeated here.
        $this->acceptedSteers = [];
        $this->createResponse(
            array_merge($outputs, $this->takeHeldSteersAsInput()),
            $response['id'] ?? null
        );
    }

    private function createResponse(array $input, ?string $previousResponseId = null): void
    {
        $this->responding = false;
        $this->openai->sendJson(array_filter([
            'type' => 'response.create',
            'model' => $this->config['model'],
            'previous_response_id' => $previousResponseId,
            'input' => $input,
            'tools' => $this->tools,
            'instructions' => self::INSTRUCTIONS,
            'reasoning' => ['effort' => $this->config['reasoning_effort']],
            'parallel_tool_calls' => false,
        ], fn($value) => $value !== null));
    }

    /** Send held steering messages once a response is running. */
    private function flushSteers(): void
    {
        if (!$this->responding || !$this->responseId) {
            return;     // sent when the next response starts
        }
        foreach ($this->heldSteers as [$id, $text]) {
            $this->openai->sendJson([
                'type' => 'response.steer',
                'previous_response_id' => $this->responseId,
                'input' => $text,
            ]);
            $this->sentSteers[] = $id;
        }
        $this->heldSteers = [];
    }

    /** Messages that arrived between responses become normal user input. */
    private function takeHeldSteersAsInput(): array
    {
        $input = [];
        foreach ($this->heldSteers as [$id, $text]) {
            $input[] = ['role' => 'user', 'content' => $text];
            $this->send('steer', ['id' => $id, 'status' => 'accepted']);
        }
        $this->heldSteers = [];
        return $input;
    }

    // ------------------------------------------------------------------ tools

    private function runTool(array $call): array
    {
        $args = json_decode($call['arguments'] ?? '{}', true);
        if (!is_array($args)) {
            throw new RuntimeException('Invalid function arguments received from OpenAI.');
        }

        // Handle OpenAI-generated progress updates.
        if ($call['name'] === 'report_progress') {
            $this->send('activity', [
                'title' => $args['title'] ?? 'Working',
                'description' => $args['description'] ?? '',
                'status' => 'running',
            ]);
            return [
                'type' => 'function_call_output',
                'call_id' => $call['call_id'],
                'output' => 'Progress update displayed successfully.',
            ];
        }

        // Execute MCP tool. A failure is returned to the model as the
        // tool's output so it can retry or explain, instead of ending the chat.
        try {
            $result = $this->mcp->callTool($call['name'], $args);
        } catch (Throwable $e) {
            error_log("MCP tool '{$call['name']}' failed: " . $e->getMessage());
            $result = [
                'isError' => true,
                'error' => "Tool '{$call['name']}' failed: " . $e->getMessage(),
            ];
        }

        return [
            'type' => 'function_call_output',
            'call_id' => $call['call_id'],
            'output' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function buildTools(array $mcpTools): array
    {
        $tools = [];
        foreach ($mcpTools as $tool) {
            $schema = $tool['inputSchema'] ?? [];
            if (empty($schema['properties'])) {
                $schema['properties'] = new stdClass();
                $schema['additionalProperties'] = false;
            }
            $tools[] = [
                'type' => 'function',
                'name' => $tool['name'],
                'description' => $tool['description'] ?? $tool['name'],
                'parameters' => $schema,
            ];
        }

        $tools[] = [
            'type' => 'function',
            'name' => 'report_progress',
            'description' => 'Report a meaningful progress update to the user. Use this during important stages of the task.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'title' => [
                        'type' => 'string',
                        'description' => 'A short title describing the current activity.',
                    ],
                    'description' => [
                        'type' => 'string',
                        'description' => 'A brief explanation of what is happening.',
                    ],
                ],
                'required' => ['title', 'description'],
                'additionalProperties' => false,
            ],
        ];

        return $tools;
    }

    // ---------------------------------------------------------------- helpers

    private function send(string $event, array $data): void
    {
        $this->browser->sendJson(['event' => $event, 'data' => $data]);
    }

    private function endTurn(): void
    {
        // Anything not yet confirmed can no longer be applied.
        foreach (array_merge(array_column($this->heldSteers, 0), $this->sentSteers) as $id) {
            $this->send('steer', ['id' => $id, 'status' => 'failed', 'message' => 'The answer had already finished.']);
        }

        $this->openai?->close();
        $this->openai = null;
        $this->mcp = null;
        $this->tools = [];
        $this->round = 0;
        $this->responseId = null;
        $this->responding = false;
        $this->awaitingContinuation = false;
        $this->heldSteers = $this->sentSteers = $this->acceptedSteers = [];
    }
}
