<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per account of a "update saldo" report that Co PayGrid read in the WhatsApp group.
        Schema::create('balance_report_lines', function (Blueprint $table) {
            $table->id();
            $table->string('message_id', 190);
            $table->string('account', 100);
            $table->bigInteger('amount');
            $table->dateTime('reported_at')->index();
            $table->string('reporter_name')->nullable();
            $table->string('reporter_phone', 30)->nullable();
            $table->timestamps();
            $table->unique(['message_id', 'account']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_report_lines');
    }
};
