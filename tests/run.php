<?php
// Tests against a stand-in server. Run: php tests/run.php

declare(strict_types=1);

foreach (['Exceptions', 'Types', 'Client'] as $file) {
    require __DIR__ . '/../src/' . $file . '.php';
}

use IQSon\Client;

$port = 18765;
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/server.php'], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port);
    if ($c) {
        fclose($c);
        break;
    }
    usleep(100000);
}

$base = 'http://127.0.0.1:' . $port;
$failed = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failed, $count;
    $count++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
}
function throws(string $class, callable $fn): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

try {
    $iq = new Client('good-key', ['base_url' => $base]);

    $models = $iq->models();
    check('models are listed', count($models) === 2 && $models[0]->id === 'm-one' && $models[0]->tools && $models[0]->priceIn === 1.5 && $models[1]->priceIn === null);

    $a = $iq->ask('hello');
    check('ask uses the first model by default', $a->model === 'm-one' && $a->text === 'echo:hello|n=1|t=-' && $a->tokensIn === 7 && $a->tokensOut === 3 && $a->finishReason === 'stop');
    check('answer prints as its text', (string) $a === $a->text);

    $a = $iq->ask('hi', ['system' => 'Be brief.', 'model' => 'm-two', 'temperature' => 0.2]);
    check('system, model and extra fields are sent', $a->model === 'm-two' && $a->text === 'echo:hi|n=2|t=0.2');

    $a = $iq->chat([['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b'], ['role' => 'user', 'content' => 'c']]);
    check('chat sends the whole conversation', $a->text === 'echo:c|n=3|t=-');

    $pieces = iterator_to_array($iq->stream('streamed answer'), false);
    check('stream gives the answer in pieces', count($pieces) > 1 && implode('', $pieces) === 'echo:streamed answer|n=1|t=-');

    $w = $iq->wallet();
    check('wallet is read', $w->balance === '12.50' && $w->currency === 'USD' && $w->depositUrl === 'https://iqson.ai/wallet');

    check('wrong key throws AuthenticationException', throws(\IQSon\AuthenticationException::class, fn () => (new Client('bad', ['base_url' => $base]))->models()));
    check('unknown model throws NotFoundException', throws(\IQSon\NotFoundException::class, fn () => $iq->ask('x', ['model' => 'missing'])));
    check('empty wallet throws InsufficientBalanceException', throws(\IQSon\InsufficientBalanceException::class, fn () => $iq->ask('x', ['model' => 'poor'])));
    check('error status while streaming throws', throws(\IQSon\NotFoundException::class, fn () => iterator_to_array($iq->stream('x', ['model' => 'missing']))));
    check('error inside a stream throws ApiException', throws(\IQSon\ApiException::class, fn () => iterator_to_array($iq->stream('x', ['model' => 'breaks']))));
    check('unreachable server throws ConnectionException', throws(\IQSon\ConnectionException::class, fn () => (new Client('k', ['base_url' => 'http://127.0.0.1:1', 'timeout' => 5]))->models()));

    putenv('IQSON_API_KEY=');
    putenv('HOME=/nonexistent');
    putenv('USERPROFILE=/nonexistent');
    check('no key throws MissingApiKeyException', throws(\IQSon\MissingApiKeyException::class, fn () => new Client()));
    putenv('IQSON_API_KEY=good-key');
    check('key is read from IQSON_API_KEY', count((new Client(null, ['base_url' => $base]))->models()) === 2);
} finally {
    proc_terminate($server);
}

echo "\n" . ($count - $failed) . '/' . $count . " passed\n";
exit($failed ? 1 : 0);
