export default {
    nav: {
        dashboard: 'Áttekintés',
        subscriptions: 'Előfizetések',
        customers: 'Ügyfelek',
        catalog: 'Katalógus',
        documents: 'Számlázási dokumentumok',
        payments: 'Fizetések',
        dunning: 'Behajtás',
        ledger: 'Főkönyv',
        tokens: 'Tokenek',
        connectors: 'Connectorok',
        audit: 'Audit',
    },
    dashboard: {
        title: 'Áttekintés',
        monthly: 'Havi bevételi ütem',
        annual: 'Éves bevételi ütem',
        atRisk: 'Behajtás alatt',
        ending: 'Periódus végén megszűnik',
        subscriptions: 'Előfizetések',
        started: 'Indult',
        ended: 'Megszűnt',
        byCurrency: 'Devizánként',
        switches: 'Éles kapcsolók',
        asOf: '{moment} állapot',
        pickTenant: 'Válassz bérlőt — minden szám alább arra a bérlőre vonatkozik.',
        currency: 'Deviza',
        window: '{from} — {to}',
    },
    // Minden `SubscriptionState` esetre pontosan egy sor, és ezt szerződéses
    // teszt méri. Az első változatból az `unpaid` és az `incomplete_expired`
    // hiányzott — vagyis pont az a két állapot jelent meg nyers i18n-kulcsként,
    // amelyik azt jelenti, hogy a vevő elvesztette a hozzáférést, vagy soha
    // meg sem kapta.
    state: {
        trialing: 'Próbaidő',
        active: 'Aktív',
        past_due: 'Lejárt',
        unpaid: 'Fizetetlen',
        paused: 'Szüneteltetve',
        canceled: 'Lemondva',
        incomplete: 'Befejezetlen',
        incomplete_expired: 'El sem indult',
    },
    // Számnév után a magyar főnév egyes számban áll — egy alak elég.
    interval: {
        day: '{count} nap',
        week: '{count} hét',
        month: '{count} hónap',
        year: '{count} év',
    },
    switch: {
        payments: 'Fizetés',
        invoicing: 'Számlázás',
        fx: 'Deviza',
        ledgerAuthoritative: 'Főkönyv mérvadó',
        on: 'éles',
        off: 'ki',
    },
    notice: {
        provisional: 'Előzetes — a főkönyv még nem a nyilvántartás alapja.',
        fxStale: 'Az árfolyamok elavultak; a forintösszegek eltérhetnek.',
        unconvertible:
            'Nincs használható árfolyam ehhez: {currencies} — ezek az összegek hiányoznak a forint végösszegből.',
    },
    subscriptions: {
        filter: 'Szűrés állapotra',
        all: 'Mind',
        none: 'Nincs előfizetés ebben az állapotban.',
        interval: 'Ciklus',
        periodEnd: 'Periódus vége',
        ending: 'Megszűnik',
        atPeriodEnd: 'A periódus végén',
        more: 'Továbbiak',
    },
    rail: {
        aria: 'Előfizetés életciklusa: {state}',
    },
    platform: {
        title: 'Platform',
        scope: '{count} bérlő együtt — egyetlen bérlő neve sem áll a száma mellett.',
    },
    error: {
        title: 'Nem elérhető',
        forbidden: 'Ehhez a képernyőhöz olyan szerepkör kell, amit a ventSSO identitásod nem hordoz.',
        noSso: 'A ventPay senkit nem léptet be saját maga. Az identitás a ventSSO-é, és ezen a telepítésen nincs beállítva kibocsátó.',
        signedOut: 'Ennek a munkamenetnek nincs ventSSO identitása.',
    },
} as const
