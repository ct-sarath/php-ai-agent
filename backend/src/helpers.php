<?php
require_once __DIR__ . '/McpClient.php';
require_once __DIR__ . '/WebSocket.php';
require_once __DIR__ . '/AgentSession.php';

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
        'openai_ws_url' => $_ENV['OPENAI_WS_URL'] ?? 'wss://api.openai.com/v1/responses',
        'server_address' => $_ENV['SERVER_ADDRESS'] ?? '127.0.0.1:8001',
    ];
}
