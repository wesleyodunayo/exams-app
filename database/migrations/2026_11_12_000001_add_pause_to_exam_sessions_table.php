<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sitting can be paused when something goes wrong for the whole lab (power, network, an alarm).
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();                       // set while the sitting is paused
            $table->unsignedInteger('paused_seconds')->default(0);            // total time paused so far, for the record
        });
    }

    public function down(): void
    {
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'paused_seconds']);
        });
    }
};
