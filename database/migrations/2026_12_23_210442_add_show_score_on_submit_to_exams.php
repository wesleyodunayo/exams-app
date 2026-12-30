<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Whether candidates see their score as soon as they submit, such as for a class test. */
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('show_score_on_submit')->default(false)->after('result_release');
        });
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn('show_score_on_submit');
        });
    }
};
