<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('active_session_token_hash', 64)->nullable();
        });

        Schema::table('applicants', function (Blueprint $table) {
            $table->string('active_session_token_hash', 64)->nullable();
        });

        Schema::table('exam_registrations', function (Blueprint $table) {
            $table->string('active_session_token_hash', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exam_registrations', function (Blueprint $table) {
            $table->dropColumn('active_session_token_hash');
        });

        Schema::table('applicants', function (Blueprint $table) {
            $table->dropColumn('active_session_token_hash');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('active_session_token_hash');
        });
    }
};
