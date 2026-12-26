<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Mail\SendVentMailMessage;

/**
 * ventMail's intake reads exactly ONE render-variable field for secrets:
 * `t:variables`, a JSON object with scalar values (Mailgun's convention) —
 * ventmail `app/Modules/Messages/Data/MailgunPayload.php::parseRenderVariables`.
 * Any other `t:` field (`t:card_update_url`) is silently dropped, so the link
 * never reaches the rendered mail. This pins the field name on our side.
 */
it('sends link variables in the one field ventMail reads: t:variables', function () {
    $source = (string) file_get_contents((new ReflectionClass(SendVentMailMessage::class))->getFileName());

    expect($source)->toContain("'t:variables'")
        ->and($source)->not->toMatch('/[\'"]t:[\'"]\s*\./')
        ->and($source)->not->toContain("'t:'");
});
