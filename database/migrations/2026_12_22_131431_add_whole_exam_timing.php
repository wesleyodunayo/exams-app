<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An exam can have one time limit for the whole exam instead of a timer on each question. Then the
 * attempt holds the deadline, and with forward_only off the candidate moves freely between questions,
 * flagging any to come back to. The question on screen then goes in attempts.current_position, which
 * was already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            // per_question: a timer on each question (forward only); whole_exam: one time limit
            $table->string('timing', 20)->default('per_question')->after('forward_only');
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('timing');
        });

        Schema::table('attempts', function (Blueprint $table) {
            // Whole-exam timing only: set when the candidate starts, and moved by pauses and time given back
            $table->timestamp('deadline_at')->nullable()->after('started_at');
        });

        Schema::table('attempt_questions', function (Blueprint $table) {
            $table->boolean('flagged')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('attempt_questions', fn (Blueprint $table) => $table->dropColumn('flagged'));
        Schema::table('attempts', fn (Blueprint $table) => $table->dropColumn('deadline_at'));
        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn(['timing', 'duration_minutes']));
    }
};
