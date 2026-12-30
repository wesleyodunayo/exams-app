<?php

namespace App\Http\Controllers\Invigilator;

use App\Http\Controllers\Concerns\GuardsInvigilation;
use App\Http\Controllers\Controller;
use App\Models\ExamSession;
use App\Services\LiveSitting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** The invigilator's live view of a sitting: the page, and the part of it that refreshes by itself. */
class LiveSittingController extends Controller
{
    use GuardsInvigilation;

    public function __construct(private LiveSitting $live) {}

    public function show(Request $request, ExamSession $sitting): View
    {
        $this->guard($request, $sitting);
        $sitting->load('exam.sections');

        return view('invigilator.live', ['sitting' => $sitting] + $this->boardData($sitting));
    }

    /** Fetched by the page every few seconds. */
    public function board(Request $request, ExamSession $sitting): View
    {
        $this->guard($request, $sitting);
        $sitting->load('exam.sections');

        return view('invigilator.partials.live-board', ['sitting' => $sitting] + $this->boardData($sitting));
    }

    /** @return array{rows: Collection<int, array<string, mixed>>, summary: array<string, int>, charts: array<string, array<string, mixed>>} */
    private function boardData(ExamSession $sitting): array
    {
        $rows = $this->live->rows($sitting);

        $summary = $this->live->summary($rows);

        return ['rows' => $rows, 'summary' => $summary, 'charts' => $this->live->charts($rows, $summary)];
    }
}
