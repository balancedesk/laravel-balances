<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('balances.tables.operations', 'balance_operations'), function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // Client-supplied key that makes a retried or double-submitted request a no-op.
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->string('type', 32)->index();
            $table->string('balance_type', 64)->index();

            $table->unsignedBigInteger('wallet_id')->index();
            $table->unsignedBigInteger('counterparty_wallet_id')->nullable()->index();
            // Denormalised so the audit log stays searchable if a wallet row changes.
            $table->string('holder_type');
            $table->string('holder_id', 64);

            // Human-scale amounts (not bavix minor units). Signed: debits are negative.
            $table->decimal('amount', 38, 8);
            $table->decimal('balance_before', 38, 8)->nullable();
            $table->decimal('balance_after', 38, 8)->nullable();

            $table->text('reason');
            $table->string('reason_code', 64)->nullable()->index();

            // Strings, like holder_id, so an actor keyed by an integer, a UUID or a ULID all fit.
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->json('transaction_uuids')->nullable();
            // A reversal points at the operation it undoes; unique so it can only be reversed once.
            $table->unsignedBigInteger('reverses_operation_id')->nullable()->unique();
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();

            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['holder_type', 'holder_id']);
            $table->index(['actor_type', 'actor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('balances.tables.operations', 'balance_operations'));
    }
};
