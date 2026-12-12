<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What a provider's embedded merchant components need from the page that
 * hosts them (Connect V5a; ADR 0012 7.: the one CSP exception, on
 * `/m/onboarding` only): the loader script, and the origins its script,
 * frames and images come from, plus any inline-style hash it requires. The
 * adapter says; the page lists exactly these and nothing else.
 *
 * Also what the consuming app's CSP must allow when it embeds the component
 * itself (`@venture-co-group/sdk`, V5b) — `docs/connect-embedded-csp.md`.
 */
final readonly class EmbeddedComponentSources
{
    /**
     * @param  list<string>  $scripts
     * @param  list<string>  $frames
     * @param  list<string>  $images
     * @param  list<string>  $styleHashes  `sha256-…` values
     */
    public function __construct(
        public ?string $loaderUrl,
        public array $scripts = [],
        public array $frames = [],
        public array $images = [],
        public array $styleHashes = [],
    ) {}

    /** A driver with no browser-side component (the Null driver). */
    public static function none(): self
    {
        return new self(null);
    }
}
