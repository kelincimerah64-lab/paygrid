<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 190);
            $table->string('urgency', 10)->default('low'); // low|medium|high|critical
            $table->unsignedTinyInteger('urgency_rank')->default(1); // 1=low..4=critical, kept in sync with urgency so sorting avoids dialect-specific FIELD()/CASE SQL
            $table->string('status', 10)->default('open'); // open|resolved
            $table->json('channels_seen'); // e.g. ["telegram","whatsapp"]
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'urgency_rank', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_incidents');
    }
};
