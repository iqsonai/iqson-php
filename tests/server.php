<?php
// Stand-in for the IQ Son API, run with PHP's built-in server.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
function out(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
if ($auth !== 'Bearer good-key') {
    out(401, ['error' => ['message' => 'This API key is not valid.', 'type' => 'invalid_request_error', 'code' => 'invalid_api_key']]);
}
if ($path === '/models') {
    out(200, ['data' => [
        ['id' => 'm-one', 'name' => 'Model One', 'tools' => true, 'pricing' => ['input' => 1.5, 'output' => 3, 'currency' => 'USD']],
        ['id' => 'm-two', 'name' => 'Model Two', 'tools' => false],
    ]]);
}
if ($path === '/wallet') {
    out(200, ['balance' => '12.50', 'currency' => 'USD', 'depositUrl' => 'https://iqson.ai/wallet']);
}
if ($path === '/chat/completions') {
    $model = $body['model'] ?? '';
    if ($model === 'missing') {
        out(404, ['error' => ['message' => 'Unknown model.', 'code' => 'model_not_found']]);
    }
    if ($model === 'poor') {
        out(402, ['error' => ['message' => 'Not enough balance.', 'code' => 'insufficient_balance']]);
    }
    $last = end($body['messages'])['content'] ?? '';
    $text = 'echo:' . $last . '|n=' . count($body['messages']) . '|t=' . ($body['temperature'] ?? '-');
    if (!empty($body['stream'])) {
        header('Content-Type: text/event-stream');
        foreach (str_split($text, 4) as $piece) {
            echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => $piece]]]]) . "\n\n";
            flush();
        }
        if ($model === 'breaks') {
            echo 'data: ' . json_encode(['error' => ['message' => 'Model stopped.', 'code' => 'model_error']]) . "\n\n";
        }
        echo "data: [DONE]\n\n";
        exit;
    }
    out(200, ['model' => $model, 'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]]);
}
out(404, ['error' => ['message' => 'Not found.', 'code' => 'not_found']]);
