<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The network addresses an exam may be taken from: the exam centre's IP ranges. A sitting's own list
 * replaces the exam's. Only checked while the organisation has the restriction switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->json('allowed_networks')->nullable();
        });

        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->json('allowed_networks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exam_sessions', fn (Blueprint $table) => $table->dropColumn('allowed_networks'));
        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn('allowed_networks'));
    }
};
