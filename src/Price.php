<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * What a service costs.
 */
final class Price implements JsonSerializable
{
    /**
     * @param string $amount   in euros with two decimals, such as 32.00
     * @param string $currency EUR
     */
    public function __construct(
        public readonly string $amount,
        public readonly string $currency = 'EUR',
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Price');

        return new self(amount: $f->string('amount'), currency: $f->string('currency'));
    }

    /**
     * The amount in cents: 3200 for 32.00.
     */
    public function cents(): int
    {
        [$whole, $fraction] = array_pad(explode('.', $this->amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }
}
