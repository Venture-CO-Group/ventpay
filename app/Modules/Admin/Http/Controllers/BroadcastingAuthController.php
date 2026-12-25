<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\Realtime\RealtimeSettings;
use App\Modules\Admin\Domain\Realtime\AdminChannel;
use App\Modules\Admin\Http\Requests\BroadcastAuthRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs the subscription of the shell's socket to ITS channel (M7.2).
 *
 * THERE IS NO SESSION OR TOKEN HANDLING HERE. The route sits behind
 * `admin.session:readonly`, which reads what the ventSSO callback put in the
 * session — signed out is that middleware's refusal, a person without an
 * admin role its 403. What this adds is one question: is the channel asked
 * for the channel of THIS session's tenant in THIS session's world? Only
 * then is the Pusher signature produced; the secret stays in the broadcaster.
 *
 * Another tenant's channel, the other world of the same tenant, a public or
 * presence channel, a wildcard, a malformed name: 403, all the same. A
 * signed-in person may SELECT any tenant (owner decision 2026-09-22), but
 * a socket listens to the one the session is looking at; switching tenant or
 * world reloads the shell, which reconnects to the new channel.
 */
final class BroadcastingAuthController
{
    public function __construct(private readonly RealtimeSettings $realtime) {}

    public function __invoke(BroadcastAuthRequest $request): JsonResponse
    {
        // Realtime is optional: with the null driver there is nothing to sign.
        abort_unless($this->realtime->enabled(), Response::HTTP_NOT_FOUND);

        $asked = AdminChannel::parse($request->channelName());
        $own = $this->realtime->channelOfSession();

        // `private-` is mandatory on the wire: an unprefixed name would be a
        // PUBLIC channel to the broadcaster, which signs nothing for it.
        abort_unless(
            $asked !== null
                && $own !== null
                && str_starts_with($request->channelName(), 'private-')
                && $asked->name() === $own->name(),
            Response::HTTP_FORBIDDEN,
        );

        // `{"auth": "<key>:<signature>"}` — the Pusher protocol's answer.
        return response()->json(Broadcast::driver()->validAuthenticationResponse($request, true));
    }
}
