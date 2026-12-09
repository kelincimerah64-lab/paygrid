<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Latest check-in of each CS. Kept apart from bot_attendances so CS are never auto-assigned technical tickets.
        Schema::connection('bottele')->create('bot_cs_attendances', function (Blueprint $table) {
            $table->bigInteger('user_id')->primary();
            $table->string('name');
            $table->dateTime('check_in_at')->index();
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->dropIfExists('bot_cs_attendances');
    }
};
