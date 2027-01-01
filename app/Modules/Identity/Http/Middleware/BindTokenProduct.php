<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Http\Problem\Problem;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A client bound to one product's tokens (`PrefixRole::Consumer`, M6.15)
 * reaches that product's wallets only. Another product gets the answer of a
 * wallet that does not exist: which other apps a customer has tokens for is
 * not this client's to learn.
 *
 * AHEAD of the idempotency middleware, which would otherwise hand out the
 * response stored for another client of the tenant. A missing or malformed
 * `product` is left to the controller's own validation.
 */
final class BindTokenProduct
{
    public function handle(Request $request, Closure $next): Response
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);
        $product = $request->input('product');

        if ($identity instanceof ServiceIdentity
            && $identity->tokenProduct !== null
            && is_string($product)
            && $product !== $identity->tokenProduct) {
            return Problem::response(
                status: 404,
                type: 'token-wallet-not-found',
                title: 'No token wallet for that customer and product.',
                detail: 'Nothing has been purchased for this product yet.',
            );
        }

        // A consumption key names one event in the WHOLE tenant. Its own product
        // in front keeps this client from using up — or, by the 409, finding
        // out — a key another app's tokens are counted under.
        $key = $request->input('consumption_key');

        if ($identity instanceof ServiceIdentity
            && $identity->tokenProduct !== null
            && is_string($key)
            && ! str_starts_with(trim($key), $identity->tokenProduct.':')) {
            throw ValidationException::withMessages([
                'consumption_key' => "This client's consumption keys start with \"{$identity->tokenProduct}:\".",
            ]);
        }

        return $next($request);
    }
}
