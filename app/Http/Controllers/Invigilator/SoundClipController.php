<?php

namespace App\Http\Controllers\Invigilator;

use App\Http\Controllers\Concerns\GuardsInvigilation;
use App\Http\Controllers\Controller;
use App\Models\AttemptSoundClip;
use App\Support\SoundClips;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A sound clip from a candidate's microphone, for the invigilators and exam officers of that exam. */
class SoundClipController extends Controller
{
    use GuardsInvigilation;

    public function __invoke(Request $request, AttemptSoundClip $clip): StreamedResponse
    {
        $sitting = $clip->attempt->registration->examSession;
        abort_if($sitting === null, 404);
        $this->guard($request, $sitting);

        return SoundClips::serve($clip);
    }
}
