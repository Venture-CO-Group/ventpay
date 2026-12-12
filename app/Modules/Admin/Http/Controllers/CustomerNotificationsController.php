<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Notifications\NotificationDefinition;
use App\Modules\Platform\Domain\Notifications\NotificationVariable;
use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customer notifications (UI v2, U10): which ventPay events tell a customer
 * something, through which ventMail template, with which variables, and
 * whether this tenant has each one on.
 *
 * ventPay renders nothing here and edits no template: the preview is the
 * variables ventPay WOULD send, and the template itself is ventMail's.
 */
final class CustomerNotificationsController
{
    public function __invoke(AdminScope $scope, NotificationCatalogue $catalogue, NotificationSettings $settings): Response
    {
        $tenantId = $scope->sessionTenant();

        /** @var array<string, bool> $stored */
        $stored = $tenantId === null ? [] : $scope->forTenant($tenantId, fn (): array => $settings->stored());

        return Inertia::render('CustomerNotifications', [
            'tenant' => $tenantId,
            'written' => session('notificationWritten'),
            // Display only: whether ventMail actually sends is a switch a person flips.
            'ventmailEnabled' => (bool) Config::get('ventpay.family.ventmail_enabled', false),
            'notifications' => array_map(fn (NotificationDefinition $n): array => [
                'event' => $n->event,
                'audience' => 'customer',
                'template' => $n->template,
                'subject' => $n->subject,
                'enabled' => $stored[$n->event] ?? true,
                'templateUrl' => self::templateUrl($n->template),
                'variables' => array_map(fn (NotificationVariable $v): array => [
                    'name' => $v->name,
                    'type' => $v->type,
                    'nullable' => $v->nullable,
                    'example' => $v->example,
                ], $n->variables),
                // What would be sent: the ventMail fields, as the sender builds them.
                'preview' => [
                    'template' => $n->template,
                    'subject' => $n->subject,
                    'variables' => (object) $n->sample,
                ],
            ], $catalogue->all()),
        ]);
    }

    /**
     * The template in ventMail's stored-template screen — null when no base is
     * configured, so the screen shows a disabled link rather than a guessed
     * address.
     *
     * HUMAN-QUEUE #127: ventMail's stored template is keyed by its name —
     * unique per workspace, never renamed — so the ventPay template key IS
     * that name, and the screen selects a template by it:
     * `GET /stored-templates?template=<name>[&workspace=<uuid>]`. ventMail
     * accepts `/^[a-z0-9][a-z0-9._-]*$/i`, at most 128 characters; ventPay's
     * own keys keep to the stricter lower-case subset (NotificationTemplateKeysTest).
     */
    private static function templateUrl(string $template): ?string
    {
        $base = trim((string) Config::get('ventpay.mail.ventmail.templates_url', ''));

        if ($base === '') {
            return null;
        }

        $workspace = trim((string) Config::get('ventpay.mail.ventmail.workspace', ''));
        $query = ['template' => $template] + ($workspace === '' ? [] : ['workspace' => $workspace]);

        return rtrim($base, '/').'/stored-templates?'.http_build_query($query);
    }
}
