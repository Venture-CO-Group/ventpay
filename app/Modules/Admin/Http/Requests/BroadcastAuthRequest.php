<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What a Pusher-protocol client posts to get a private channel signed: the
 * socket the server assigned it and the channel it wants. The role and the
 * channel's owner are decided by the controller, from the session.
 */
final class BroadcastAuthRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'socket_id' => ['required', 'string', 'regex:/\A\d{1,20}\.\d{1,20}\z/D'],
            'channel_name' => ['required', 'string', 'max:200'],
        ];
    }

    public function channelName(): string
    {
        return (string) $this->validated('channel_name');
    }
}
