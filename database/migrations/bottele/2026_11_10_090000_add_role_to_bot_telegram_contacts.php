<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One list, managed from the CS Pusat page: PICs, CS team, notification recipients and merchant groups.
        Schema::connection('bottele')->table('bot_telegram_contacts', function (Blueprint $table) {
            $table->string('role', 20)->default('pic')->after('id')->index();
            $table->string('name')->nullable()->after('merchant_name');
            // CS and notification recipients speak for no merchant.
            $table->string('merchant_name')->nullable()->change();
        });

        // Rows with only a chat id were already group-to-merchant entries.
        DB::connection('bottele')->table('bot_telegram_contacts')
            ->whereNull('telegram_user_id')->whereNull('telegram_username')->whereNotNull('chat_id')
            ->update(['role' => 'group']);
    }

    public function down(): void
    {
        Schema::connection('bottele')->table('bot_telegram_contacts', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'name']);
        });
    }
};
