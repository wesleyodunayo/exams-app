<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An exam sent to an exam-hall server: while one is open (not returned or cancelled), the exam is
     * locked here. The hall key opens the packages both ways, and is kept encrypted with the app key.
     */
    public function up(): void
    {
        Schema::create('hall_transfers', function (Blueprint $table) {
            $table->id();
            $table->uuid('package_id')->unique();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->text('hall_key');
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at');
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['exam_id', 'returned_at', 'cancelled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hall_transfers');
    }
};
