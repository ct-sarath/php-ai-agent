<?php
require_once __DIR__ . '/McpClient.php';
require_once __DIR__ . '/WebSocket.php';
require_once __DIR__ . '/AgentSession.php';

/**
 * Settings come from backend/.env. A variable set in the real environment
 * (e.g. by docker-compose.yml) wins over the same key in .env.
 */
function loadConfig(): array {
    $values = [];
    $path = dirname(__DIR__) . '/.env';
    if (is_file($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim(trim($value), "\"'");
        }
    }
    $env = function (string $key, string $default = '') use ($values): string {
        $real = getenv($key);
        return $real !== false && $real !== '' ? $real : ($values[$key] ?? $default);
    };
    return [
        'openai_key' => $env('OPENAI_API_KEY'),
        'model' => $env('OPENAI_MODEL'),
        'reasoning_effort' => $env('OPENAI_REASONING_EFFORT', 'medium'),
        'mcp_url' => $env('MCP_URL', 'http://127.0.0.1:8000'),
        'mcp_token' => $env('MCP_BEARER_TOKEN'),
        'openai_ws_url' => $env('OPENAI_WS_URL', 'wss://api.openai.com/v1/responses'),
        'server_address' => $env('SERVER_ADDRESS', '127.0.0.1:8001'),
    ];
}
