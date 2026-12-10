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
            Schema::table('paper_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('version')->default(1);
                $table->unsignedBigInteger('queue_sequence')->nullable()->unique();
            });

            DB::table('paper_orders')
                ->where('type', 'limit')
                ->where('status', '<>', 'rejected')
                ->update(['queue_sequence' => DB::raw('id')]);

            Schema::create('paper_order_sequence', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedBigInteger('last_sequence');
            });

            DB::table('paper_order_sequence')->insert([
                'id' => 1,
                'last_sequence' => DB::table('paper_orders')->max('id') ?? 0,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paper_order_sequence');
        Schema::table('paper_orders', function (Blueprint $table) {
            $table->dropUnique(['queue_sequence']);
            $table->dropColumn(['version', 'queue_sequence']);
        });
    }
};
