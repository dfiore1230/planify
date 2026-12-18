<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('image_url', 2000)->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'deleted_at', 'created_at']);
        });

        Schema::create('event_chat_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('event_chat_messages')->cascadeOnDelete();
            $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['message_id', 'reporter_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_chat_reports');
        Schema::dropIfExists('event_chat_messages');
    }
};
