<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/api/chat' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/public/chat.php';
    exit;
}
http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'Not found']);
