<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\DunningSchedule;

/**
 * A SZÁLLÍTOTT ütemterv érvényes. A `DunningSchedule` futásidőben dob egy
 * rossz ütemtervre — a `payment.failed` feldolgozásában és a dunning-futásban
 * —, tehát a hibának itt, a CI-ban kell kiderülnie, nem élesben.
 */
it('a config/ventpay.php ütemterve nemnegatív és szigorúan növekvő', function () {
    $shipped = (require base_path('config/ventpay.php'))['dunning']['schedule_days'];
    config()->set('ventpay.dunning.schedule_days', $shipped);

    expect((new DunningSchedule)->length())->toBe(count($shipped))->toBeGreaterThan(0);
});
