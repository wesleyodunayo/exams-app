<?php

namespace App\Models;

use App\Support\OrgType;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamCategory extends Model
{
    public const KINDS = [
        'staff_cadre' => ':People from a list',
        'intern_discipline' => 'Applicants who register',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class);
    }

    /**
     * The types to offer for a category: applicant categories only while the applicant portal is on,
     * except that a category keeps the type it already has.
     *
     * @return array<string, string>
     */
    public static function kindsFor(?string $currentKind = null): array
    {
        return array_filter(
            array_map(OrgType::fill(...), self::KINDS),
            fn (string $kind) => $kind !== 'intern_discipline' || $kind === $currentKind || Settings::on('features.applicant_portal'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function kindLabel(): string
    {
        return OrgType::fill(self::KINDS[$this->kind] ?? $this->kind);
    }
}
