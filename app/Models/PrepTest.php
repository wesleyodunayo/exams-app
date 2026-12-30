<?php

namespace App\Models;

use Database\Factories\PrepTestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A practice test students take as often as they like: questions drawn from the practice bank, topic by topic. */
class PrepTest extends Model
{
    /** @use HasFactory<PrepTestFactory> */
    use HasFactory;

    /** Study mode shows the answer after each question; mock mode shows them all at the end. */
    public const MODES = [
        'study' => 'Study: the answer after each question',
        'mock' => 'Mock exam: the answers at the end',
    ];

    public const MOST_PER_TOPIC = 200;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'minutes' => 'integer'];
    }

    public function topics(): BelongsToMany
    {
        return $this->belongsToMany(Topic::class, 'prep_test_topic')->withPivot('question_count');
    }

    public function questionCount(): int
    {
        return (int) $this->topics->sum('pivot.question_count');
    }

    /** How many questions a student gets now: each topic gives what it asks for, or all its approved practice questions if fewer. */
    public function questionsAvailable(): int
    {
        $approved = Question::inBank('practice')->where('status', 'approved')
            ->whereIn('topic_id', $this->topics->pluck('id'))
            ->selectRaw('topic_id, count(*) as total')->groupBy('topic_id')->pluck('total', 'topic_id');

        return (int) $this->topics->sum(fn (Topic $topic) => min($topic->pivot->question_count, (int) ($approved[$topic->id] ?? 0)));
    }

    public function modeLabel(): string
    {
        return $this->mode === 'mock' ? 'Mock exam' : 'Study';
    }
}
