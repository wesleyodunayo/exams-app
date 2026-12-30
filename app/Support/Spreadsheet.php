<?php

namespace App\Support;

use DateTimeInterface;
use Generator;
use Illuminate\Http\UploadedFile;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Uploaded lists and downloads, as CSV or Excel (.xlsx). Reading gives the same plain text rows for
 * both, so an import checks a spreadsheet exactly as it checks a CSV file.
 */
class Spreadsheet
{
    /** What an upload may be. */
    public const UPLOAD_RULES = ['required', 'file', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx', 'max:2048'];

    /** The formats a download can be asked for, by ?format= */
    public const FORMATS = ['csv', 'xlsx'];

    /**
     * Every row of the file's first sheet, the header first, each cell as text.
     * Blank rows are kept, so row numbers in messages match what the person sees.
     *
     * @return Generator<int, list<string>>
     */
    public static function rows(UploadedFile $file): Generator
    {
        if (self::isExcel($file)) {
            $reader = SimpleExcelReader::create($file->getRealPath(), 'xlsx')->noHeaderRow()->preserveEmptyRows();

            foreach ($reader->getRows() as $cells) {
                yield self::asText($cells);
            }

            $reader->close();

            return;
        }

        $handle = fopen($file->getRealPath(), 'r');

        try {
            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                yield array_map(fn ($cell) => (string) $cell, $cells);
            }
        } finally {
            fclose($handle);
        }
    }

    /** CSV or Excel, from ?format=, CSV unless Excel is asked for. */
    public static function format(?string $asked): string
    {
        return in_array($asked, self::FORMATS, true) ? $asked : 'csv';
    }

    /**
     * A download of the header and rows, as CSV or Excel.
     *
     * @param  list<string>  $header
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function download(string $name, array $header, iterable $rows, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'ems-xlsx-');
            $writer = SimpleExcelWriter::create($path, 'xlsx')->noHeaderRow()->addRow($header);
            foreach ($rows as $row) {
                $writer->addRow(array_values($row));
            }
            $writer->close();

            return response()->download($path, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads accented names correctly
            fputcsv($out, $header, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_values($row), ',', '"', '');
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function isExcel(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'xlsx';
    }

    /**
     * Excel keeps numbers and dates as such: give them back as text. A phone number Excel took for a
     * number has already lost its leading zero, so the upload page asks for such columns as text.
     *
     * @param  array<int, mixed>  $cells
     * @return list<string>
     */
    private static function asText(array $cells): array
    {
        if ($cells === []) {
            return [];
        }

        $text = array_fill(0, max(array_keys($cells)) + 1, '');
        foreach ($cells as $index => $value) {
            $text[$index] = match (true) {
                $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                is_bool($value) => $value ? 'true' : 'false',
                is_float($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
                default => (string) $value,
            };
        }

        return $text;
    }
}
