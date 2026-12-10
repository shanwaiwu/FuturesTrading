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
            Schema::create('paper_taifex_candles', function (Blueprint $table) {
                $table->string('contract_id');
                $table->foreign('contract_id')->references('id')->on('paper_contracts');
                $table->string('interval');
                $table->unsignedBigInteger('time');
                $table->unsignedBigInteger('end_time');
                $table->date('trading_date');
                $table->string('session');
                $table->unsignedBigInteger('open');
                $table->unsignedBigInteger('high');
                $table->unsignedBigInteger('low');
                $table->unsignedBigInteger('close');
                $table->unsignedBigInteger('volume');
                $table->primary(['contract_id', 'interval', 'time']);
            });
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_taifex_candles');
    }
};
