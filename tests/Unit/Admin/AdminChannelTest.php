<?php

declare(strict_types=1);

use App\Modules\Admin\Domain\Realtime\AdminChannel;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Str;

/**
 * M7.2: the realtime channel is one tenant in ONE world. Its name is the
 * whole isolation boundary, so the parser is strict: it accepts exactly the
 * shape it writes and nothing else.
 */
it('names one channel per tenant and per mode', function () {
    $tenant = (string) Str::uuid();

    expect((new AdminChannel($tenant, Mode::Test))->name())->toBe("ventpay.admin.{$tenant}.test")
        ->and((new AdminChannel($tenant, Mode::Live))->name())->toBe("ventpay.admin.{$tenant}.live")
        ->and((new AdminChannel($tenant, Mode::Test))->privateName())->toBe("private-ventpay.admin.{$tenant}.test");
});

it('parses what it writes, with or without the private prefix', function () {
    $tenant = (string) Str::uuid();

    foreach ([Mode::Test, Mode::Live] as $mode) {
        $channel = new AdminChannel($tenant, $mode);

        expect(AdminChannel::parse($channel->privateName()))->toEqual($channel)
            ->and(AdminChannel::parse($channel->name()))->toEqual($channel);
    }
});

it('refuses every other shape', function (string $name) {
    expect(AdminChannel::parse($name))->toBeNull();
})->with(function () {
    $tenant = (string) Str::uuid();

    return [
        'empty' => [''],
        'public prefix' => ["public-ventpay.admin.{$tenant}.test"],
        'presence' => ["presence-ventpay.admin.{$tenant}.test"],
        'another family' => ["private-ventpay.customer.{$tenant}.test"],
        'not a uuid' => ['private-ventpay.admin.alpha.test'],
        'unknown mode' => ["private-ventpay.admin.{$tenant}.staging"],
        'no mode' => ["private-ventpay.admin.{$tenant}"],
        'extra segment' => ["private-ventpay.admin.{$tenant}.test.extra"],
        'trailing newline' => ["private-ventpay.admin.{$tenant}.test\n"],
        'upper case mode' => ["private-ventpay.admin.{$tenant}.TEST"],
        'wildcard' => ['private-ventpay.admin.*.test'],
        'double prefix' => ["private-private-ventpay.admin.{$tenant}.test"],
    ];
});
