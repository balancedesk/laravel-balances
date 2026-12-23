<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Data;

use BalanceDesk\Balances\Exceptions\InvalidIdempotencyKey;
use BalanceDesk\Balances\Exceptions\ReasonRequired;
use Illuminate\Database\Eloquent\Model;

/**
 * Who did it, why, and how to dedupe it. Required for every operation.
 */
final readonly class OperationContext
{
    /** Length of the idempotency_key column. */
    public const MAX_KEY_LENGTH = 191;

    /** @param array<string, mixed> $meta */
    public function __construct(
        public string $reason,
        public ?string $reasonCode = null,
        public ?Model $actor = null,
        public ?string $idempotencyKey = null,
        public array $meta = [],
        public ?string $ipAddress = null,
        public bool $bypassLimits = false,
    ) {}

    public static function because(string $reason, ?string $reasonCode = null): self
    {
        return new self(reason: $reason, reasonCode: $reasonCode);
    }

    public function by(?Model $actor): self
    {
        return $this->with(['actor' => $actor]);
    }

    /** Pass null to clear a key carried over from an earlier context. */
    public function idempotent(?string $key): self
    {
        return $this->with(['idempotencyKey' => $key]);
    }

    /** @param array<string, mixed> $meta */
    public function withMeta(array $meta): self
    {
        return $this->with(['meta' => [...$this->meta, ...$meta]]);
    }

    public function fromIp(?string $ip): self
    {
        return $this->with(['ipAddress' => $ip]);
    }

    /** Only pass true after checking the "balances.override-limits" ability. */
    public function bypassingLimits(bool $bypass = true): self
    {
        return $this->with(['bypassLimits' => $bypass]);
    }

    public function assertValid(): void
    {
        $min = (int) config('balances.reason_min_length', 5);

        if (mb_strlen(trim($this->reason)) < $min) {
            throw new ReasonRequired("Give a reason of at least {$min} characters.");
        }

        $codes = (array) config('balances.reason_codes', []);

        if ($this->reasonCode !== null && $codes !== [] && ! array_key_exists($this->reasonCode, $codes)) {
            throw new ReasonRequired("Unknown reason code [{$this->reasonCode}].");
        }

        if ($this->idempotencyKey !== null
            && (trim($this->idempotencyKey) === '' || mb_strlen($this->idempotencyKey) > self::MAX_KEY_LENGTH)) {
            throw new InvalidIdempotencyKey('An idempotency key needs 1 to '.self::MAX_KEY_LENGTH.' characters.');
        }
    }

    /**
     * Copy with some properties replaced. Keys that are present win even when null,
     * so idempotent(null) really clears the key.
     *
     * @param  array<string, mixed>  $changes
     */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
