<?php

declare(strict_types=1);

namespace IQSon;

/**
 * Client for the IQ Son API (https://iqson.ai/developer).
 *
 *     $iqson = new \IQSon\Client('iq-...');
 *     echo $iqson->ask('Why is the sky blue?')->text;
 */
final class Client
{
    public const VERSION = '0.1.0';
    public const DEFAULT_BASE_URL = 'https://iqson.ai/api/v1';

    private string $apiKey;
    private string $baseUrl;
    private ?string $model;
    private int $timeout;
    /** @var Model[]|null */
    private ?array $modelsCache = null;

    /**
     * @param string|null $apiKey Your key. Without it, the IQSON_API_KEY environment variable is used,
     *                            then the key saved by the IQ Son command line tool (~/.iqson/config.json).
     * @param array{base_url?:string,model?:string,timeout?:int} $options
     */
    public function __construct(?string $apiKey = null, array $options = [])
    {
        $key = trim((string) ($apiKey ?? ''));
        if ($key === '') {
            $key = trim((string) (getenv('IQSON_API_KEY') ?: ''));
        }
        if ($key === '') {
            $key = self::savedKey();
        }
        if ($key === '') {
            throw new MissingApiKeyException('No IQ Son API key. Pass one to the client or set IQSON_API_KEY. Create a key at https://iqson.ai/developer');
        }
        $this->apiKey = $key;
        $base = (string) ($options['base_url'] ?? (getenv('IQSON_API_BASE') ?: self::DEFAULT_BASE_URL));
        $this->baseUrl = rtrim($base, '/');
        $this->model = isset($options['model']) && $options['model'] !== '' ? (string) $options['model'] : null;
        $this->timeout = (int) ($options['timeout'] ?? 180);
    }

    /**
     * Ask one question.
     *
     * @param array<string,mixed> $options `model`, `system` (instructions) and any chat field such as `temperature` or `max_tokens`.
     */
    public function ask(string $prompt, array $options = []): Answer
    {
        return $this->chat(self::promptMessages($prompt, $options), $options);
    }

    /**
     * Send a whole conversation.
     *
     * @param array<int,array<string,mixed>> $messages `[['role' => 'user', 'content' => '...'], ...]`
     * @param array<string,mixed> $options `model` and any chat field such as `temperature`, `max_tokens`, `tools`, `response_format`.
     */
    public function chat(array $messages, array $options = []): Answer
    {
        $data = $this->request('POST', '/chat/completions', $this->chatBody($messages, $options, false));
        $choice = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $usage = $data['usage'] ?? [];

        return new Answer(
            self::textOf($message['content'] ?? ''),
            (string) ($data['model'] ?? ''),
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            isset($choice['finish_reason']) ? (string) $choice['finish_reason'] : null,
            is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [],
            $data,
        );
    }

    /**
     * Ask one question and get the answer piece by piece.
     *
     * @param array<string,mixed> $options Same as ask().
     * @return \Generator<int,string>
     */
    public function stream(string $prompt, array $options = []): \Generator
    {
        return $this->chatStream(self::promptMessages($prompt, $options), $options);
    }

