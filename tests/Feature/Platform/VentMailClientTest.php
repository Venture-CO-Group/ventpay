<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\MailTransport;
use App\Modules\Platform\Domain\Mail\MailMisconfigured;
use App\Modules\Platform\Infrastructure\Mail\VentMailClient;
use Illuminate\Support\Facades\Http;

/**
 * S3 (second-reviewer pass, PR #93): `VentMailClient` on its own, below the
 * mailer/job round trip `VentMailMailerTest` already covers.
 */
beforeEach(function () {
    config()->set('ventpay.mail.ventmail.api_key', 'vm_test_secret_key');
    config()->set('ventpay.mail.ventmail.from', 'ventPay <noreply@ventureco.group>');
});

it('a MailTransport kontraktus mögött a VentMailClient áll', function () {
    expect(app(MailTransport::class))->toBeInstanceOf(VentMailClient::class);
});

it('nem-https base URL-t elutasít, ha VENTMAIL_ENABLED igaz — HTTP-hívás nélkül', function () {
    config()->set('ventpay.mail.ventmail.url', 'http://ventmail.test/v1');
    config()->set('ventpay.family.ventmail_enabled', true);

    Http::fake();

    expect(fn () => app(MailTransport::class)->send(['to' => 'a@example.test'], 'k'))
        ->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('nem-https base URL-t elutasít éles környezetben — a kapcsolótól függetlenül', function () {
    config()->set('ventpay.mail.ventmail.url', 'http://ventmail.test/v1');
    config()->set('ventpay.family.ventmail_enabled', false);

    app()->detectEnvironment(fn (): string => 'production');

    Http::fake();

    try {
        expect(fn () => app(MailTransport::class)->send(['to' => 'a@example.test'], 'k'))
            ->toThrow(RuntimeException::class);

        Http::assertNothingSent();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('http base URL-t enged, ha a kapcsoló KI van kapcsolva és nem éles a környezet — helyi fejlesztői ventMail', function () {
    config()->set('ventpay.mail.ventmail.url', 'http://ventmail.test/v1');
    config()->set('ventpay.family.ventmail_enabled', false);

    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(MailTransport::class)->send(['to' => 'a@example.test'], 'k');

    Http::assertSent(fn ($request): bool => $request->url() === 'http://ventmail.test/v1/messages');
});

it('https base URL-t mindig enged, a kapcsolótól és a környezettől függetlenül', function () {
    config()->set('ventpay.mail.ventmail.url', 'https://ventmail.test/v1');
    config()->set('ventpay.family.ventmail_enabled', true);

    Http::fake(['ventmail.test/*' => Http::response(['id' => 'msg-1', 'status' => 'accepted'], 202)]);

    app(MailTransport::class)->send(['to' => 'a@example.test'], 'k');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://ventmail.test/v1/messages');
});

it('NIT: az átirányítást (3xx) — a withoutRedirecting() miatt sosem követett választ — konfigurációs hibaként kezeli, nem véglegesen elutasítottként', function (int $status) {
    config()->set('ventpay.mail.ventmail.url', 'https://ventmail.test/v1');

    Http::fake(['ventmail.test/*' => Http::response(
        ['error' => ['code' => 'REDIRECT']],
        $status,
        ['Location' => 'https://elsewhere.test/messages']
    )]);

    // toThrow() az OSZTÁLYRA is illeszt — ha véglegesen elutasítottként
    // (MailRefused) osztályozná, ez az elvárás bukna.
    expect(fn () => app(MailTransport::class)->send(['to' => 'a@example.test'], 'k'))
        ->toThrow(MailMisconfigured::class);
})->with([301, 302, 307, 308]);
