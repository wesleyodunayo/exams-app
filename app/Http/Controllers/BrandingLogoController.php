<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Branding;
use App\Support\DocumentStorage;
use Symfony\Component\HttpFoundation\Response;

/** The organisation's logo, for its pages before anyone signs in. Its address changes with every upload. */
class BrandingLogoController extends Controller
{
    public function __invoke(): Response
    {
        $path = Branding::current()->logoPath();

        abort_if($path === null || ! DocumentStorage::disk()->exists($path), 404);

        return DocumentStorage::disk()->response($path, null, ['Cache-Control' => 'public, max-age=31536000, immutable']);
    }
}
