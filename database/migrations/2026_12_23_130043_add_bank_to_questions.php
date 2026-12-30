<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each question is in the exam bank or the practice bank (the practice tests add-on). The two never
     * mix: practice questions are never chosen or drawn for an exam, and exam questions never reach practice.
     */
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->string('bank', 10)->default('exam')->after('id');
            $table->index(['bank', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropIndex(['bank', 'status']);
            $table->dropColumn('bank');
        });
    }
};
