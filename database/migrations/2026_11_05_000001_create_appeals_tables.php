<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A candidate asks for a result to be checked. The exam office reviews it and records a decision.
        // It never edits what the candidate answered.
        Schema::create('appeals', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->nullable()->unique();   // RM-2026-0001, set after insert from the id
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_registration_id')->constrained()->cascadeOnDelete();
            $table->string('category', 20);                           // answer_key, time_lost, answers_wrong, flag, other
            $table->text('details')->nullable();
            $table->string('raised_via', 12)->default('candidate');   // candidate or office
            $table->foreignId('raised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('open');           // open, in_review, decided
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('review_started_at')->nullable();
            $table->string('outcome', 20)->nullable();               // result_corrected, result_stands, other_action
            $table->text('decision_note')->nullable();                // the candidate reads this
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->json('result_before')->nullable();                // total, max, percentage, passed
            $table->json('result_after')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->index(['exam_id', 'status']);
            $table->index('exam_registration_id');
        });

        // The answer key of a bank question, corrected for one exam. Scoring uses the newest row for an
        // exam and question instead of the options in the bank.
        Schema::create('answer_key_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->json('old_option_ids');
            $table->json('new_option_ids');
            $table->text('reason');
            $table->foreignId('appeal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('attempts_rescored')->default(0);
            $table->unsignedInteger('results_changed')->default(0);
            $table->timestamps();

            $table->index(['exam_id', 'question_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('answer_key_corrections');
        Schema::dropIfExists('appeals');
    }
};
