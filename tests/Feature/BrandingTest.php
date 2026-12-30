<?php

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/* Each organisation's own name, colour and logo, falling back to ExamSphere. */

beforeEach(function () {
    Storage::fake('local');
});

function brandingAdmin(string $role = 'super_admin'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function saveBranding(array $form, ?User $as = null)
{
    $response = test()->actingAs($as ?? brandingAdmin())->put(route('admin.branding.update'), $form);
    app()->forgetScopedInstances();

    return $response;
}

it('shows ExamSphere when the organisation has no branding of its own', function () {
    $this->get(route('candidate.login'))->assertOk()
        ->assertSee('<title>Candidate sign-in · ExamSphere</title>', false)
        ->assertSee(asset('brand/examsphere-tile.png'))
        ->assertDontSee('--color-blue-700');
});

it('shows the organisation\'s name, colour and logo on the sign-in page', function () {
    saveBranding(['name' => 'Federal Medical Centre', 'colour' => '#1D4ED8', 'logo' => UploadedFile::fake()->image('logo.png', 400, 120)])
        ->assertRedirect(route('admin.branding.edit'))->assertSessionHas('status');

    $logo = Branding::current()->logoPath();
    Storage::disk('local')->assertExists($logo);

    $this->get(route('candidate.login'))->assertOk()
        ->assertSee('<title>Candidate sign-in · Federal Medical Centre</title>', false)
        ->assertSee(Branding::current()->logoUrl())
        ->assertSee('--color-blue-700:#1d4ed8', false);

    // The stacked logo, as on result slips and printouts
    $this->get('/no-such-page')->assertNotFound()->assertSee('Federal Medical Centre');

    $this->get(Branding::current()->logoUrl())->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
    expect(AuditLog::where('action', 'admin.branding.update')->exists())->toBeTrue();
});

it('refuses a colour too light for white writing, and a logo that is not a picture it accepts', function () {
    saveBranding(['colour' => '#ffd84d'])->assertSessionHasErrors('colour');
    saveBranding(['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
        ->assertSessionHasErrors('logo');

    expect(Setting::where('key', 'like', 'brand.%')->count())->toBe(0);
});

it('deletes the old logo when a new one is uploaded or the logo is removed', function () {
    saveBranding(['logo' => UploadedFile::fake()->image('first.png')]);
    $first = Branding::current()->logoPath();

    saveBranding(['logo' => UploadedFile::fake()->image('second.png')]);
    $second = Branding::current()->logoPath();
    $url = Branding::current()->logoUrl();

    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);

    saveBranding(['remove_logo' => 1]);

    Storage::disk('local')->assertMissing($second);
    expect(Branding::current()->logoUrl())->toBe(asset('brand/examsphere-tile.png'));
    $this->get($url)->assertNotFound();
});

it('puts the standard name and colour back when they are emptied', function () {
    saveBranding(['name' => 'Federal Medical Centre', 'colour' => '#1d4ed8']);
    saveBranding(['name' => '', 'colour' => '#1d4ed8', 'standard_colour' => 1]);

    expect(Branding::current()->name())->toBe('ExamSphere')
        ->and(Branding::current()->colour())->toBeNull()
        ->and(Branding::current()->themeCss())->toBe('');
});

it('lets only the super admin change the branding', function () {
    $officer = brandingAdmin('exam_officer');

    $this->actingAs($officer)->get(route('admin.branding.edit'))->assertForbidden();
    saveBranding(['name' => 'Someone Else'], $officer)->assertForbidden();

    expect(Branding::current()->hasOwnName())->toBeFalse();
});

it('keeps branding apart from the system settings and their reset', function () {
    saveBranding(['name' => 'Federal Medical Centre']);

    $this->actingAs(brandingAdmin())->get(route('admin.settings.edit'))->assertDontSee('Back to standard values');
    $this->actingAs(brandingAdmin())->post(route('admin.settings.reset'));
    app()->forgetScopedInstances();

    expect(Branding::current()->name())->toBe('Federal Medical Centre');
});

it('keeps who signs results, with the signature and seal, and prints them on result slips', function () {
    expect(Branding::current()->signerTitle())->toBe('Head of examinations');

    saveBranding([
        'signer_name' => 'Dr. Amaka Obi', 'signer_title' => '',
        'signature' => UploadedFile::fake()->image('signature.png', 600, 200),
        'seal' => UploadedFile::fake()->image('seal.jpg', 300, 300),
    ])->assertRedirect(route('admin.branding.edit'))->assertSessionHas('status');

    $signing = Branding::current()->signing();
    expect($signing['name'])->toBe('Dr. Amaka Obi')
        ->and($signing['title'])->toBe('Head of examinations')
        ->and($signing['signature'])->toStartWith('data:image/png;base64,')
        ->and($signing['seal'])->toStartWith('data:image/jpeg;base64,')
        ->and(AuditLog::where('action', 'admin.signature.update')->exists())->toBeTrue();

    $html = view('partials.pdf-signature', ['signing' => $signing])->render();
    expect($html)->toContain('Dr. Amaka Obi')->toContain($signing['signature'])->toContain($signing['seal']);
});

it('removes the signature and seal, and lets the title be the organisation\'s own', function () {
    $admin = brandingAdmin();
    saveBranding(['signature' => UploadedFile::fake()->image('signature.png', 600, 200), 'seal' => UploadedFile::fake()->image('seal.png', 300, 300)], $admin);
    $files = [Setting::where('key', Branding::SIGNATURE)->value('value'), Setting::where('key', Branding::SEAL)->value('value')];

    saveBranding(['signer_title' => 'Director of Training', 'remove_signature' => 1, 'remove_seal' => 1], $admin)->assertSessionHas('status');

    $signing = Branding::current()->signing();
    expect($signing['title'])->toBe('Director of Training')
        ->and($signing['signature'])->toBeNull()
        ->and($signing['seal'])->toBeNull();
    foreach ($files as $file) {
        Storage::disk('local')->assertMissing($file);
    }
});

it('takes only PNG or JPG for the signature, as PDFs cannot draw other kinds', function () {
    saveBranding(['signature' => UploadedFile::fake()->image('signature.webp', 600, 200)])
        ->assertSessionHasErrors(['signature' => 'The signature must be a PNG or JPG picture.']);
});

it('lets only a super admin change the signature', function () {
    saveBranding(['signer_name' => 'Someone Else'], brandingAdmin('exam_officer'))->assertForbidden();

    expect(Branding::current()->signerName())->toBeNull();
});
