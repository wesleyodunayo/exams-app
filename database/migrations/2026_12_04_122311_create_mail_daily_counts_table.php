<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many emails the system sent each day (UTC, the day Resend counts by), for the daily limit
        Schema::create('mail_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->string('day', 10)->unique();   // Y-m-d in UTC
            $table->unsignedInteger('sent')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_daily_counts');
    }
};
