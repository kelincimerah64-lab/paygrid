<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a "Daily Balance & Service Monitoring" report says besides the balances: service status, remarks, PIC CS.
        Schema::create('balance_reports', function (Blueprint $table) {
            $table->id();
            $table->string('message_id', 190)->unique();
            $table->json('services')->nullable();
            $table->text('remarks')->nullable();
            $table->string('pic')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_reports');
    }
};
