<?php

declare(strict_types=1);

namespace IQSon;

/** One answer of a model. */
final class Answer
{
    /**
     * @param array<int,array<string,mixed>> $toolCalls
     * @param array<string,mixed> $raw The whole response as the API sent it.
     */
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly int $tokensIn,
        public readonly int $tokensOut,
        public readonly ?string $finishReason,
        public readonly array $toolCalls,
        public readonly array $raw,
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}

/** One model the key can use. */
final class Model
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $tools,
        public readonly ?float $priceIn,
        public readonly ?float $priceOut,
        public readonly ?string $currency,
    ) {
    }
}

/** The wallet of the account the key belongs to. */
final class Wallet
{
    /** @param array<string,mixed> $raw */
    public function __construct(
        public readonly string $balance,
        public readonly ?string $currency,
        public readonly ?string $depositUrl,
        public readonly array $raw,
    ) {
    }
}
