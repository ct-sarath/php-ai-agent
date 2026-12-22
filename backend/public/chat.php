<?php
require __DIR__ . '/../src/helpers.php';
$config = loadConfig();

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

function sendEvent(string $event, array $data): void {
    echo "event: {$event}\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
    @ob_flush();
    flush();
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];
$message = trim($body['message'] ?? '');
if ($message === '') {
    sendEvent('error', ['message' => 'Please enter a message.']);
    exit;
}
if (!$config['openai_key'] || !$config['model'] || !$config['mcp_token']) {
    sendEvent('error', ['message' => 'Configure OpenAI and MCP credentials in backend/.env.']);
    exit;
}

try {
    //sendEvent('activity', ['title' => 'Understanding your request', 'description' => 'Preparing the request for the AI model.', 'status' => 'running']);

    $mcp = new McpClient($config['mcp_url'], $config['mcp_token']);
    $tools = $mcp->listTools();
    $openAiTools = [];
    foreach ($tools as $tool) {
        $schema = $tool['inputSchema'] ?? [];

        if (empty($schema['properties'])) {
            $schema['properties'] = new stdClass();
            $schema['additionalProperties'] = false;
        }

        $openAiTools[] = [
            'type' => 'function',
            'name' => $tool['name'],
            'description' => $tool['description'] ?? $tool['name'],
            'parameters' => $schema,
        ];
    }
    $openAiTools[] = [
        'type' => 'function',
        'name' => 'report_progress',
        'description' => 'Report a meaningful progress update to the user. Use this during important stages of the task.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'A short title describing the current activity.'
                ],
                'description' => [
                    'type' => 'string',
                    'description' => 'A brief explanation of what is happening.'
                ]
            ],
            'required' => ['title', 'description'],
            'additionalProperties' => false
        ]
    ];

    //sendEvent('activity', ['title' => 'Checking available MCP tools', 'description' => count($tools) . ' tools are available from your local MCP server.', 'status' => 'completed']);

    $input = [['role' => 'user', 'content' => $message]];
    $request = [
        'model' => $config['model'],
        'input' => $input,
        'tools' => $openAiTools,
        'instructions' => 'Use available tools when needed.

            Use report_progress to provide meaningful user-facing progress updates throughout the task.

            Report progress at important stages, such as:
            - Understanding what information is required.
            - Retrieving information using an available tool.
            - Reviewing or processing retrieved results.
            - Preparing the final response.

            Generate a short, context-specific title and description for each update.
            Do not report technical connection or server status.
            Do not repeat the same progress update.
            Do not report completion before the corresponding operation is complete.

            Use MCP tools when needed. Never claim a tool was used unless a function call was actually returned.
            Explain results clearly.',
        'reasoning' => ['effort' => $config['reasoning_effort']],
    ];

    //sendEvent('activity', ['title' => 'Asking the AI model', 'description' => 'The model is deciding whether a tool is needed.', 'status' => 'running']);
    
    $response = streamOpenAiRequest($config['openai_key'], $request);

    $maxRounds = 10;
    $round = 0;

    while (true) {

        $output = $response['output'] ?? [];

        $functionCalls = array_values(array_filter(
            $output,
            fn($item) => ($item['type'] ?? '') === 'function_call'
        ));

        // No more function calls. OpenAI has completed its response.
        if (empty($functionCalls)) {
            break;
        }

        $round++;

        if ($round > $maxRounds) {
            throw new RuntimeException(
                'Maximum function-call rounds exceeded.'
            );
        }

        $toolOutputs = [];

        foreach ($functionCalls as $call) {

            $args = json_decode(
                $call['arguments'] ?? '{}',
                true
            );

            if (!is_array($args)) {
                throw new RuntimeException(
                    'Invalid function arguments received from OpenAI.'
                );
            }

            // Handle OpenAI-generated progress updates.
            if ($call['name'] === 'report_progress') {

                sendEvent('activity', [
                    'title' => $args['title'] ?? 'Working',
                    'description' => $args['description'] ?? '',
                    'status' => 'running'
                ]);

                $toolOutputs[] = [
                    'type' => 'function_call_output',
                    'call_id' => $call['call_id'],
                    'output' => 'Progress update displayed successfully.'
                ];

                continue;
            }

            // Execute MCP tool.
            $result = $mcp->callTool($call['name'], $args);

            $toolOutputs[] = [
                'type' => 'function_call_output',
                'call_id' => $call['call_id'],
                'output' => json_encode(
                    $result,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            ];
        }

        // Send all function results back to OpenAI.
        $followUp = [
            'model' => $config['model'],
            'previous_response_id' => $response['id'],
            'input' => $toolOutputs,
            'tools' => $openAiTools,
            'instructions' => $request['instructions'],
            'reasoning' => [
                'effort' => $config['reasoning_effort']
            ],
        ];

        $response = streamOpenAiRequest(
            $config['openai_key'],
            $followUp
        );
    }

    sendEvent('done', ['message' => 'completed']);
} catch (Throwable $e) {
    sendEvent('error', ['message' => $e->getMessage()]);
}
