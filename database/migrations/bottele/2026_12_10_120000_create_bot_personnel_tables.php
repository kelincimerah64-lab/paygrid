<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The CS and Tech Support team: one list for the website pages and the Telegram bot.
        Schema::connection('bottele')->create('bot_personnel', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('callsign', 50)->nullable();
            $table->string('department', 10)->default('cs');
            $table->string('position', 100)->nullable();
            $table->string('phone', 20)->nullable()->index();
            $table->string('telegram_user_id', 20)->nullable()->unique();
            $table->string('telegram_username', 40)->nullable();
            $table->unsignedTinyInteger('shift')->nullable();
            $table->boolean('is_leader')->default(false);
            $table->string('status', 10)->default('active');
            $table->date('joined_at')->nullable();
            $table->timestamps();
        });

        // A day that differs from the person's usual shift: shift 1-3, or 0 for a day off.
        Schema::connection('bottele')->create('bot_personnel_schedule', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('personnel_id')->index();
            $table->date('date');
            $table->unsignedTinyInteger('shift');
            $table->unique(['personnel_id', 'date']);
        });

        // The CS who were on the "Daftar Bot Telegram" page move here. The bot now reads CS from this list only.
        $db = DB::connection('bottele');
        foreach ($db->table('bot_telegram_contacts')->where('role', 'cs')->whereNotNull('telegram_user_id')->orderBy('id')->get() as $cs) {
            $db->table('bot_personnel')->insertOrIgnore([
                'name' => $cs->name ?: 'CS '.$cs->telegram_user_id,
                'department' => 'cs',
                'telegram_user_id' => $cs->telegram_user_id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $db->table('bot_telegram_contacts')->where('role', 'cs')->delete();
    }

    public function down(): void
    {
        $db = DB::connection('bottele');
        foreach ($db->table('bot_personnel')->where('department', 'cs')->whereNotNull('telegram_user_id')->get() as $cs) {
            $db->table('bot_telegram_contacts')->insert(['role' => 'cs', 'name' => $cs->name, 'telegram_user_id' => $cs->telegram_user_id]);
        }
        Schema::connection('bottele')->dropIfExists('bot_personnel_schedule');
        Schema::connection('bottele')->dropIfExists('bot_personnel');
    }
};
