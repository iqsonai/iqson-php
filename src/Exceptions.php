<?php

declare(strict_types=1);

namespace IQSon;

/** Base class of every error this library throws. */
class IQSonException extends \RuntimeException
{
}

/** No API key was given and none was found. */
class MissingApiKeyException extends IQSonException
{
}

/** The request never got an answer (network problem, timeout). */
class ConnectionException extends IQSonException
{
}

/** The API answered with an error status. */
class ApiException extends IQSonException
{
    /** @param array<string,mixed>|null $body */
    public function __construct(string $message, public readonly int $status, public readonly ?string $errorCode = null, public readonly ?array $body = null)
    {
        parent::__construct($message, $status);
    }
}

/** 401 or 403: the key is missing, wrong or not allowed. */
class AuthenticationException extends ApiException
{
}

/** 402: the wallet does not hold enough for this request. */
class InsufficientBalanceException extends ApiException
{
}

/** 404: unknown model or address. */
class NotFoundException extends ApiException
{
}

/** 429: too many requests. */
class RateLimitException extends ApiException
{
}
