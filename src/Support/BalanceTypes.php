<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

use BalanceDesk\Balances\Exceptions\UnknownBalanceType;
use Bavix\Wallet\Models\Wallet;

/** Reads the configured balance types. Bound as a singleton. */
final class BalanceTypes
{
    /** @var array<string, BalanceType>|null */
    private ?array $types = null;

    /** @return array<string, BalanceType> */
    public function all(): array
    {
        if ($this->types === null) {
            $this->types = [];

            foreach ((array) config('balances.types', []) as $key => $config) {
                $this->types[(string) $key] = BalanceType::fromConfig((string) $key, (array) $config);
            }
        }

        return $this->types;
    }

    public function get(string $key): BalanceType
    {
        return $this->all()[$key] ?? throw new UnknownBalanceType("Unknown balance type [{$key}].");
    }

    public function forSlug(string $slug): ?BalanceType
    {
        foreach ($this->all() as $type) {
            if ($type->slug === $slug) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The type for a wallet. Wallets created outside this package (for example the
     * bavix "default" wallet) fall back to an ad-hoc type built from the wallet row.
     *
     * Decimal places always come from the row. bavix calculates with those, and a wallet keeps
     * the number it was created with when the configured type changes.
     */
    public function forWallet(Wallet $wallet): BalanceType
    {
        $type = $this->forSlug($wallet->slug);

        return new BalanceType(
            key: $type->key ?? $wallet->slug,
            label: $type->label ?? $wallet->name,
            slug: $wallet->slug,
            decimalPlaces: $wallet->decimal_places,
            allowNegative: $type->allowNegative ?? false,
            maxSingleOperation: $type?->maxSingleOperation,
        );
    }

    /** @return list<string> */
    public function slugs(): array
    {
        return array_values(array_map(fn (BalanceType $type): string => $type->slug, $this->all()));
    }

    /** @return array<string, string> slug => label, for selects and filters */
    public function options(): array
    {
        $options = [];

        foreach ($this->all() as $type) {
            $options[$type->slug] = $type->label;
        }

        return $options;
    }

    public function flush(): void
    {
        $this->types = null;
    }
}
