<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_logs', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 32)->index();
            $table->string('direction', 8); // IN | OUT
            $table->string('sender_type', 16); // USER | BOT | ADMIN
            $table->text('message')->nullable();
            $table->string('media_url')->nullable();
            $table->string('external_message_id', 64)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_logs');
    }
};
