<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

final readonly class BalanceType
{
    public function __construct(
        public string $key,
        public string $label,
        public string $slug,
        public int $decimalPlaces,
        public bool $allowNegative,
        public ?string $maxSingleOperation,
    ) {}

    /** @param array<string, mixed> $config */
    public static function fromConfig(string $key, array $config): self
    {
        return new self(
            key: $key,
            label: (string) ($config['label'] ?? $key),
            slug: (string) ($config['slug'] ?? $key),
            decimalPlaces: (int) ($config['decimal_places'] ?? 2),
            allowNegative: (bool) ($config['allow_negative'] ?? false),
            maxSingleOperation: isset($config['max_single_operation']) ? (string) $config['max_single_operation'] : null,
        );
    }
}
