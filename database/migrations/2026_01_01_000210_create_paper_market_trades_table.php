<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            Schema::create('paper_market_trades', function (Blueprint $table) {
                $table->id();
                $table->string('contract_id');
                $table->foreign('contract_id')->references('id')->on('paper_contracts');
                $table->unsignedBigInteger('traded_at');
                $table->unsignedBigInteger('price');
                $table->string('source_id');
                $table->unique(['contract_id', 'source_id']);
                $table->index(['contract_id', 'traded_at', 'id']);
            });

            Schema::table('paper_market_sessions', function (Blueprint $table) {
                $table->index('trading_date');
            });
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            Schema::table('paper_market_sessions', function (Blueprint $table) {
                $table->dropIndex(['trading_date']);
            });

            Schema::dropIfExists('paper_market_trades');
        });
    }
};
