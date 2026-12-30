<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Practice test access sold online: packages staff put on sale, and what students paid for on Paystack.
     * A paid purchase becomes an access code, made and used for the student, in its package's own batch.
     */
    public function up(): void
    {
        Schema::create('prep_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('price_naira');
            $table->unsignedSmallInteger('days');
            $table->boolean('all_tests')->default(true);
            $table->boolean('is_on_sale')->default(true);
            $table->foreignId('prep_code_batch_id')->nullable()->constrained()->nullOnDelete(); // where its codes go, until its days or tests change
            $table->timestamps();
        });

        Schema::create('prep_package_test', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prep_test_id')->constrained()->cascadeOnDelete();
            $table->unique(['prep_package_id', 'prep_test_id']);
        });

        Schema::create('prep_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prep_student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prep_package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('package_name');
            $table->string('reference', 60)->unique();
            $table->unsignedBigInteger('amount_kobo');
            $table->string('status', 10)->default('pending'); // pending | paid | failed
            $table->foreignId('prep_code_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway_id', 40)->nullable();
            $table->string('channel', 30)->nullable();
            $table->string('note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prep_purchases');
        Schema::dropIfExists('prep_package_test');
        Schema::dropIfExists('prep_packages');
    }
};
