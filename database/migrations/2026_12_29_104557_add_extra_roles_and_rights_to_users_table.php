<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A person's other roles, beside their main one in "role", and the rights given to them or taken
     * from them whatever their roles say. Lists of App\Enums\StaffRole and App\Enums\StaffRight values.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('extra_roles')->nullable();
            $table->json('given_rights')->nullable();
            $table->json('taken_rights')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['extra_roles', 'given_rights', 'taken_rights']);
        });
    }
};
