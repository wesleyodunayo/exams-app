<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An applicant can upload several credentials and supporting documents (the passport photo stays a single file).
        Schema::create('applicant_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_id')->constrained()->cascadeOnDelete();
            $table->string('label', 100)->nullable();     // what the applicant calls it, e.g. "Degree certificate"
            $table->string('original_name');              // the file's name when it was uploaded
            $table->string('path');                       // on the private disk
            $table->timestamps();

            $table->index('applicant_id');
        });

        // Carry over the single credential every existing applicant already uploaded, so nobody loses a file.
        // The old credential_path column is left in place but is no longer used.
        DB::table('applicants')->whereNotNull('credential_path')->orderBy('id')->each(function ($a) {
            DB::table('applicant_documents')->insert([
                'applicant_id' => $a->id,
                'label' => 'Credential',
                'original_name' => basename($a->credential_path),
                'path' => $a->credential_path,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_documents');
    }
};
