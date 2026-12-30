<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks a person took off a result, with the reason, such as a student who was away from the exam
     * tab for too long. Kept apart from the automatic tab-away penalty, and never deleted: one taken
     * back stays here with who took it back and why.
     */
    public function up(): void
    {
        Schema::create('result_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained()->cascadeOnDelete();
            $table->decimal('marks', 7, 2);
            $table->string('reason', 500); // the candidate reads it
            $table->string('made_as', 20); // exam_office or staff
            $table->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_deductions');
    }
};
