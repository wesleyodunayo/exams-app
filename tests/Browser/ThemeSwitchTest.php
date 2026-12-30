<?php

it('switches between light and dark, remembers the choice, and can follow the device again', function () {
    $page = visit(route('login'))->inDarkMode();

    // No choice yet: the device's dark setting is followed
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeTrue();

    $page->click('[data-theme-choice="light"]');
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeFalse()
        ->and($page->script('document.querySelector("[data-theme-choice=light]").getAttribute("aria-pressed")'))->toBe('true');

    // Kept after a reload, before any script but the head's has run
    $page->navigate(route('login'));
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeFalse();

    $page->click('[data-theme-choice="system"]');
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeTrue()
        ->and($page->script('localStorage.getItem("ems-theme")'))->toBeNull();
});
