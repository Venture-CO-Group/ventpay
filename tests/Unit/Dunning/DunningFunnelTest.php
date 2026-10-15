<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\DunningFunnel;

it('a helyreállási arány egész százalék, félre felfelé, üres csoportra null', function () {
    expect((new DunningFunnel(38, 36, 24, 8, 6, 0))->recoveryPercent())->toBe(63)
        ->and((new DunningFunnel(3, 3, 1, 2, 0, 0))->recoveryPercent())->toBe(33)
        ->and((new DunningFunnel(8, 8, 1, 7, 0, 0))->recoveryPercent())->toBe(13)
        ->and((new DunningFunnel(0, 0, 0, 0, 0, 0))->recoveryPercent())->toBeNull();
});
