<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\SearchAggregator;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The command palette's search (ADR 0010).
 *
 * A POST so an e-mail address or a name never reaches a URL, an access log or
 * the browser history — and a read, so no Idempotency-Key. The query text is
 * not logged and not audited: the audit says who CHANGED things, and a search
 * is a list screen's read in another shape.
 *
 * A term that is too short, no tenant in the session and a role that sees
 * nothing all answer the same empty list: the palette has nothing to say, and
 * it is not an error.
 */
final class SearchController
{
    public function __invoke(Request $request, AdminScope $scope, SearchAggregator $search): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);
        $tenantId = $scope->sessionTenant();
        $term = SearchTerm::parse($request->input('q'));

        abort_unless($identity instanceof SsoIdentity, 403);

        if ($tenantId === null || $term === null) {
            return response()->json(['results' => []]);
        }

        $found = $scope->forTenant($tenantId, fn (): array => $search->search($term, $identity));

        $body = [
            'results' => array_map(fn (SearchHit $hit): array => [
                'type' => $hit->type,
                'id' => $hit->id,
                'label' => $hit->label,
                'sublabel' => $hit->sublabel,
                'href' => self::href($hit),
            ], $found['hits']),
        ];

        if ($found['timedOut']) {
            $body['timedOut'] = true;
        }

        return response()->json($body);
    }

    private static function href(SearchHit $hit): string
    {
        return match ($hit->type) {
            'customer' => "/admin/customers/{$hit->id}",
            'payment' => "/admin/payments/{$hit->id}",
            default => "/admin/documents/{$hit->id}",
        };
    }
}
