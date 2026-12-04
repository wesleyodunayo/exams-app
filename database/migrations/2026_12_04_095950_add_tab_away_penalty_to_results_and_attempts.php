<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tab-away penalty. total_marks becomes the final score that ranks and pass/fail use;
 * raw_marks keeps the score from the answers alone, which the penalty never changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->decimal('raw_marks', 7, 2)->nullable()->after('exam_id');
            $table->decimal('penalty_marks', 7, 2)->default(0)->after('raw_marks');
            $table->unsignedSmallInteger('penalty_absences')->default(0)->after('penalty_marks'); // absences longer than allowed
            $table->json('penalty_rule')->nullable()->after('penalty_absences'); // the rule in force when the candidate submitted
            $table->boolean('penalty_waived')->default(false)->after('penalty_rule');
            $table->text('penalty_waiver_reason')->nullable()->after('penalty_waived');
            $table->foreignId('penalty_waived_by')->nullable()->after('penalty_waiver_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('penalty_waived_at')->nullable()->after('penalty_waived_by');
        });

        // Every result so far had no penalty, so its score from the answers is its total
        DB::table('results')->update(['raw_marks' => DB::raw('total_marks')]);

        Schema::table('attempts', function (Blueprint $table) {
            $table->timestamp('last_heartbeat_at')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn('last_heartbeat_at');
        });

        Schema::table('results', function (Blueprint $table) {
            $table->dropConstrainedForeignId('penalty_waived_by');
            $table->dropColumn(['raw_marks', 'penalty_marks', 'penalty_absences', 'penalty_rule', 'penalty_waived', 'penalty_waiver_reason', 'penalty_waived_at']);
        });
    }
};
