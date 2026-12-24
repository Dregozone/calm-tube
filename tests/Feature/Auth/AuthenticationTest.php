<?php

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Features;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('feed', absolute: false));

    $this->assertAuthenticated();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertSessionHasErrorsIn('email');

    $this->assertGuest();
});

test('login attempts are throttled per account, not per spelling of its email', function () {
    $user = User::factory()->create(['email' => 'calm@example.com']);

    // SQLite tells these spellings apart and MySQL does not, so resolve them all to the one
    // account, as production's collation would.
    Auth::provider('collation', fn () => new class($user) extends EloquentUserProvider
    {
        public function __construct(private readonly User $user)
        {
            parent::__construct(app('hash'), User::class);
        }

        public function retrieveByCredentials(array $credentials): User
        {
            return $this->user;
        }
    });

    config()->set('auth.providers.users.driver', 'collation');

    foreach (range(1, 5) as $attempt) {
        $this->post(route('login.store'), [
            'email' => 'calm'.str_repeat("\u{200B}", $attempt).'@example.com',
            'password' => 'wrong-password',
        ])->assertRedirect();
    }

    $this->post(route('login.store'), [
        'email' => 'calm@example.com',
        'password' => 'wrong-password',
    ])->assertTooManyRequests();
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});
