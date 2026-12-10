<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('balances.tables.freezes', 'balance_freezes'), function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('wallet_id')->unique();
            $table->text('reason');
            $table->nullableMorphs('actor');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('balances.tables.freezes', 'balance_freezes'));
    }
};
