<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Infrastructure\Mail\NullMailer;
use Illuminate\Support\Facades\Log;

/**
 * A mailer minden tesztben a fake-ek után épül fel: a konstruktorba injektált
 * loggert és eseménykezelőt egy korábban feloldott példány már nem cserélné le,
 * és a teszt azt hinné, hogy nem történt semmi.
 */
beforeEach(function () {
    $this->message = new MailMessage(
        to: 'anna@example.test',
        subject: 'Számlaértesítő',
        template: 'billing.invoice_ready',
        data: ['number' => 'NULL-INV-0001'],
    );
});

it('nem küld, hanem logol, TODO: ventMail előtaggal', function () {
    // Egy képesség — egy gazda: az e-mail a ventMailé. Amíg nem él, a
    // helyettesítés log, nem „ideiglenes saját SMTP".
    Log::spy();

    app(Mailer::class)->send($this->message);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message): bool => str_starts_with($message, 'TODO: ventMail'));
});

it('számon tartja, mi ment volna ki — tehát tesztelhető', function () {
    // Nem domain esemény: azok az outboxon mennek, és egy „nem történt semmi"
    // értesítésnek nincs dolga más rendszerekkel. Ez egy felvevő, mint a
    // Mail::fake(), és a scoped kötés miatt a kéréssel együtt meg is szűnik.
    $mailer = app(Mailer::class);

    expect($mailer)->toBeInstanceOf(NullMailer::class);

    $mailer->send($this->message);

    expect($mailer->suppressed())->toHaveCount(1)
        ->and($mailer->suppressed()[0]->to)->toBe('anna@example.test')
        ->and($mailer->suppressed()[0]->template)->toBe('billing.invoice_ready');
});

it('a címzettet a logba nem írja ki', function () {
    // A log nem PII-tároló. Azt naplózzuk, hogy mi történt volna, nem azt,
    // hogy kivel.
    Log::spy();

    app(Mailer::class)->send($this->message);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context = []): bool => ! str_contains(
            $message.json_encode($context, JSON_THROW_ON_ERROR),
            'anna@example.test'
        ));
});

it('a saját mailerét nem konfigurálja', function () {
    // A futásidejű `config('mail.default')` a phpunit.xml miatt mindig
    // `array`, tehát semmit nem bizonyít. Az számít, mi van a repóban: egy
    // kitöltött SMTP host és jelszó a ventMail megkerülése lenne.
    $example = (string) file_get_contents(base_path('.env.example'));

    expect($example)->toMatch('/^MAIL_MAILER=(log|array)$/m');

    foreach (['MAIL_HOST', 'MAIL_USERNAME', 'MAIL_PASSWORD'] as $key) {
        expect($example)->not->toMatch("/^{$key}=.+$/m", "A {$key} ki van töltve a példa env fájlban");
    }
});
