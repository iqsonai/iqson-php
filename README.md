# IQ Son for PHP

PHP client for the [IQ Son API](https://iqson.ai/developer): ask AI models, stream the answer piece by piece, list the models and read your wallet balance. No dependencies beyond the `curl` and `json` extensions.

## Install

```sh
composer require iqson/iqson
```

Needs PHP 8.1 or newer.

## Use

Create an API key at <https://iqson.ai/developer>.

```php
<?php
require 'vendor/autoload.php';

$iqson = new IQSon\Client('iq-...');

$answer = $iqson->ask('Why is the sky blue?');
echo $answer->text;
```

Without an argument the key is read from the `IQSON_API_KEY` environment variable, then from the key saved by the IQ Son command line tool (`~/.iqson/config.json`).

### Streaming

```php
foreach ($iqson->stream('Write a short poem about the sea.') as $piece) {
    echo $piece;
}
```

### Instructions, model and other settings

```php
$answer = $iqson->ask('Summarise this text: ...', [
    'system' => 'Answer in one sentence.',
    'model' => 'iq-son-nova',
    'temperature' => 0.3,
    'max_tokens' => 300,
]);

echo $answer->model, ' used ', $answer->tokensIn, ' + ', $answer->tokensOut, ' tokens';
```

### A whole conversation

```php
$answer = $iqson->chat([
    ['role' => 'user', 'content' => 'My name is Sara.'],
    ['role' => 'assistant', 'content' => 'Nice to meet you, Sara.'],
    ['role' => 'user', 'content' => 'What is my name?'],
]);
```

`chat()` and `chatStream()` accept every field of the chat completions format, such as `tools` and `response_format`. Tool calls of the model are in `$answer->toolCalls`, the full response in `$answer->raw`.

### Models and wallet

```php
foreach ($iqson->models() as $model) {
    echo $model->id, ' ', $model->name, PHP_EOL;
}

$wallet = $iqson->wallet();
echo $wallet->balance, ' ', $wallet->currency;
```

When no model is given, the first model of `models()` is used.

## Errors

Every error extends `IQSon\IQSonException`.

| Class | When |
| --- | --- |
| `MissingApiKeyException` | No key was given or found |
| `ConnectionException` | The API could not be reached |
| `AuthenticationException` | 401 or 403: the key is wrong |
| `InsufficientBalanceException` | 402: the wallet is empty |
| `NotFoundException` | 404: unknown model |
| `RateLimitException` | 429: too many requests |
| `ApiException` | Any other error status; has `status`, `errorCode` and `body` |

```php
try {
    $iqson->ask('Hello');
} catch (IQSon\InsufficientBalanceException $e) {
    echo 'Top up your wallet at https://iqson.ai';
}
```

## Options

```php
new IQSon\Client('iq-...', [
    'model' => 'iq-son-nova',   // default model
    'timeout' => 180,           // seconds
    'base_url' => 'https://iqson.ai/api/v1',
]);
```

## Tests

```sh
php tests/run.php
```

## Related

- Python: [`pip install iqson`](https://pypi.org/project/iqson/)
- MCP server: [`iqson-mcp`](https://www.npmjs.com/package/iqson-mcp)
- API docs: <https://iqson.ai/developer>

MIT License.
