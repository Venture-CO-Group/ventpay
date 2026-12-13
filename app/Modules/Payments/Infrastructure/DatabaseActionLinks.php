<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * HUMAN-QUEUE #25/#90 (a) — see the contract and the table's migration.
 */
final readonly class DatabaseActionLinks implements ActionLinks
{
    public function __construct(
        private DatabaseManager $database,
        private StringEncrypter $encrypter,
    ) {}

    public function issue(string $paymentId, string $providerUrl, bool $singleUse = false, ?int $lifetimeMinutes = null): string
    {
        $now = Date::now();
        // 32 random bytes, URL-safe base64 without padding: 43 characters.
        $token = OpaqueToken::generate();

        // The expired ones go as new ones arrive; a day's grace so a link that
        // just expired still answers 410, not 404.
        $this->table()->where('expires_at', '<', $now->copy()->subDay())->delete();

        $this->table()->insert([
            'id' => (string) Str::uuid(),
            'token_hash' => $token->hash(),
            'payment_id' => $paymentId,
            'url_encrypted' => $this->encrypter->encryptString($providerUrl),
            'single_use' => $singleUse,
            'expires_at' => $lifetimeMinutes !== null
                ? $now->copy()->addMinutes(max(1, $lifetimeMinutes))
                : $now->copy()->addHours(max(1, (int) Config::get('ventpay.payments.action_link_hours', 24))),
            'created_at' => $now,
        ]);

        return rtrim((string) Config::get('app.url'), '/').'/r/'.$token->value;
    }

    public function resolve(string $token): string|false|null
    {
        $parsed = OpaqueToken::parse($token);

        if ($parsed === null) {
            return null;
        }

        $hash = $parsed->hash();
        $row = $this->table()->where('token_hash', $hash)->first(['url_encrypted', 'expires_at', 'single_use']);

        if ($row === null) {
            return null;
        }

        // A single-use link is consumed by its first visit: whoever deletes
        // the row is the one visit, a concurrent second one finds nothing.
        if ((bool) $row->single_use && $this->table()->where('token_hash', $hash)->delete() === 0) {
            return null;
        }

        if (Date::parse((string) $row->expires_at)->isPast()) {
            return false;
        }

        return $this->encrypter->decryptString((string) $row->url_encrypted);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('payment_action_links');
    }
}
