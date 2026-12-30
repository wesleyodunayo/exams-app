<?php

use App\Models\User;

it('shows what the chosen roles bring beside each right, and hides the rights of a super admin', function () {
    $make = function (string $name, string $role, array $access = []): User {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false] + $access)->save();

        return $user;
    };
    $this->actingAs($make('Ada Okoro', 'super_admin'));
    $user = $make('Tunde Bello', 'invigilator', ['extra_roles' => ['reviewer']]);
    $says = fn (string $right) => "document.querySelector('[data-right=\"{$right}\"]').options[0].textContent";

    visit(route('admin.staff.edit', $user))
        ->assertScript($says('questions.review'), 'As their roles say: yes')
        ->assertScript($says('results.view'), 'As their roles say: no')
        ->select('role', 'exam_officer')
        ->assertScript($says('results.view'), 'As their roles say: yes')
        ->select('role', 'super_admin')
        ->assertSee('A super admin has every right')
        ->assertDontSee('Decide remarks')
        ->assertNoJavaScriptErrors();
});
