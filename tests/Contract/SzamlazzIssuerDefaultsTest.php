<?php

declare(strict_types=1);

/**
 * Tulajdonosi döntés D6 (2026-10-26): a Számlázz.hu-bizonylat fizetési módja
 * bankkártya, a fizetési határidő a teljesítés napja (előre számlázásnál ez a
 * kiállítás napja, `SupplyDate`), a nyelve magyar. Ezek a konfiguráció
 * alapértékei; egy környezeti változó felülírhatja, de az alapérték ne
 * mozduljon review nélkül.
 */
it('a Számlázz.hu alapértékei a D6 döntést adják', function () {
    $config = require base_path('config/ventpay.php');
    $szamlazz = $config['invoicing']['szamlazz'];

    expect($szamlazz['payment_method'])->toBe('Bankkártya')
        ->and($szamlazz['payment_terms_days'])->toBe(0)
        ->and($szamlazz['language'])->toBe('hu');
});
