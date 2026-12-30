<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Branding;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The organisation's name, colour and logo on its sign-in pages, exam screen and result slips, and who signs its printed results. */
class BrandingController extends Controller
{
    public function edit(): View
    {
        return view('admin.branding.edit', ['branding' => Branding::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'colour' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // No SVG: it can carry scripts
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove_logo' => ['nullable', 'boolean'],
            'signer_name' => ['nullable', 'string', 'max:80'],
            'signer_title' => ['nullable', 'string', 'max:60'],
            // PNG or JPG only: they go into PDFs, which cannot draw WebP
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove_signature' => ['nullable', 'boolean'],
            'seal' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove_seal' => ['nullable', 'boolean'],
        ], [
            'signature.mimes' => 'The signature must be a PNG or JPG picture.',
            'signature.max' => 'The signature must be 1 MB or smaller.',
            'signature.dimensions' => 'The signature must be at most 2000 pixels wide and high.',
            'seal.mimes' => 'The seal must be a PNG or JPG picture.',
            'seal.max' => 'The seal must be 1 MB or smaller.',
            'seal.dimensions' => 'The seal must be at most 2000 pixels wide and high.',
            'colour.regex' => 'Write the colour as # and six letters or digits, for example '.Branding::STANDARD_COLOUR.'.',
            'logo.mimes' => 'The logo must be a PNG, JPG or WebP picture.',
            'logo.max' => 'The logo must be 1 MB or smaller.',
            'logo.dimensions' => 'The logo must be at most 2000 pixels wide and high.',
        ]);

        // A standard-colour checkbox sends no colour at all
        $colour = $request->boolean('standard_colour') ? null : ($data['colour'] ?? null);

        if ($colour !== null && ! Branding::readableWithWhiteText($colour)) {
            throw ValidationException::withMessages(['colour' => 'That colour is too light: white writing on its buttons would be hard to read. Choose a darker shade.']);
        }

        $branding = Branding::current();
        $changes = $branding->save($data['name'] ?? null, $colour, $request->file('logo'), $request->boolean('remove_logo'), $request->user());
        $signing = $branding->saveSigning(
            $data['signer_name'] ?? null, $data['signer_title'] ?? null,
            $request->file('signature'), $request->boolean('remove_signature'),
            $request->file('seal'), $request->boolean('remove_seal'),
            $request->user(),
        );

        if (! $changes && ! $signing) {
            return redirect()->route('admin.branding.edit')->with('status', 'Nothing changed.');
        }

        if ($changes) {
            Audit::record('admin.branding.update', 'settings', 'Changed the branding · '.implode('; ', $changes));
        }

        // Who signs results is worth a second look in the log
        if ($signing) {
            Audit::record('admin.signature.update', 'settings', 'Changed the signature and seal · '.implode('; ', $signing));
        }

        return redirect()->route('admin.branding.edit')->with('status', 'Branding saved. '.ucfirst(OrgType::people()).' see it on their next page.');
    }
}
