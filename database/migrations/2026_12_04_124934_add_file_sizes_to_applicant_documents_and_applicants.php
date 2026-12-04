<?php

use App\Support\DocumentStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sizes of stored files, so the app can stop uploads before the free storage allowance runs out
        Schema::table('applicant_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('size_bytes')->default(0)->after('path');
        });
        Schema::table('applicants', function (Blueprint $table) {
            $table->unsignedBigInteger('passport_size_bytes')->default(0)->after('passport_path');
        });

        // Fill in the files that are already stored; a file that is gone counts as nothing
        $size = function (?string $path): int {
            try {
                return $path && DocumentStorage::disk()->exists($path) ? (int) DocumentStorage::disk()->size($path) : 0;
            } catch (Throwable) {
                return 0;
            }
        };

        DB::table('applicant_documents')->orderBy('id')->each(function ($doc) use ($size) {
            DB::table('applicant_documents')->where('id', $doc->id)->update(['size_bytes' => $size($doc->path)]);
        });
        DB::table('applicants')->whereNotNull('passport_path')->orderBy('id')->each(function ($a) use ($size) {
            DB::table('applicants')->where('id', $a->id)->update(['passport_size_bytes' => $size($a->passport_path)]);
        });
    }

    public function down(): void
    {
        Schema::table('applicant_documents', function (Blueprint $table) {
            $table->dropColumn('size_bytes');
        });
        Schema::table('applicants', function (Blueprint $table) {
            $table->dropColumn('passport_size_bytes');
        });
    }
};
