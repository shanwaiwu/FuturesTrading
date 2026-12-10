<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paper_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('contract_id');
            $table->string('session_id')->nullable();
            $table->foreign('contract_id')->references('id')->on('paper_contracts');
            $table->foreign('session_id')->references('id')->on('paper_market_sessions');
            $table->date('trading_date')->nullable();
            $table->string('session')->nullable();
            $table->string('side');
            $table->string('effect');
            $table->string('type');
            $table->unsignedBigInteger('limit_price')->nullable();
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('filled_quantity')->default(0);
            $table->unsignedBigInteger('remaining_quantity')->default(0);
            $table->unsignedBigInteger('cancelled_quantity')->default(0);
            $table->unsignedBigInteger('expired_quantity')->default(0);
            $table->string('status');
            $table->string('rejection_reason')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->nullable();
            $table->index(['user_id', 'contract_id', 'effect', 'side']);
            $table->index(['contract_id', 'session_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('paper_fills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('paper_orders');
            $table->foreignId('quote_id')->constrained('paper_quotes');
            $table->string('side');
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('created_at');
            $table->unique(['order_id', 'quote_id', 'price']);
            $table->index(['quote_id', 'side', 'price']);
        });

        Schema::create('paper_positions', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained();
            $table->string('contract_id');
            $table->foreign('contract_id')->references('id')->on('paper_contracts');
            $table->string('direction');
            $table->unsignedBigInteger('quantity');
            $table->primary(['user_id', 'contract_id', 'direction']);
        });

        Schema::create('paper_commands', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained();
            $table->uuid('command_id');
            $table->text('request');
            $table->text('response');
            $table->primary(['user_id', 'command_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_commands');
        Schema::dropIfExists('paper_positions');
        Schema::dropIfExists('paper_fills');
        Schema::dropIfExists('paper_orders');
    }
};