    /**
     * Send a whole conversation and get the answer piece by piece.
     *
     * @param array<int,array<string,mixed>> $messages
     * @param array<string,mixed> $options Same as chat().
     * @return \Generator<int,string>
     */
    public function chatStream(array $messages, array $options = []): \Generator
    {
        $buffer = '';
        $raw = '';
        $handle = $this->handle('POST', '/chat/completions', $this->chatBody($messages, $options, true));
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($h, string $chunk) use (&$buffer, &$raw): int {
            $buffer .= $chunk;
            if (strlen($raw) < 65536) {
                $raw .= $chunk;
            }
            return strlen($chunk);
        });
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $handle);
        try {
            do {
                $state = curl_multi_exec($multi, $running);
                if ($running) {
                    curl_multi_select($multi, 1.0);
                }
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if ($status >= 200 && $status < 300) {
                    yield from self::pieces($buffer, false);
                }
            } while ($running && $state === CURLM_OK);

            $info = curl_multi_info_read($multi);
            if (is_array($info) && $info['result'] !== CURLE_OK) {
                throw new ConnectionException('Could not reach IQ Son: ' . curl_strerror($info['result']));
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw self::statusError($status, $raw);
            }
            yield from self::pieces($buffer, true);
        } finally {
            curl_multi_remove_handle($multi, $handle);
            curl_multi_close($multi);
        }
    }

    /**
     * The models this key can use.
     *
     * @return Model[]
     */
    public function models(): array
    {
        if ($this->modelsCache !== null) {
            return $this->modelsCache;
        }
        $data = $this->request('GET', '/models');
        $models = [];
        foreach (($data['data'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $price = is_array($row['pricing'] ?? null) ? $row['pricing'] : [];
            $models[] = new Model(
                (string) $row['id'],
                (string) ($row['name'] ?? $row['id']),
                (bool) ($row['tools'] ?? false),
                isset($price['input']) ? (float) $price['input'] : null,
                isset($price['output']) ? (float) $price['output'] : null,
                isset($price['currency']) ? (string) $price['currency'] : null,
            );
        }

        return $this->modelsCache = $models;
    }

    /** The wallet balance of the account. */
    public function wallet(): Wallet
    {
        $data = $this->request('GET', '/wallet');

        return new Wallet(
            (string) ($data['balance'] ?? '0'),
            isset($data['currency']) ? (string) $data['currency'] : null,
            isset($data['depositUrl']) ? (string) $data['depositUrl'] : null,
            $data,
        );
    }

    /**
     * @param array<string,mixed> $options
     * @return array<int,array<string,mixed>>
     */
    private static function promptMessages(string $prompt, array $options): array
    {
        $messages = [];
        if (isset($options['system']) && trim((string) $options['system']) !== '') {
            $messages[] = ['role' => 'system', 'content' => (string) $options['system']];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        return $messages;
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function chatBody(array $messages, array $options, bool $stream): array
    {
        $model = isset($options['model']) && $options['model'] !== '' ? (string) $options['model'] : ($this->model ?? $this->defaultModel());
        unset($options['model'], $options['system'], $options['stream']);
        $body = ['model' => $model, 'messages' => $messages] + $options;
        if ($stream) {
            $body['stream'] = true;
        }

        return $body;
    }

    private function defaultModel(): string
    {
        $models = $this->models();
        if ($models === []) {
            throw new IQSonException('This key has no model to use.');
        }

        return $this->model = $models[0]->id;
    }

    /**
     * Takes the complete events out of the buffer and returns their text pieces.
     *
     * @return \Generator<int,string>
     */
    private static function pieces(string &$buffer, bool $flush): \Generator
    {
        if ($flush && $buffer !== '') {
            $buffer .= "\n";
        }
        while (($end = strpos($buffer, "\n")) !== false) {
            $line = trim(substr($buffer, 0, $end));
            $buffer = substr($buffer, $end + 1);
            if (!str_starts_with($line, 'data:')) {
                continue;
            }
            $payload = trim(substr($line, 5));
            if ($payload === '' || $payload === '[DONE]') {
                continue;
            }
            $event = json_decode($payload, true);
            if (!is_array($event)) {
                continue;
            }
            if (isset($event['error'])) {
                $error = is_array($event['error']) ? $event['error'] : ['message' => (string) $event['error']];
                throw new ApiException((string) ($error['message'] ?? 'The answer stopped with an error.'), 502, isset($error['code']) ? (string) $error['code'] : null, $event);
            }
            $piece = $event['choices'][0]['delta']['content'] ?? null;
            if (is_string($piece) && $piece !== '') {
                yield $piece;
            }
        }
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $handle = $this->handle($method, $path, $body);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        $text = curl_exec($handle);
        if ($text === false) {
            throw new ConnectionException('Could not reach IQ Son: ' . curl_error($handle));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            throw self::statusError($status, (string) $text);
        }
        $data = json_decode((string) $text, true);
        if (!is_array($data)) {
            throw new IQSonException('IQ Son sent an answer that is not JSON.');
        }

        return $data;
    }

    /** @param array<string,mixed>|null $body */
    private function handle(string $method, string $path, ?array $body = null): \CurlHandle
    {
        $handle = curl_init($this->baseUrl . $path);
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: iqson-php/' . self::VERSION,
            'X-IQSon-Client-Info: php/' . self::VERSION,
        ];
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 20);
        curl_setopt($handle, CURLOPT_TIMEOUT, $this->timeout);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);

        return $handle;
    }

    private static function statusError(int $status, string $text): ApiException
    {
        $body = json_decode($text, true);
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = isset($error['code']) ? (string) $error['code'] : null;
        $message = (string) ($error['message'] ?? ('IQ Son answered with status ' . $status . '.'));
        $message .= ' (HTTP ' . $status . ($code !== null ? ', ' . $code : '') . ')';
        $class = match (true) {
            $status === 401, $status === 403 => AuthenticationException::class,
            $status === 402 => InsufficientBalanceException::class,
            $status === 404 => NotFoundException::class,
            $status === 429 => RateLimitException::class,
            default => ApiException::class,
        };

        return new $class($message, $status, $code, is_array($body) ? $body : null);
    }

    private static function textOf(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }
        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return $text;
    }

    private static function savedKey(): string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE') ?: '';
        $file = $home . '/.iqson/config.json';
        if ($home === '' || !is_file($file)) {
            return '';
        }
        $config = json_decode((string) @file_get_contents($file), true);

        return is_array($config) && is_string($config['apiKey'] ?? null) ? trim($config['apiKey']) : '';
    }
}
