<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The questions of the practice exam at /practice. Kept apart from the question bank on purpose:
     * they are shown to anyone, so they must never be real exam questions.
     */
    public function up(): void
    {
        Schema::create('practice_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('position')->default(0);
            $table->text('stem');
            $table->string('type', 20); // single_choice, true_false, multi_select (plain string, no DB enum)
            $table->json('options');    // the answer texts, in order
            $table->json('correct');    // which of them are right, counted from 1
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // The questions the practice exam started with, so it works straight away
        $now = now();
        $start = [
            ['What is 7 + 5?', 'single_choice', ['10', '12', '13', '15'], [2]],
            ['Lagos is a city in Nigeria.', 'true_false', ['True', 'False'], [1]],
            ['Which of these are colours?', 'multi_select', ['Red', 'Table', 'Blue', 'Green'], [1, 3, 4]],
            ['Which month comes after March?', 'single_choice', ['February', 'April', 'May', 'June'], [2]],
            ['How many minutes are in one hour?', 'single_choice', ['30', '60', '90', '100'], [2]],
        ];

        foreach ($start as $i => [$stem, $type, $options, $correct]) {
            DB::table('practice_questions')->insert([
                'position' => $i + 1, 'stem' => $stem, 'type' => $type,
                'options' => json_encode($options), 'correct' => json_encode($correct),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('practice_questions');
    }
};
