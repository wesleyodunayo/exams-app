<?php

namespace App\Http\Requests\Officer;

use App\Enums\AddOn;
use App\Models\Exam;
use App\Support\AddOns;
use App\Support\CentreNetwork;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // access is enforced by the route middleware
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'shuffle_questions' => $this->boolean('shuffle_questions'),
            'shuffle_options' => $this->boolean('shuffle_options'),
            'show_score_on_submit' => $this->boolean('show_score_on_submit'),
        ]);

        // Only on the form while the organisation has the add-on; otherwise what is stored is kept
        if (AddOns::has(AddOn::WebcamSnapshots)) {
            $this->merge(['webcam_snapshots' => $this->boolean('webcam_snapshots')]);
        }

        if (AddOns::has(AddOn::SoundClips)) {
            $this->merge(['sound_clips' => $this->boolean('sound_clips')]);
        }

        // One choice on the form sets both the timing and whether candidates can go back
        if ($movement = Exam::MOVEMENT[(string) $this->input('movement')] ?? null) {
            $this->merge(['timing' => $movement[0], 'forward_only' => $movement[1]]);
        }
    }

    public function rules(): array
    {
        return [
            'exam_category_id' => ['required', Rule::exists('exam_categories', 'id')->where('is_active', true)],
            'title' => ['required', 'string', 'max:255'],
            'cycle_year' => ['nullable', 'integer', 'between:2000,2100'],
            'paper_mode' => ['required', Rule::in(['fixed_set', 'pool_draw'])],

            'pass_mark_type' => ['required', Rule::in(['percentage', 'absolute'])],
            'pass_mark' => array_values(array_filter([
                'required', 'numeric', 'min:0',
                $this->input('pass_mark_type') === 'percentage' ? 'max:100' : null,
            ])),
            'negative_mark_fraction' => ['required', 'numeric', 'between:0,1'],
            'top_n' => ['nullable', 'integer', 'min:1'],
            'tie_break_rule' => ['nullable', Rule::in(['field_section_score', 'earliest_submission'])],
            'result_release' => ['required', Rule::in(['hidden', 'pass_fail', 'full_breakdown'])],
            'show_score_on_submit' => ['boolean'],

            'shuffle_questions' => ['boolean'],
            'shuffle_options' => ['boolean'],
            'webcam_snapshots' => ['sometimes', 'boolean'],
            'sound_clips' => ['sometimes', 'boolean'],
            'movement' => ['required', Rule::in(array_keys(Exam::MOVEMENT))],
            'timing' => ['required', Rule::in(['per_question', 'whole_exam'])],
            'forward_only' => ['boolean'],
            'duration_minutes' => ['nullable', 'required_if:timing,whole_exam', 'integer', 'between:1,600'],
            'allowed_networks' => CentreNetwork::rules(),

            'sections' => ['required', 'array', 'min:1', 'max:20'],
            'sections.*.id' => ['nullable', 'integer'],
            'sections.*.title' => ['required', 'string', 'max:255'],
            'sections.*.instructions' => ['nullable', 'string', 'max:2000'],
            'sections.*.question_count' => ['required', 'integer', 'between:1,500'],
            'sections.*.seconds_per_question' => ['nullable', 'required_if:timing,per_question', 'integer', 'between:5,1800'],
            'sections.*.marks_per_question' => ['required', 'numeric', 'between:0.25,100'],
        ];
    }

    public function messages(): array
    {
        return [
            'sections.required' => 'Add at least one section.',
            'sections.*.title.required' => 'Every section needs a title.',
            'sections.*.question_count.required' => 'Every section needs a question count.',
            'pass_mark.max' => 'A percentage pass mark cannot be more than 100.',
            'duration_minutes.required_if' => 'Say how many minutes the whole exam lasts.',
            'sections.*.seconds_per_question.required_if' => 'Every section needs its seconds per question.',
        ];
    }

    /** Exam columns only (everything except the sections list). */
    public function examAttributes(): array
    {
        $attributes = $this->safe()->except(['sections', 'movement']);

        // Only sent while the network restriction is switched on; otherwise what is stored is kept
        if (array_key_exists('allowed_networks', $attributes)) {
            $attributes['allowed_networks'] = CentreNetwork::parse($attributes['allowed_networks']) ?: null;
        }

        // The time limit belongs to whole-exam timing only
        if ($attributes['timing'] !== 'whole_exam') {
            $attributes['duration_minutes'] = null;
        }

        return $attributes;
    }
}
