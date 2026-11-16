<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - lesson_sessions: a live lesson a teacher schedules for a class, with a Zoom or Google Meet link
 *   made through their API (or a link the teacher pastes).
 * - class_messages: one bulk SMS / email a teacher sent to a class. The individual messages are in
 *   notification_messages, found by the idempotency key "class.message.{id}.…".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('duration_minutes')->default(40);
            // zoom | meet | link (a meeting link the teacher pasted)
            $table->string('provider', 10);
            $table->string('join_url', 500);
            $table->string('host_url', 1500)->nullable();
            $table->string('external_id', 120)->nullable();
            $table->string('passcode', 40)->nullable();
            $table->string('status', 12)->default('scheduled');
            $table->dateTime('reminder_sent_at')->nullable();
            $table->timestamps();

            $table->index(['classroom_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
        });

        Schema::create('class_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            // sms | mail | both
            $table->string('channel', 10);
            // students | guardians | both
            $table->string('audience', 10);
            $table->string('subject', 150)->nullable();
            $table->text('body');
            $table->unsignedSmallInteger('recipients')->default(0);
            $table->unsignedSmallInteger('skipped')->default(0);
            $table->timestamps();

            $table->index(['teacher_id', 'created_at']);
            $table->index(['classroom_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_messages');
        Schema::dropIfExists('lesson_sessions');
    }
};
