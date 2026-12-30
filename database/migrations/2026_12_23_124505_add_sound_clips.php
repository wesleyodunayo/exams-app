<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sound clips (an add-on): the exam page listens throughout, and keeps short clips only when there is
     * talking or noise. Each exam says whether it listens, each attempt how its microphone fared.
     */
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('sound_clips')->default(false)->after('webcam_snapshots');
        });

        Schema::table('attempts', function (Blueprint $table) {
            $table->string('microphone', 10)->nullable()->after('camera'); // working | refused | missing
        });

        Schema::create('attempt_sound_clips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('mime', 40);
            $table->unsignedInteger('size_bytes');
            $table->unsignedTinyInteger('seconds');
            $table->unsignedTinyInteger('loudness'); // 0 to 100, the loudest moment
            $table->timestamp('taken_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempt_sound_clips');

        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn('microphone');
        });

        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn('sound_clips');
        });
    }
};
