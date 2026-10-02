<?php

declare(strict_types=1);

/*
 * Magyar fordítás az angol alap mellett (HUMAN-QUEUE #80 a). Ugyanazok a
 * kulcsok, mint `lang/en/problems.php`-ban — egy hiányzó kulcs itt csendben
 * angolra esne vissza.
 */
return [
    // SEMLEGES, szándékosan (HUMAN-QUEUE #80 review, PR #100): ez a
    // visszautasítás több úton is megszólal — minden pénzmozgató admin-írás
    // (`RequireActiveTenant`), de egy bejelentkezés is, amit a bérlő saját
    // emberei többé nem fejezhetnek be (`ProvisionWorkspaceMember`). A
    // „pénzmozgató írás" mondat téves magyarázat volna a második úton — egy
    // bejelentkezés sosem mozgat pénzt.
    'tenant_offboarded' => [
        'title' => 'Kivezetett bérlő',
        'detail' => 'Ez a bérlő ki van vezetve. Semmi, ami a bérlő aktív állapotától függ, nem folytatható.',
    ],
];
