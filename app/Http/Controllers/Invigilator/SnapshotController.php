<?php

namespace App\Http\Controllers\Invigilator;

use App\Http\Controllers\Concerns\GuardsInvigilation;
use App\Http\Controllers\Controller;
use App\Models\AttemptSnapshot;
use App\Support\Snapshots;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A webcam photo of a candidate, for the invigilators and exam officers of that exam. */
class SnapshotController extends Controller
{
    use GuardsInvigilation;

    public function __invoke(Request $request, AttemptSnapshot $snapshot): StreamedResponse
    {
        $sitting = $snapshot->attempt->registration->examSession;
        abort_if($sitting === null, 404);
        $this->guard($request, $sitting);

        return Snapshots::serve($snapshot);
    }
}
