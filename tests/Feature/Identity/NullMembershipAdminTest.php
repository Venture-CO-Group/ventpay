<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberReason;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Infrastructure\Sso\NullMembershipAdmin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Nulla hitelesítő adattal a rendszer feláll: a tagkezelés null drivere
 * naplózza a szándékot (e-mail nélkül), és minden írást megtagad — de a
 * hívás nem hal el, a képernyő „nincs bekötve"-t mond.
 */
beforeEach(function () {
    foreach (['organization_id', 'client_id', 'client_secret'] as $key) {
        config()->set("ventpay.identity.membership.{$key}", null);
    }
    app()->forgetInstance(MembershipAdmin::class);
    $this->change = new MemberChange('42', MemberReason::NewColleague, 'k');
});

it('hitelesítő adat nélkül a null drivert kapjuk, és az nincs konfigurálva', function () {
    $admin = app(MembershipAdmin::class);

    expect($admin->isConfigured())->toBeFalse()
        ->and($admin->members())->toBe([]);
});

it('minden írás MembershipAdminUnavailable, hálózati hívás nélkül', function () {
    $admin = app(MembershipAdmin::class);

    expect(fn () => $admin->invite('x@example.test', MemberRole::Admin, $this->change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->changeRole('11', MemberRole::Member, $this->change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->deactivate('11', $this->change))->toThrow(MembershipAdminUnavailable::class)
        ->and(fn () => $admin->reactivate('11', $this->change))->toThrow(MembershipAdminUnavailable::class);

    Http::assertNothingSent();
});

it('a szándékot naplózza — az e-mail-cím nélkül', function () {
    Log::spy();

    try {
        app(MembershipAdmin::class)->invite('secret.person@example.test', MemberRole::Admin, $this->change);
    } catch (MembershipAdminUnavailable) {
    }

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []): bool {
        $flat = $message.json_encode($context);

        return str_contains($message, 'ventSSO') && ($context['action'] ?? null) === 'invite'
            && ! str_contains($flat, 'secret.person') && ! str_contains($flat, 'example.test');
    })->once();
});

it('a null driver osztály maga is konstruálható paraméter nélkül', function () {
    expect(app()->make(NullMembershipAdmin::class)->isConfigured())->toBeFalse();
});
