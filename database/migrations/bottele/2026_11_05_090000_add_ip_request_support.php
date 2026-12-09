<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who is who in the Telegram groups: a sender maps to one or more merchants, optionally per group.
        Schema::connection('bottele')->create('bot_telegram_contacts', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('telegram_user_id')->nullable()->index();
            $table->string('telegram_username')->nullable()->index();
            $table->bigInteger('chat_id')->nullable();
            $table->string('merchant_name');
        });

        // The group message a ticket was detected from, so a redelivered update cannot create it twice.
        Schema::connection('bottele')->table('bot_tickets', function (Blueprint $table) {
            $table->bigInteger('source_message_id')->nullable()->after('source_chat_title');
            $table->index(['source_chat_id', 'source_message_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('bottele')->table('bot_tickets', function (Blueprint $table) {
            $table->dropIndex(['source_chat_id', 'source_message_id']);
            $table->dropColumn('source_message_id');
        });
        Schema::connection('bottele')->dropIfExists('bot_telegram_contacts');
    }
};
