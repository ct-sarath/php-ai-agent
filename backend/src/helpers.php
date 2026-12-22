<?php
require_once __DIR__ . '/McpClient.php';

function loadConfig(): array {
    $path = dirname(__DIR__) . '/.env';
    if (is_file($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$key, $value] = explode('=', $line, 2);
            $_ENV[trim($key)] = trim(trim($value), "\"'");
        }
    }
    return [
        'openai_key' => $_ENV['OPENAI_API_KEY'] ?? '',
        'model' => $_ENV['OPENAI_MODEL'] ?? '',
        'reasoning_effort' => $_ENV['OPENAI_REASONING_EFFORT'] ?? 'medium',
        'mcp_url' => $_ENV['MCP_URL'] ?? 'http://127.0.0.1:8000',
        'mcp_token' => $_ENV['MCP_BEARER_TOKEN'] ?? '',
    ];
}

function openAiRequest(string $key, array $payload): array {
    // echo 'openai triggered';
    $ch = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 120,
    ]);
    $result = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($result === false) throw new RuntimeException('OpenAI connection failed: ' . $error);
    $data = json_decode($result, true);
    if ($status >= 400) throw new RuntimeException($data['error']['message'] ?? 'OpenAI request failed.');
    return $data ?? [];
    // return [
    //     'id' => 'dummy-response-001',
    //     'output' => [
    //         [
    //             'type' => 'message',
    //             'role' => 'assistant',
    //             'content' => [
    //                 [
    //                     'type' => 'output_text',
    //                     'text' => 'Hello! I am your AI assistant. How can I help you today?'
    //                 ]
    //             ]
    //         ]
    //     ]
    // ];
}

function streamOpenAiRequest(string $key, array $payload): array
{
    $payload['stream'] = true;

    $buffer = '';
    $completedResponse = null;
    $streamError = null;

    $ch = curl_init('https://api.openai.com/v1/responses');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 120,

        CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (
            &$buffer,
            &$completedResponse,
            &$streamError
        ) {
            $buffer .= $chunk;

            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);

                $dataLines = [];

                foreach (explode("\n", $block) as $line) {
                    $line = trim($line);

                    if (str_starts_with($line, 'data:')) {
                        $dataLines[] = trim(substr($line, 5));
                    }
                }

                if (empty($dataLines)) {
                    continue;
                }

                $data = json_decode(implode("\n", $dataLines), true);

                if (!is_array($data)) {
                    continue;
                }

                $type = $data['type'] ?? '';

                if ($type === 'response.output_text.delta') {
                    sendEvent('token', [
                        'text' => $data['delta'] ?? ''
                    ]);
                }

                if ($type === 'response.completed') {
                    $completedResponse = $data['response'] ?? null;
                }

                if (
                    $type === 'response.failed' ||
                    $type === 'response.incomplete' ||
                    $type === 'error'
                ) {
                    $streamError =
                        $data['response']['error']['message']
                        ?? $data['response']['incomplete_details']['reason']
                        ?? $data['error']['message']
                        ?? $data['message']
                        ?? (
                            $type === 'response.incomplete'
                                ? 'OpenAI response was incomplete.'
                                : 'OpenAI streaming failed.'
                        );
                }
            }

            return strlen($chunk);
        },
    ]);

    $result = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($result === false) {
        throw new RuntimeException(
            'OpenAI connection failed: ' . $error
        );
    }

    if ($status >= 400) {
        throw new RuntimeException(
            'OpenAI streaming request failed. HTTP status: ' . $status
        );
    }

    if ($streamError !== null) {
        throw new RuntimeException($streamError);
    }

    if (!is_array($completedResponse)) {
        throw new RuntimeException(
            'OpenAI did not return a completed response.'
        );
    }

    return $completedResponse;
}
