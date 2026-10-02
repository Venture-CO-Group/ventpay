<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\Reasons;

/**
 * `Audit.vue`'s own `REF_LABEL_KEYS` map és a `Reasons::REF_KEYS` zárt lista
 * (BLOKKOLÓ javítás, PR #105 security review) két külön helyen mondja ki
 * ugyanazt: melyik `changes` kulcs mutat a `reasons` táblába. A backend ezt
 * használja a `refs` felépítéséhez; a frontend ugyanezekre a kulcsokra ad
 * emberi címkét. A kettő szétcsúszása két módon hibázhat: a frontend egy
 * olyan kulcsot címkéz, ami a backend szerint sosem hivatkozás (a nyers
 * kulcsnév jelenne meg emberi címke helyett), vagy a backend felold egy
 * olyan kulcsot, amire a frontend nem tud emberi címkét adni.
 */
function ref_label_keys_source(): string
{
    return (string) file_get_contents(base_path('resources/js/admin/Pages/Audit.vue'));
}

/**
 * @return list<string>
 */
function ref_label_keys(): array
{
    preg_match(
        '/const REF_LABEL_KEYS: Record<string, string> = \{(.*?)\}/s',
        ref_label_keys_source(),
        $matched
    );

    expect($matched)->not->toBeEmpty('Nem találom a REF_LABEL_KEYS objektumot — átnevezték vagy más alakot kapott.');

    preg_match_all('/^\s*([a-z_]+):/m', $matched[1], $keys);

    return $keys[1];
}

it('a Reasons::REF_KEYS és az Audit.vue REF_LABEL_KEYS pontosan ugyanazokat a kulcsokat nevezi', function () {
    expect(ref_label_keys())->toEqualCanonicalizing(Reasons::REF_KEYS);
});

it('van mit őriznie ennek a tesztnek — mindkét lista nem üres', function () {
    expect(ref_label_keys())->not->toBe([])
        ->and(Reasons::REF_KEYS)->not->toBe([]);
});
