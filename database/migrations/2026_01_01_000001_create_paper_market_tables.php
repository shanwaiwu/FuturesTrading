<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_contracts', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('expiry_month', 7)->unique();
            $table->unsignedInteger('tick_size');
            $table->unsignedBigInteger('listed_at');
            $table->unsignedBigInteger('expires_at');
            $table->boolean('source_connected')->default(true);
        });

        Schema::create('paper_market_sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->date('trading_date');
            $table->string('kind');
            $table->unsignedBigInteger('starts_at')->unique();
            $table->unsignedBigInteger('ends_at');
        });

        Schema::create('paper_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('contract_id');
            $table->foreign('contract_id')->references('id')->on('paper_contracts');
            $table->unsignedBigInteger('quoted_at');
            $table->unsignedInteger('last_price');
            $table->json('bids');
            $table->json('asks');
            $table->index(['contract_id', 'quoted_at']);
        });

        Schema::create('paper_market_replay', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('step');
            $table->unsignedBigInteger('current_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_market_replay');
        Schema::dropIfExists('paper_quotes');
        Schema::dropIfExists('paper_market_sessions');
        Schema::dropIfExists('paper_contracts');
    }
};
