// GENERATED from docs/openapi/ventpay-v1.yaml — do not edit by hand.
// Regenerate with `make sdk-types`; tests/Contract/SdkTypesInSyncTest.php
// fails when this file and the specification drift apart.
//
// Money is always { amount_minor: integer, currency }: never a float.
// Source: 0b366f83c0fac32f772f7dc6b213e15f91073bc79b7b93aeb8d730dab6253b29

export const VENTPAY_OPENAPI_SHA256 = '0b366f83c0fac32f772f7dc6b213e15f91073bc79b7b93aeb8d730dab6253b29'

/** RFC 7807 problem+json. A `detail` sosem tartalmaz adatbázis- vagy belső hibaüzenetet. */
export interface Problem {
  type: string
  title: string
  status: number
  detail?: string
}

export interface SubscriptionChangeResult {
  id: string
  plan_version_id: string
  state: string
  current_period_end: string
  proration: ProrationResult
}

export interface ProrationResult {
  /** Az összegek a katalógus listaárából számolnak. A kedvezmény a spec 10.3 szerint KÜLÖN dokumentumsor, nem módosított egységár — élő kupon esetén tehát ezek az összegek nem azonosak azzal, amit a vevő fizetni fog. */
  amount_basis: 'list_price_before_discounts'
  /** Ha igaz, az előfizetésre élő kedvezmény vonatkozik, és a `period_net` NEM a fizetendő összeg — a kedvezménysort a számlázási futás számolja. Szándékosan logikai érték, nem darabszám: a helyes összeg kiszámításához ma nincs végpont, és egy szám arra bátorítaná a klienst, hogy maga próbálja meg. */
  discounts_apply: boolean
  lines: ProrationLine[]
  /** A periódus teljes arányosítási nettója, nem ennek a váltásnak az ára. Egy periódusban a második váltás ezt a számot elmozdítja. */
  period_net: Money
}

export interface ProrationLine {
  kind: 'proration_credit' | 'proration_debit'
  amount: Money
  /** A periódusból hátralévő naptári napok a tenant időzónájában. */
  remaining_days: number
  /** A váltás pillanata. Mindkét sor ugyanazt hordozza. */
  prorated_at: string
  /** Az adópont. A jóváíráson az eredeti ügyleté (a periódus kezdete), a terhelésen a váltás napja — a kettő szándékosan különbözik. */
  tax_point_at: string
  period_start: string
  period_end: string
  quantity: number
  plan_version_id?: string | null
}

export interface PlanVersionBody {
  id: string
  plan_id: string
  version: number
  published: boolean
}

export interface PlanVersion {
  data: PlanVersionBody
}

export interface Price {
  id: string
  plan_version_id: string
  currency: string
  interval: 'day' | 'week' | 'month' | 'year'
  interval_count: number
  model: 'flat' | 'per_unit' | 'tiered_graduated' | 'tiered_volume' | 'package' | 'metered'
  /** Null a sávos modelleknél — ott az összegek a sávokon vannak. */
  amount_minor?: number | null
  amount?: Money | null
  tiers?: {
    up_to: number | null
    unit_amount_minor: number
    flat_amount_minor: number
  }[]
}

/** Igaz, amíg a `LEDGER_AUTHORITATIVE` kapcsoló hamis. A számok ilyenkor az üzemi táblákból jönnek, nem a könyvekből: használhatók, de nem véglegesek. Minden reporting válaszon ott van, mert olcsóbb kimondani, mint utólag elmagyarázni annak, aki döntést hozott egyre. */
export type Provisional = boolean

/** Ami a forintos összegeket csinálta. */
export interface FxEvidence {
  rate_ids: string[]
  /** A LEGRÉGEBBI felhasznált jegyzés napja — a leggyengébb láncszem. */
  quote_date: string | null
  /** Igaz, ha bármelyik jegyzés régebbi a kért napnál (hétvége, ünnep, elmaradt betöltés). */
  stale: boolean
  /** Devizák, amikre nem volt használható jegyzés. NEM maradnak ki csendben a forintos összegből. */
  unconvertible: string[]
}

/** Ami nem számít bele az ütembe, darabszámmal — hogy a szám ne csendben legyen kisebb. */
export interface ExcludedFromRunRate {
  trialing: {
    subscriptions: number
  }
  usage_based: {
    subscriptions: number
  }
  /** Terhelés, aminek az ára nem oldható fel, vagy nem hordoz összeget. Nem használatalapú — hiányos, ami más probléma és más javítás. */
  unpriced: {
    subscriptions: number
  }
}

export interface JournalEntry {
  id: string
  occurred_at: string
  description: string
  currency: string
  total_minor: number
  manual: boolean
  /** A tétel, amit ez ellentételez. A ledger sort SOHA nem módosítunk — javítás csak ellentételezéssel. */
  reverses_entry_id?: string | null
  lines: {
    account: string
    debit_minor: number
    credit_minor: number
    currency: string
    /** A könyvelés napján érvényes árfolyamon rögzítve. A riport nem váltja át újra: egy múltbeli hónap nem mozoghat attól, hogy ma más az árfolyam. */
    huf_amount_minor: number
  }[]
}

export interface Money {
  amount_minor: number
  currency: string
}

/** Every /v1 operation, by its operationId. */
export const operations = {
  getEntitlements: { method: 'GET', path: '/entitlements' },
  getTokenBalance: { method: 'GET', path: '/tokens/balance' },
  consumeTokens: { method: 'POST', path: '/tokens/consume' },
  purchaseTokens: { method: 'POST', path: '/tokens/purchase' },
  previewSubscriptionChange: { method: 'POST', path: '/subscriptions/{subscription}/preview' },
  changeSubscriptionPlan: { method: 'POST', path: '/subscriptions/{subscription}/change' },
  recordUsage: { method: 'POST', path: '/usage' },
  listPlans: { method: 'GET', path: '/catalog/plans' },
  createPlan: { method: 'POST', path: '/catalog/plans' },
  draftPlanVersion: { method: 'POST', path: '/catalog/plans/{plan}/versions' },
  showPlanVersion: { method: 'GET', path: '/catalog/plan-versions/{version}' },
  addPrice: { method: 'POST', path: '/catalog/plan-versions/{version}/prices' },
  setPlanVersionFeature: { method: 'POST', path: '/catalog/plan-versions/{version}/features' },
  publishPlanVersion: { method: 'POST', path: '/catalog/plan-versions/{version}/publish' },
  createCoupon: { method: 'POST', path: '/catalog/coupons' },
  revenueReport: { method: 'GET', path: '/reporting/revenue' },
  subscriptionsReport: { method: 'GET', path: '/reporting/subscriptions' },
  ledgerReport: { method: 'GET', path: '/reporting/ledger' },
} as const

export type OperationId = keyof typeof operations
