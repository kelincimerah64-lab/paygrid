<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kept group chats now also come from WhatsApp (message ids there are long text, not numbers), and the picture of a
 * message is read by the AI once and kept as text next to it (Koh Michael: grup WA juga, gambar dibaca).
 */
return new class extends Migration
{
    protected $connection = 'bottele';

    public function up(): void
    {
        Schema::connection('bottele')->table('bot_chat_log', function (Blueprint $table) {
            $table->string('message_id', 190)->change();
            $table->text('image_text')->nullable()->after('photo_file_id');
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->table('bot_chat_log', function (Blueprint $table) {
            $table->dropColumn('image_text');
        });
    }
};
