<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_incident_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_incident_id')->constrained()->cascadeOnDelete();
            // bottele.bot_chat_log.id - a different DB connection, so this is not a real FK.
            $table->unsignedBigInteger('source_chat_log_id');
            $table->string('channel', 10); // telegram|whatsapp
            $table->string('chat_title', 190)->nullable();
            $table->text('snippet');
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();

            $table->unique('source_chat_log_id');
            $table->index('channel_incident_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_incident_messages');
    }
};
