export default {
    nav: {
        dashboard: 'Dashboard',
        subscriptions: 'Subscriptions',
        customers: 'Customers',
        catalog: 'Catalogue',
        documents: 'Billing documents',
        payments: 'Payments',
        dunning: 'Dunning',
        ledger: 'Ledger',
        tokens: 'Tokens',
        connectors: 'Connectors',
        audit: 'Audit',
    },
    dashboard: {
        title: 'Dashboard',
        monthly: 'Monthly run rate',
        annual: 'Annual run rate',
        atRisk: 'In dunning',
        ending: 'Cancelling at period end',
        subscriptions: 'Subscriptions',
        started: 'Started',
        ended: 'Ended',
        byCurrency: 'By currency',
        switches: 'Live switches',
        asOf: 'As of {moment}',
        pickTenant: 'Choose a tenant — every figure below is that tenant’s.',
        currency: 'Currency',
        window: '{from} to {to}',
    },
    // ONE ENTRY PER `SubscriptionState` CASE, and a contract test measures
    // that. `unpaid` and `incomplete_expired` were missing from the first
    // version, so the two states that mean a customer has lost access — or
    // never gained it — were the two that rendered as a raw i18n key.
    state: {
        trialing: 'Trial',
        active: 'Active',
        past_due: 'Past due',
        unpaid: 'Unpaid',
        paused: 'Paused',
        canceled: 'Cancelled',
        incomplete: 'Incomplete',
        incomplete_expired: 'Never started',
    },
    // One entry per billing unit (`PeriodCalculator::INTERVALS`), measured by
    // a contract test. `{count}` is vue-i18n's implicit plural argument.
    interval: {
        day: '{count} day | {count} days',
        week: '{count} week | {count} weeks',
        month: '{count} month | {count} months',
        year: '{count} year | {count} years',
    },
    switch: {
        payments: 'Payments',
        invoicing: 'Invoicing',
        fx: 'FX',
        ledgerAuthoritative: 'Ledger authoritative',
        on: 'live',
        off: 'off',
    },
    notice: {
        // Not decoration. A figure derived from a ledger that is not yet the
        // book of record gets quoted in a board meeting unless the screen
        // says what it is.
        provisional: 'Provisional — the ledger is not yet the book of record.',
        fxStale: 'The exchange rates are stale; the forint totals may be out of date.',
        unconvertible:
            'No usable quotation for {currencies} — those amounts are missing from the forint total.',
    },
    subscriptions: {
        filter: 'Filter by state',
        all: 'All',
        none: 'No subscriptions in this state.',
        interval: 'Interval',
        periodEnd: 'Period ends',
        ending: 'Ending',
        atPeriodEnd: 'At period end',
        more: 'Load more',
    },
    customers: {
        none: 'No customers yet.',
        noEmail: 'No e-mail on file',
        since: 'Since {date}',
        more: 'Load more',
    },
    customer: {
        back: 'All customers',
        profile: 'Profile',
        email: 'E-mail',
        externalRef: 'Reference in the consuming app',
        since: 'Customer since',
        billing: 'Billing',
        currency: 'Billing currency',
        invoiceEmail: 'Invoices go to',
        address: 'Billing address',
        noAddress: 'No billing address yet — an invoice cannot be issued without one.',
        taxIdentity: 'Tax identity',
        noTaxIdentity: 'No tax identity on file.',
        validated: 'Confirmed on {date}',
        neverValidated: 'Never checked — which is not the same as valid.',
        cards: 'Payment methods',
        noCards: 'No payment method on file.',
        unknownBrand: 'Card',
        attached: 'Attached',
        detached: 'Removed on {date}',
        none: '—',
    },
    audit: {
        none: 'Nothing recorded yet.',
        historyOf: 'History of {type} {id}',
        clear: 'Show everything',
        older: 'Older entries',
        trace: 'Trace {id}',
        // One per `AuditActor` kind. The id is the pseudonymous ventSSO
        // subject, never an e-mail address (specifikáció 21.4).
        actor: {
            member: 'Member {id}',
            service_client: 'Service client {id}',
            system: 'ventPay itself',
        },
    },
    rail: {
        aria: 'Subscription lifecycle: {state}',
    },
    platform: {
        title: 'Platform',
        scope: 'Across {count} tenants — no tenant is named beside its figure.',
    },
    error: {
        title: 'Unavailable',
        forbidden: 'This screen needs a role your ventSSO identity does not carry.',
        noSso: 'ventPay does not sign anyone in on its own. Identity belongs to ventSSO, and this deployment has no issuer configured.',
        signedOut: 'This session has no ventSSO identity.',
    },
} as const
