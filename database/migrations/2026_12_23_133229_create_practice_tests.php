<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Practice tests (an add-on): tests drawn from the practice bank, and the access codes an organisation
     * sells so students can reach them. A batch of codes covers every practice test, or only those chosen.
     */
    public function up(): void
    {
        Schema::create('prep_tests', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('mode', 10)->default('study'); // study | mock
            $table->unsignedSmallInteger('minutes')->nullable(); // null: no time limit
            $table->boolean('is_published')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('prep_test_topic', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_test_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('question_count');
            $table->unique(['prep_test_id', 'topic_id']);
        });

        Schema::create('prep_code_batches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedSmallInteger('days'); // days of access from the day a code is first used
            $table->boolean('all_tests')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('prep_code_batch_test', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_code_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prep_test_id')->constrained()->cascadeOnDelete();
            $table->unique(['prep_code_batch_id', 'prep_test_id']);
        });

        Schema::create('prep_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_code_batch_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20)->unique();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prep_codes');
        Schema::dropIfExists('prep_code_batch_test');
        Schema::dropIfExists('prep_code_batches');
        Schema::dropIfExists('prep_test_topic');
        Schema::dropIfExists('prep_tests');
    }
};
