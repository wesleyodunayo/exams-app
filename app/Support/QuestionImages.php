<?php

namespace App\Support;

use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pictures on questions and their answer options, kept on the organisation's private uploads disk
 * (App\Support\DocumentStorage). A new version of a question shares its pictures with the old one,
 * so a file is only deleted once no question or option uses it any more.
 */
class QuestionImages
{
    public const FOLDER = 'question-images';

    /** Largest picture, in kilobytes. */
    public const MAX_KB = 2048;

    /** @return list<string> */
    public static function rules(): array
    {
        return ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:'.self::MAX_KB];
    }

    public static function store(UploadedFile $file): string
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'png');

        return DocumentStorage::disk()->putFileAs(self::FOLDER, $file, Str::uuid().'.'.$extension);
    }

    /**
     * Where the browser fetches a question's picture: the staff address, the candidate's own during
     * the exam, or the practice student's own (pass 'prep'). The file name in the address lets browsers keep the picture.
     */
    public static function questionUrl(Question $question, bool|string $forCandidate = false): ?string
    {
        return $question->image_path
            ? route(self::routeFor($forCandidate, 'question'), ['question' => $question->id, 'v' => pathinfo($question->image_path, PATHINFO_FILENAME)])
            : null;
    }

    public static function optionUrl(QuestionOption $option, bool|string $forCandidate = false): ?string
    {
        return $option->image_path
            ? route(self::routeFor($forCandidate, 'option'), ['option' => $option->id, 'v' => pathinfo($option->image_path, PATHINFO_FILENAME)])
            : null;
    }

    private static function routeFor(bool|string $forCandidate, string $kind): string
    {
        return match ($forCandidate) {
            'prep' => 'prep.image.'.$kind,
            true => 'candidate.exam.image.'.$kind,
            default => 'question-images.'.$kind,
        };
    }

    public static function serve(string $path): StreamedResponse
    {
        abort_unless(DocumentStorage::disk()->exists($path), 404);

        // Never changes at this address, but is only for whoever may see the question
        return DocumentStorage::disk()->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Delete the files among these that nothing refers to any more.
     *
     * @param  iterable<int, string|null>  $paths
     */
    public static function deleteUnused(iterable $paths): void
    {
        foreach (collect($paths)->filter()->unique() as $path) {
            $used = Question::withTrashed()->where('image_path', $path)->exists()
                || QuestionOption::where('image_path', $path)->exists();

            if (! $used) {
                DocumentStorage::disk()->delete($path);
            }
        }
    }
}
