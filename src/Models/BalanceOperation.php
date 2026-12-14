<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Models;

use BalanceDesk\Balances\Enums\OperationType;
use BalanceDesk\Balances\Support\WalletModel;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One row per admin or system action. Append-only: updating or deleting a model instance throws.
 * Query-builder writes skip model events and are not blocked here.
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $idempotency_key
 * @property OperationType $type
 * @property string $balance_type
 * @property int $wallet_id
 * @property int|null $counterparty_wallet_id
 * @property string $holder_type
 * @property string $holder_id
 * @property string $amount
 * @property string|null $balance_before
 * @property string|null $balance_after
 * @property string $reason
 * @property string|null $reason_code
 * @property array<int, string>|null $transaction_uuids
 * @property int|null $reverses_operation_id
 * @property array<string, mixed>|null $meta
 * @property string|null $ip_address
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property Carbon $created_at
 * @property-read Wallet|null $wallet null once the wallet row is gone (the audit row outlives it)
 * @property-read Wallet|null $counterpartyWallet
 * @property-read Model|null $holder
 * @property-read Model|null $actor
 * @property-read BalanceOperation|null $reversedBy
 */
class BalanceOperation extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('balances.tables.operations', 'balance_operations');
    }

    protected function casts(): array
    {
        return [
            'type' => OperationType::class,
            // SQLite hands decimals back as int/float; the decimal cast normalises to an exact string via brick/math.
            'amount' => 'decimal:8',
            'balance_before' => 'decimal:8',
            'balance_after' => 'decimal:8',
            'transaction_uuids' => 'array',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Balance operations are append-only. Record a reversal instead.');
        });

        static::deleting(function (): never {
            throw new LogicException('Balance operations are append-only and cannot be deleted.');
        });
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(WalletModel::class(), 'wallet_id')->withTrashed();
    }

    /** @return BelongsTo<Wallet, $this> */
    public function counterpartyWallet(): BelongsTo
    {
        return $this->belongsTo(WalletModel::class(), 'counterparty_wallet_id')->withTrashed();
    }

    /** @return MorphTo<Model, $this> */
    public function holder(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphTo<Model, $this> */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<self, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_operation_id');
    }

    /** @return HasOne<self, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_operation_id');
    }

    public function isReversible(): bool
    {
        return $this->type->isReversible() && ! $this->reversedBy()->exists();
    }
}
