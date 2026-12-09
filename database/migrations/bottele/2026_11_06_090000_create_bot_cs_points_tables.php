<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Telegram reaction updates do not say who wrote the message, so the bot remembers CS messages itself.
        Schema::connection('bottele')->create('bot_cs_messages', function (Blueprint $table) {
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id');
            $table->bigInteger('cs_user_id');
            $table->string('cs_name');
            $table->dateTime('created_at');
            $table->primary(['chat_id', 'message_id']);
        });

        // The primary key is the rule: one person gives a message at most one point.
        Schema::connection('bottele')->create('bot_cs_points', function (Blueprint $table) {
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id');
            $table->bigInteger('reactor_user_id');
            $table->bigInteger('cs_user_id');
            $table->dateTime('created_at')->index();
            $table->primary(['chat_id', 'message_id', 'reactor_user_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->dropIfExists('bot_cs_points');
        Schema::connection('bottele')->dropIfExists('bot_cs_messages');
    }
};
