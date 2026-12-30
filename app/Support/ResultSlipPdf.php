<?php

namespace App\Support;

use App\Models\Exam;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;

/**
 * Result slips as a PDF, one A5 page each, with the organisation's name, colour and logo. Made from
 * the page alone: nothing is fetched from the internet or read from disk while it is drawn.
 */
class ResultSlipPdf
{
    /**
     * Slips in one PDF at most. Each adds about half a megabyte of memory while it is drawn, so a
     * whole large exam at once would run out on a small server; bigger exams come in parts.
     */
    public const PER_FILE = 100;

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  as the results screens use them
     */
    public static function render(Exam $exam, Collection $rows): string
    {
        $branding = Branding::current();

        $html = View::make('results.pdf.slips', [
            'exam' => $exam,
            'rows' => $rows,
            'brandName' => $branding->name(),
            'brandColour' => $branding->colour() ?? Branding::STANDARD_COLOUR,
            'logo' => $branding->logoDataUri(),
            'signing' => $branding->signing(),
        ])->render();

        $options = new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans', // has ₦ and the other characters names use
            'tempDir' => sys_get_temp_dir(),
        ]);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A5');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** A file name from the exam and, for one slip, the candidate's number, or for a part of many, its number. */
    public static function filename(Exam $exam, ?string $number = null, ?int $part = null): string
    {
        return str($exam->title)->slug()
            ->append($number ? '-'.str($number)->slug() : '-result-slips')
            ->append($part ? '-part-'.$part : '')
            ->append('.pdf')->toString();
    }

    /**
     * The parts a number of slips comes in, as [part => 'slips 1 to 100'].
     *
     * @return array<int, string>
     */
    public static function parts(int $count): array
    {
        $parts = [];
        for ($part = 1; ($part - 1) * self::PER_FILE < $count; $part++) {
            $parts[$part] = 'slips '.(($part - 1) * self::PER_FILE + 1).' to '.min($count, $part * self::PER_FILE);
        }

        return $parts;
    }
}
