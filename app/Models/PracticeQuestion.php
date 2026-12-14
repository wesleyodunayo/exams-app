<?php

namespace App\Models;

use Database\Factories\PracticeQuestionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One question of the practice exam (/practice). Everyday questions only: anyone can see them,
 * so they are kept apart from the question bank and must never be real exam questions.
 */
class PracticeQuestion extends Model
{
    /** @use HasFactory<PracticeQuestionFactory> */
    use HasFactory;

    public const TYPES = [
        'single_choice' => 'One correct answer',
        'true_false' => 'True or false',
        'multi_select' => 'Several correct answers',
    ];

    public const MAX_OPTIONS = 6;

    /** More than this would make the practice longer than it needs to be. */
    public const MAX_QUESTIONS = 20;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'correct' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    /** The right answers as text, for the list and the end-of-practice summary. */
    public function correctText(): string
    {
        return collect($this->correct)->map(fn ($n) => $this->options[$n - 1] ?? null)->filter()->implode(', ');
    }

    /**
     * What a practice run keeps in the session when it starts, so editing a question
     * never changes a run that is already under way.
     *
     * @return array{stem: string, type: string, options: list<string>, correct: list<int>}
     */
    public function snapshot(): array
    {
        return [
            'stem' => $this->stem,
            'type' => $this->type,
            'options' => array_values($this->options),
            'correct' => array_values(array_map('intval', $this->correct)),
        ];
    }
}
