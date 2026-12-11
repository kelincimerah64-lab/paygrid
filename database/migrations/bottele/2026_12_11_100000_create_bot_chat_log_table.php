<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The text of every message the bot sees in a group, kept so the team's chats can be studied later (Koh Michael: "mulai simpan").
 * Pictures are not read here: only that there was one and its Telegram file id.
 */
return new class extends Migration
{
    protected $connection = 'bottele';

    public function up(): void
    {
        Schema::connection('bottele')->create('bot_chat_log', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 40);
            $table->string('chat_title')->nullable();
            $table->unsignedBigInteger('message_id');
            $table->string('user_id', 40)->nullable();
            $table->string('name')->nullable();
            $table->string('username')->nullable();
            $table->text('text')->nullable();
            $table->boolean('has_photo')->default(false);
            $table->string('photo_file_id')->nullable();
            $table->dateTime('created_at')->index();
            $table->unique(['chat_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->dropIfExists('bot_chat_log');
    }
};
