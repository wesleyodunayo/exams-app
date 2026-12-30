<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Webcam snapshots (an add-on): each exam says whether it takes them, each attempt how its camera
     * fared, and each photo is a small JPEG on the organisation's private uploads disk.
     */
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('webcam_snapshots')->default(false)->after('shuffle_options');
        });

        Schema::table('attempts', function (Blueprint $table) {
            $table->string('camera', 10)->nullable()->after('user_agent'); // working | refused | missing
        });

        Schema::create('attempt_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('reason', 10); // start | interval | return
            $table->unsignedInteger('size_bytes');
            $table->timestamp('taken_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempt_snapshots');

        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn('camera');
        });

        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn('webcam_snapshots');
        });
    }
};
