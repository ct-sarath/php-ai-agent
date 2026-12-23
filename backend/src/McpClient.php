<?php
class McpClient {
    private ?string $sessionId = null;
    private int $requestId = 1;

    public function __construct(private string $url, private string $token) {
        $this->initialize();
    }

    private function request(string $method, array $params = []): array {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => $this->requestId++,
            'method' => $method,
            'params' => (object)$params,
        ];
        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'MCP-Protocol-Version: 2025-03-26',
        ];
        if ($this->sessionId) $headers[] = 'Mcp-Session-Id: ' . $this->sessionId;

        $responseHeaders = [];
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                $length = strlen($line);
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($raw === false) throw new RuntimeException('MCP connection failed: ' . $error);
        if ($status >= 400) throw new RuntimeException('MCP HTTP error: ' . $status . ' ' . $raw);
        if (!empty($responseHeaders['mcp-session-id'])) $this->sessionId = $responseHeaders['mcp-session-id'];

        $decoded = json_decode($raw, true);
        if (!$decoded && str_contains($raw, 'data:')) {
            foreach (explode("\n", $raw) as $line) {
                if (str_starts_with($line, 'data: ')) {
                    $decoded = json_decode(substr($line, 6), true);
                    if ($decoded) break;
                }
            }
        }
        if (isset($decoded['error'])) throw new RuntimeException($decoded['error']['message'] ?? 'MCP error.');
        return $decoded['result'] ?? [];
    }

    private function initialize(): void {
        $this->request('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'php-ai-chatbot', 'version' => '1.0.0'],
        ]);
        $this->notifyInitialized();
    }

    private function notifyInitialized(): void {
        $payload = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];
        $headers = ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json, text/event-stream'];
        if ($this->sessionId) $headers[] = 'Mcp-Session-Id: ' . $this->sessionId;
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_TIMEOUT => 20, CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]);
        curl_exec($ch);
    }

    public function listTools(): array {
        return $this->request('tools/list')['tools'] ?? [];
    }

    public function callTool(string $name, array $arguments): array {
        return $this->request('tools/call', [
            'name' => $name,
            'arguments' => (object)$arguments
        ]);
    }
}
