<?php

use App\Models\Attempt;

it('runs the practice exam on the real exam page, from start to the summary', function () {
    $page = visit('/practice');

    $page->press('Start the practice exam')
        ->assertSee('Practice exam. Nothing here is marked or saved')
        ->press('Begin section')
        ->assertSee('What is 7 + 5?');

    $page->script('window.__examPage = "same page"');

    $page->click('12')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('Lagos is a city in Nigeria.')
        ->click('True')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('Which of these are colours?')
        ->click('Red')->click('Blue')->click('Green')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('Which month comes after March?')
        ->click('April')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('How many minutes are in one hour?');

    expect($page->script('window.__examPage'))->toBe('same page');

    // "Finish and submit the exam?" asks in the app's own box: say yes
    $page->click('60')->assertSee('Saved ✓')
        ->press('Finish exam')
        ->assertSee('Finish and submit the exam?')
        ->press('Submit')
        ->assertPathIs('/practice/finished')
        ->assertSee('You got 5 of 5 right')
        ->assertNoJavaScriptErrors();

    expect(Attempt::count())->toBe(0);
});
