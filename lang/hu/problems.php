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

    // The operator team's refusals (ventSSO service member API, HUMAN-QUEUE #126): one title and
    // one sentence per code, in `MembershipRefusal` — plus `unavailable`.
    'membership' => [
        'not_found' => [
            'title' => 'A tag nem található',
            'detail' => 'Nincs ilyen tag az üzemeltetői csapatban, vagy a csapat nem érhető el ezzel a kulccsal.',
        ],
        'owner_protected' => [
            'title' => 'Az owner védett',
            'detail' => 'Az ownereket emberek kezelik a ventSSO-ban; ez a kulcs nem módosíthat, deaktiválhat vagy aktiválhat újra egyet.',
        ],
        'member_suspended' => [
            'title' => 'A tag fel van függesztve',
            'detail' => 'Ez a személy fel van függesztve; újra meghívás helyett aktiváld újra.',
        ],
        'already_member' => [
            'title' => 'Már tag',
            'detail' => 'Ennek a címnek már van tagsága (aktív, meghívott vagy kért).',
        ],
        'invitation_pending' => [
            'title' => 'Függő meghívó',
            'detail' => 'Erre a címre már van függő meghívó, másik szerepkörrel.',
        ],
        'organization_suspended' => [
            'title' => 'A szervezet fel van függesztve',
            'detail' => 'A szervezet fel van függesztve a ventSSO-ban; a csapatát ott csak emberek módosíthatják.',
        ],
        'not_active' => [
            'title' => 'A tag nem aktív',
            'detail' => 'Csak aktív tag szerepköre módosítható.',
        ],
        'not_suspended' => [
            'title' => 'A tag nincs felfüggesztve',
            'detail' => 'Csak felfüggesztett tag aktiválható újra.',
        ],
        'busy' => [
            'title' => 'Próbáld újra',
            'detail' => 'A ventSSO épp foglalt volt ezzel a taggal. Semmi nem változott; próbáld újra.',
        ],
        'conflict' => [
            'title' => 'A módosítás elutasítva',
            'detail' => 'A ventSSO a tag jelenlegi állapota miatt elutasította a módosítást.',
        ],
        'actor_not_authorised' => [
            'title' => 'Nem vagy ott adminisztrátor',
            'detail' => 'A ventSSO-fiókod nem aktív admin vagy owner az üzemeltetői szervezetben, ezért a ventSSO nem fogad el módosítást a nevedben.',
        ],
        'actor_unknown' => [
            'title' => 'A ventSSO-azonosítód nem nevezhető meg',
            'detail' => 'A módosításhoz a ventSSO felhasználói azonosítód kell, és ennek a munkamenetnek nincs. Semmi nem ment el.',
        ],
        'idempotency_key_reused' => [
            'title' => 'Újrajátszott kérés',
            'detail' => 'A ventSSO ezt a kérést korábban más adatokkal már látta. Töltsd újra, és próbáld újra.',
        ],
        'last_owner' => [
            'title' => 'Utolsó owner',
            'detail' => 'Egy szervezet utolsó ownere nem távolítható el.',
        ],
        'invalid' => [
            'title' => 'A módosítás érvénytelen',
            'detail' => 'A ventSSO a módosítást úgy, ahogy elment, nem fogadta el.',
        ],
        'rate_limited' => [
            'title' => 'Túl sok módosítás',
            'detail' => 'A ventSSO most korlátozza a ventPay módosításait. Próbáld később.',
        ],
        'unavailable' => [
            'title' => 'A csapatkezelés nem érhető el',
            'detail' => 'A ventPay nincs bekötve a ventSSO tagkezelő API-jához, vagy a ventSSO most nem érhető el.',
        ],
    ],
];
