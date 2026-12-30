<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Students of practice tests (an add-on): they join with an access code, then sign in with email and
     * password. Each code they use gives days of access; each test they take keeps its questions and answers.
     */
    public function up(): void
    {
        Schema::create('prep_students', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->string('active_session_token_hash', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('prep_codes', function (Blueprint $table) {
            $table->foreignId('prep_student_id')->nullable()->after('prep_code_batch_id')->constrained()->nullOnDelete();
            $table->timestamp('access_ends_at')->nullable()->after('used_at');
        });

        Schema::create('prep_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prep_test_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 10); // study | mock, as the test was when started
            $table->timestamp('started_at');
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('question_count');
            $table->unsignedSmallInteger('correct_count')->default(0);
            $table->timestamps();
            $table->index(['prep_student_id', 'prep_test_id']);
        });

        Schema::create('prep_attempt_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->json('chosen')->nullable(); // option ids
            $table->boolean('is_correct')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->unique(['prep_attempt_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prep_attempt_questions');
        Schema::dropIfExists('prep_attempts');

        Schema::table('prep_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('prep_student_id');
            $table->dropColumn('access_ends_at');
        });

        Schema::dropIfExists('prep_students');
    }
};
