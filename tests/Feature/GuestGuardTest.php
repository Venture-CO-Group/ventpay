<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Auth\GuestGuard;
use Illuminate\Contracts\Auth\Authenticatable;

it('a vendég guard minden kérdésre nemet mond', function () {
    $guard = new GuestGuard;

    expect($guard->check())->toBeFalse()
        ->and($guard->guest())->toBeTrue()
        ->and($guard->user())->toBeNull()
        ->and($guard->id())->toBeNull()
        ->and($guard->hasUser())->toBeFalse()
        ->and($guard->validate(['email' => 'a@b.c', 'password' => 'x']))->toBeFalse();
});

it('a kezdőlap kiszolgálható hitelesítés nélkül', function () {
    // The web middleware group starts a session, which resolves the default
    // guard. A missing guard turned this into a 500 once already.
    $this->get('/')->assertRedirect('/admin');
});

it('a vendég guard nem fogad el felhasználót', function () {
    $user = new class implements Authenticatable
    {
        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): int
        {
            return 1;
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): string
        {
            return '';
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return '';
        }
    };

    expect(fn () => (new GuestGuard)->setUser($user))->toThrow(LogicException::class);
});
