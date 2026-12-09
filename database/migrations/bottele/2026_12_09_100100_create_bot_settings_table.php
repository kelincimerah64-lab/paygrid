<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Settings changed from the website instead of .env (for now: the CS shift start times).
        Schema::connection('bottele')->create('bot_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->string('value');
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->dropIfExists('bot_settings');
    }
};
