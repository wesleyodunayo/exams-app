<?php

namespace App\Http\Requests\Bank;

use App\Models\Question;
use App\Models\Topic;
use App\Support\QuestionImages;
use App\Support\QuestionNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class QuestionRequest extends FormRequest
{
    private array $normalized = [];

    public function authorize(): bool
    {
        return true; // the controller checks the policy
    }

    public function rules(): array
    {
        return [
            'topic_id' => ['required', Rule::in(Topic::choicesFor($this->user())->modelKeys())],
            'bank' => ['nullable', Rule::in(array_keys(Question::BANKS))],
            'type' => ['required', Rule::in(array_keys(Question::TYPES))],
            'stem' => ['required', 'string', 'max:5000'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'time_seconds' => ['nullable', 'integer', 'between:5,1800'],
            'review_due_on' => ['nullable', 'date', 'after:today'],
            'options' => ['nullable', 'array', 'max:12'],
            'options.*.body' => ['nullable', 'string', 'max:1000'],
            'correct_tf' => ['nullable', Rule::in(['true', 'false'])],
            'image' => QuestionImages::rules(),
            'remove_image' => ['nullable', 'boolean'],
            'options.*.image' => QuestionImages::rules(),
            'options.*.keep_image' => ['nullable', 'string', 'max:255'],
            'options.*.remove_image' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'topic_id.required' => 'Choose a topic.',
            'topic_id.in' => 'Choose a topic from the list.',
            'stem.required' => 'Write the question.',
            'review_due_on.after' => 'The review date must be in the future.',
            'image.mimes' => 'The picture must be a PNG, JPG or WebP file.',
            'image.max' => 'The picture must be 2 MB or smaller.',
            'options.*.image.mimes' => 'Each answer picture must be a PNG, JPG or WebP file.',
            'options.*.image.max' => 'Each answer picture must be 2 MB or smaller.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('type')) {
                return;
            }

            $type = (string) $this->input('type');
            $bodies = [];
            $correct = [];
            $images = [];
            $position = 0;
            $keepable = $this->keepableImages();

            foreach ((array) $this->input('options', []) as $key => $row) {
                $bodies[$position] = $row['body'] ?? '';
                $images[$position] = $this->optionImage((string) $key, $row, $keepable);

                if ($type === 'multi_select' && ! empty($row['is_correct'])) {
                    $correct[] = $position;
                }
                if ($type === 'single_choice' && (string) $this->input('correct_single') === (string) $key) {
                    $correct[] = $position;
                }
                $position++;
            }

            if ($type === 'true_false') {
                $tf = $this->input('correct_tf');
                $correct = $tf === 'true' ? [0] : ($tf === 'false' ? [1] : []);
            }

            $result = QuestionNormalizer::normalize($type, $bodies, $correct, $images);

            foreach ($result['errors'] as $message) {
                $validator->errors()->add('options', $message);
            }

            $this->normalized = $result['options'];
        });
    }

    /** The question's own columns. */
    public function questionAttributes(): array
    {
        return $this->safe()->only(['topic_id', 'type', 'stem', 'explanation', 'time_seconds', 'review_due_on']);
    }

    /**
     * The checked options, in their final order. Each 'image' is a new upload, the path of a picture the
     * option already had, or null.
     *
     * @return list<array{body: string, is_correct: bool, pin_last: bool, position: int, image: UploadedFile|string|null}>
     */
    public function normalizedOptions(): array
    {
        return $this->normalized;
    }

    /** The question's picture: a new upload, true to take it away, or null to leave it as it is. */
    public function questionImage(): UploadedFile|bool|null
    {
        return $this->file('image') ?? ($this->boolean('remove_image') ? true : null);
    }

    /**
     * An option's picture: a new upload, else the one it already had unless it is being taken away.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keepable
     */
    private function optionImage(string $key, array $row, array $keepable): UploadedFile|string|null
    {
        if ($upload = $this->file('options.'.$key.'.image')) {
            return $upload;
        }

        $kept = $row['keep_image'] ?? null;

        // Only a picture this question's options already use can be kept, never any other stored file
        return ! empty($row['remove_image']) || ! in_array($kept, $keepable, true) ? null : $kept;
    }

    /** @return list<string> */
    private function keepableImages(): array
    {
        $question = $this->route('question');

        return $question instanceof Question ? $question->options()->whereNotNull('image_path')->pluck('image_path')->all() : [];
    }
}
