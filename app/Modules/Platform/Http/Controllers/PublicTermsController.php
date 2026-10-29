<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The public ÁSZF pages (owner decision, 2026-10-28, HUMAN-QUEUE #113):
 * `/aszf`, `/aszf/{version}`, `/aszf/vemoa`, `/aszf/vemoa/{version}`.
 *
 * What a customer accepts on the hosted checkout is a VERSION
 * (`ventpay:set-tenant-terms … --terms-version=1.0`, the mandate names it),
 * so every published version has its own permanent address and its file is
 * never edited — `config('ventpay.legal')` lists them. The unversioned
 * address shows the current one and names its permalink.
 *
 * Plain server-rendered HTML in Hungarian: no script, no cookie, no session,
 * nothing from a third party (the routes run without the `web` group), and a
 * CSP that allows nothing but the page's own inline style.
 */
final class PublicTermsController
{
    private const CSP = "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __invoke(Request $request): Response
    {
        // Read by name: the route's `document` default and its `version`
        // segment would otherwise reach a positional signature in URL order.
        $document = (string) $request->route('document');
        $version = $request->route('version');
        $version = is_string($version) ? $version : null;

        /** @var array{path: string, title: string, current: string, versions: array<string, array{file: string, effective: string, includes?: array<string, string>}>}|null $config */
        $config = Config::get("ventpay.legal.documents.{$document}");

        if (! is_array($config)) {
            throw new NotFoundHttpException;
        }

        $version ??= $config['current'];

        if (! isset($config['versions'][$version])) {
            throw new NotFoundHttpException;
        }

        $base = rtrim((string) Config::get('ventpay.legal.base_url'), '/');
        $sections = [$this->render($config['versions'][$version]['file'])];

        // What a published version includes is fixed on that version.
        foreach ($config['versions'][$version]['includes'] ?? [] as $included => $includedVersion) {
            $other = Config::get("ventpay.legal.documents.{$included}");

            // A misconfiguration, not a missing page: the address a mandate
            // names must fail loudly, never quietly answer 404.
            if (! is_array($other) || ! isset($other['versions'][$includedVersion]['file'])) {
                throw new LogicException("ventpay.legal: {$document} {$version} includes {$included} {$includedVersion}, which is not published.");
            }

            $sections[] = '<h1 class="included">'.e($other['title']).' ('.e($includedVersion).' verzió)</h1>'
                .'<p class="meta">Állandó cím: <a href="'.e("{$base}/{$other['path']}/{$includedVersion}").'">'
                .e("{$base}/{$other['path']}/{$includedVersion}").'</a></p>'
                .$this->render($other['versions'][$includedVersion]['file']);
        }

        $versions = [];
        foreach (array_keys($config['versions']) as $published) {
            $versions[] = [
                'version' => (string) $published,
                'effective' => $config['versions'][$published]['effective'],
                'url' => "{$base}/{$config['path']}/{$published}",
            ];
        }

        $html = view('legal.terms', [
            'title' => $config['title'],
            'version' => $version,
            'isCurrent' => $version === $config['current'],
            'effective' => $config['versions'][$version]['effective'],
            'permalink' => "{$base}/{$config['path']}/{$version}",
            'currentUrl' => "{$base}/{$config['path']}",
            'versions' => $versions,
            'body' => implode("\n", $sections),
        ])->render();

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::CSP,
            'Cache-Control' => 'public, max-age=300',
            // The text is Hungarian whatever the browser asked for.
            'Content-Language' => 'hu',
        ]);
    }

    private function render(string $file): string
    {
        // The source is the repository's own file, but nothing in it is
        // trusted as HTML: raw HTML is escaped, unsafe links are dropped.
        return Str::markdown((string) file_get_contents(base_path($file)), [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }
}
