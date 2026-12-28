<?php

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Philsquare\DevLogin\DevLoginServiceProvider;

/**
 * Dev login decides whether it is on when the app boots, and tests boot as
 * "testing", where it is off. This turns it on and boots it again.
 */
function turnDevLoginOn(string $emails = 'test@example.com'): void
{
    config()->set('dev-login.emails', $emails);
    config()->set('dev-login.environments', ['testing']);

    app()->register(DevLoginServiceProvider::class, force: true);

    Route::getRoutes()->refreshNameLookups();
}

it('has no button and no route outside local development', function () {
    config()->set('dev-login.emails', 'test@example.com');

    $this->get(Filament::getPanel('app')->getLoginUrl())->assertOk()->assertDontSee('Log in as test@example.com');
    $this->post('/dev-login', ['email' => 'test@example.com'])->assertNotFound();

    $this->assertGuest();
});

it('shows the login button on the login page', function () {
    turnDevLoginOn();

    $this->get(Filament::getPanel('app')->getLoginUrl())->assertOk()->assertSee('Log in as test@example.com');
});

it('logs in the test user and sends them to the panel', function () {
    turnDevLoginOn();

    $user = User::factory()->create(['email' => 'test@example.com']);

    $response = $this->post(route('dev-login'), [
        'email' => 'test@example.com',
        'panel' => 'app',
        'redirect' => url(Filament::getPanel('app')->getPath()),
    ]);

    $response->assertRedirect(url(Filament::getPanel('app')->getPath()));

    $this->assertAuthenticatedAs($user);
    $this->followRedirects($response)->assertOk();
});

it('does not make up a user nobody has seeded', function () {
    turnDevLoginOn();

    try {
        $this->withoutExceptionHandling()->post(route('dev-login'), ['email' => 'test@example.com']);
    } finally {
        expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse();
        $this->assertGuest();
    }
})->throws(RuntimeException::class, 'has the email [test@example.com]');

it('logs in from a host nobody listed', function () {
    turnDevLoginOn();

    $user = User::factory()->create(['email' => 'test@example.com']);

    $this->post('http://laptop.tail1234.ts.net/dev-login', ['email' => $user->email])
        ->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('refuses an email that is not in DEV_LOGIN_EMAIL', function () {
    turnDevLoginOn();

    $user = User::factory()->create();

    $this->post(route('dev-login'), ['email' => $user->email])->assertForbidden();

    $this->assertGuest();
});
