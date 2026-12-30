<?php

use App\Models\PrepCodeBatch;
use App\Models\PrepPackage;
use App\Models\PrepPurchase;
use App\Models\PrepStudent;
use App\Models\PrepTest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/* Students buying practice test access online. They pay on the organisation's own Paystack key. */

beforeEach(function () {
    config(['services.paystack.secret_key' => 'sk_test_sales', 'services.paystack.url' => 'https://api.paystack.co']);
});

/** Paystack, faked: its payment page, and a verify answer for whatever purchase is asked about. */
function fakePaystackForPractice(string $status = 'success', ?int $amount = null): void
{
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/prep123']]),
        'api.paystack.co/transaction/verify/*' => function (HttpRequest $request) use ($status, $amount) {
            $reference = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH)));

            return Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $amount ?? PrepPurchase::where('reference', $reference)->value('amount_kobo'), 'currency' => 'NGN', 'reference' => $reference, 'id' => 55501, 'channel' => 'card']]);
        },
    ]);
}

function salesOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('lets staff put access on sale, and starts a new batch when what it gives changes', function () {
    $officer = salesOfficer();
    $mock = PrepTest::factory()->create(['title' => 'English mock']);

    $this->actingAs($officer)->get(route('officer.prep.packages.create'))->assertOk()->assertSee('English mock');
    $this->actingAs($officer)->post(route('officer.prep.packages.store'), ['name' => 'English month', 'price_naira' => 2500, 'days' => 30, 'all_tests' => 0])->assertSessionHasErrors('tests');
    $this->actingAs($officer)->post(route('officer.prep.packages.store'), ['name' => 'English month', 'price_naira' => 2500, 'days' => 30, 'all_tests' => 0, 'tests' => [$mock->id], 'is_on_sale' => 1])
        ->assertRedirect(route('officer.prep.packages.index'));

    $package = PrepPackage::sole();
    expect($package->tests->pluck('id')->all())->toBe([$mock->id]);
    $first = $package->currentBatch();
    expect($first->name)->toBe('Sold online: English month')->and($first->tests->pluck('id')->all())->toBe([$mock->id]);

    $this->actingAs($officer)->get(route('officer.prep.packages.index'))->assertOk()->assertSee('English month')->assertSee('₦2,500')->assertDontSee('data-sales-closed', false);

    // A new price keeps the batch; new days start another
    $form = ['name' => 'English month', 'price_naira' => 3000, 'days' => 30, 'all_tests' => 0, 'tests' => [$mock->id], 'is_on_sale' => 1];
    $this->actingAs($officer)->put(route('officer.prep.packages.update', $package), $form);
    expect($package->fresh()->prep_code_batch_id)->toBe($first->id);
    $this->actingAs($officer)->put(route('officer.prep.packages.update', $package), [...$form, 'days' => 60]);
    expect($package->fresh()->prep_code_batch_id)->toBeNull();
});

it('gives a student access as soon as Paystack says they paid, once', function () {
    fakePaystackForPractice();
    $test = PrepTest::factory()->create(['title' => 'Maths mock']);
    $package = PrepPackage::factory()->create(['name' => 'Two weeks', 'price_naira' => 1500, 'days' => 14]);
    $student = PrepStudent::factory()->create(['email' => 'ayo@example.test']);

    $this->actingAs($student, 'prep')->get(route('prep.home'))->assertOk()->assertSee('Buy access')->assertSee('Pay ₦1,500')->assertDontSee('Maths mock');

    $this->actingAs($student, 'prep')->post(route('prep.buy', $package))->assertRedirect('https://checkout.paystack.com/prep123');
    $purchase = PrepPurchase::sole();
    expect($purchase->amount_kobo)->toBe(150000)->and($purchase->status)->toBe('pending');
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), 'transaction/initialize')
        && $request['email'] === 'ayo@example.test' && $request['amount'] === 150000 && ! isset($request['subaccount']));

    $this->actingAs($student, 'prep')->get(route('prep.buy.return', ['reference' => $purchase->reference]))
        ->assertRedirect(route('prep.home'))->assertSessionHas('status', fn ($message) => str_contains($message, 'Payment received'));

    $purchase->refresh();
    expect($purchase->status)->toBe('paid')
        ->and($purchase->code->prep_student_id)->toBe($student->id)
        ->and($purchase->code->access_ends_at->isSameDay(now()->addDays(14)))->toBeTrue()
        ->and($purchase->code->batch->name)->toBe('Sold online: Two weeks');
    $this->actingAs($student, 'prep')->get(route('prep.home'))->assertOk()->assertSee('Maths mock');

    // Coming back again gives nothing more
    $this->actingAs($student, 'prep')->get(route('prep.buy.return', ['reference' => $purchase->reference]));
    expect(PrepCodeBatch::sole()->codes()->count())->toBe(1);

    // Staff see the sale, and on the student's page
    $this->actingAs(salesOfficer())->get(route('officer.prep.packages.index'))->assertOk()->assertSee($purchase->reference);
    $this->actingAs(salesOfficer())->get(route('officer.prep.students.show', $student))->assertOk()->assertSee('Paid online');
});

it('gives nothing for a payment short of the price, or for access no longer on sale', function () {
    fakePaystackForPractice(amount: 1000);
    $package = PrepPackage::factory()->create(['price_naira' => 1500]);
    $student = PrepStudent::factory()->create();

    $this->actingAs($student, 'prep')->post(route('prep.buy', $package));
    $this->actingAs($student, 'prep')->get(route('prep.buy.return', ['reference' => PrepPurchase::sole()->reference]))->assertSessionHas('error');
    expect(PrepPurchase::sole()->status)->toBe('failed')->and($student->codes()->count())->toBe(0);

    $package->update(['is_on_sale' => false]);
    $this->actingAs($student, 'prep')->post(route('prep.buy', $package))->assertRedirect(route('prep.home'))->assertSessionHas('error');
    expect(PrepPurchase::count())->toBe(1);
});

it('lets a new student join without a code only while they can pay online', function () {
    $form = ['code' => '', 'name' => 'Ngozi Eze', 'email' => 'ngozi@example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123'];

    $this->get(route('prep.join'))->assertOk()->assertSee('(if you have one)');
    $this->post(route('prep.join.store'), $form)->assertRedirect(route('prep.home'))->assertSessionHas('status', 'Welcome. Choose the access to buy below.');
    expect(PrepStudent::where('email', 'ngozi@example.test')->exists())->toBeTrue();

    $this->post(route('prep.logout'));
    config(['services.paystack.secret_key' => '']);
    $this->get(route('prep.join'))->assertOk()->assertDontSee('(if you have one)');
    $this->post(route('prep.join.store'), [...$form, 'email' => 'other@example.test'])->assertSessionHasErrors('code');
});
