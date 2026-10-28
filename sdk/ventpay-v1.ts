// GENERATED from docs/openapi/ventpay-v1.yaml — do not edit by hand.
// Regenerate with `make sdk-types`; tests/Contract/SdkTypesInSyncTest.php
// fails when this file and the specification drift apart.
//
// Money is always { amount_minor: integer, currency }: never a float.
// `amount_minor` arrives as a JSON number; it is exact up to
// Number.MAX_SAFE_INTEGER (9 007 199 254 740 991 minor units) — do no
// arithmetic on it: the amounts come formatted from ventPay.
// Source: 375063f148fd461d6fce3dac564c37f2d47f65a7cc41f875ee8c572f46d5a850

export const VENTPAY_OPENAPI_SHA256 = '375063f148fd461d6fce3dac564c37f2d47f65a7cc41f875ee8c572f46d5a850'

export interface CheckoutSession {
  id: string
  status: 'open' | 'complete' | 'expired'
  url: string | null
  expires_at: string | null
  customer_id: string
  subscription_id: string
  subscription_state: string
  billing_missing: Array<'billing_address' | 'tax_number'>
}

export interface TokenOrder {
  id: string
  status: 'tax_review' | 'awaiting_payment' | 'payment_pending' | 'paid' | 'abandoned' | 'canceled'
  customer_id: string
  package_id: string
  product_key: string
  token_count: number
  expires_after_days: number | null
  subtotal: MoneyAmount
  tax: MoneyAmount
  total: MoneyAmount
  billing_document_id: string
}

export interface MoneyAmount {
  amount_minor: number
  currency: string
  /** Lásd `Money.display` — ugyanaz a mező, ugyanazzal a szabállyal (HUMAN-QUEUE #98): lokalizált, a kliens nem elemezheti vissza. */
  display: string
}

export interface TokenPackage {
  id: string
  product_key: string
  key: string
  name: string
  token_count: number
  /** null: nem jár le. */
  expires_after_days: number | null
  price: {
    amount_minor: number
    currency: string
    /** Lásd `Money.display` — ugyanaz a mező, ugyanazzal a szabállyal (HUMAN-QUEUE #98): lokalizált, a kliens nem elemezheti vissza. */
    display: string
  }
}

export type TokenPackageAdmin = TokenPackage & {
  tax_rate_kind: 'standard' | 'reduced' | 'zero' | 'exempt'
  published: boolean
  published_at: string | null
  active: boolean
}

/** RFC 7807 problem+json. A `detail` sosem tartalmaz adatbázis- vagy belső hibaüzenetet. */
export interface Problem {
  type: string
  title: string
  status: number
  detail?: string
}

/** Vemoa M3.4 (2026-10-23). */
export interface Subscription {
  id: string
  /** A fogyasztó app saját hivatkozása az ügyfélre. */
  customer_ref: string | null
  plan_version_id: string
  state: 'incomplete' | 'incomplete_expired' | 'trialing' | 'active' | 'past_due' | 'unpaid' | 'paused' | 'canceled'
  currency: string
  interval: 'day' | 'week' | 'month' | 'year'
  interval_count: number
  current_period_start: string
  current_period_end: string
  trial_end: string | null
  /** A periódus végén lezárul, nem újul meg. */
  cancel_at_period_end: boolean
  /** Mikor kérték a lemondást; a visszavonás törli. */
  canceled_at: string | null
  ended_at: string | null
}

/** Vemoa M3.4 (2026-10-23). Egy kiállított bizonylat. */
export interface Invoice {
  id: string
  billing_document_id: string
  customer_ref: string | null
  kind: 'invoice' | 'storno' | 'correction' | 'proforma' | 'receipt'
  /** A számlázó sorszáma. A ventPay soha nem generál sorszámot. */
  number: string
  /** `false`: a teszt mód Null számlázójának címkéje, amit adóhatóság soha nem lát. */
  is_fiscal: boolean
  /** Bruttó végösszeg; `null` a sztornónál, ami nem összegről szól. */
  total: MoneyAmount | null
  issued_at: string
  /** `false`: a PDF még nincs archiválva — a letöltés addig 409. */
  pdf_available: boolean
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
  /** Ha egy lezárt hónapra eső esemény az első nyitott hónapba könyvelődött (HUMAN-QUEUE #70 a), az eredeti pillanata; egyébként null. Additív mező (HUMAN-QUEUE #94 f, 2026-10-28). */
  booked_late_from?: string | null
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
  /** Lokalizált, ember által olvasható alak a kérés nyelvén (`Accept-Language`, #86 mintája) — ezres tagolással, a deviza tizedesjegyeivel és a pénznemjellel, a nyelv saját szokása szerint (`3 218 400 Ft`, `€32.00`, `32,00 €`). HUMAN-QUEUE #98 (tulajdonosi döntés, 2026-10-01): additív `/v1`-mező. KIZÁRÓLAG megjelenítésre — a kliens NEM elemezheti vissza, az alak nyelvenként és verziók között is változhat anélkül, hogy ez breaking change lenne. Az összeg igazsága változatlanul az `amount_minor` és a `currency`. A `display` nyelve NEM feltétlenül ugyanaz, mint a `Content-Language` fejlécé: a fejléc azt mondja, milyen nyelven van a VÁLASZ SZÖVEGE (hibaüzenetek, mezőleírások — csak a lefordított nyelvekre korlátozva), a `display` pedig egy szélesebb nyelvlistán negociál, mert egy szám csoportosítása nem igényel fordítást. Egy `Accept-Language: de`-vel érkező kérésen a `Content-Language` tehát `en` lehet (a német még nincs lefordítva), miközben a `display` ténylegesen németül (`.` ezres, `,` tizedes) jön. IDEMPOTENS ISMÉTLÉSEN a válasz TÖRZSE — a `display` mezővel együtt — byte-ra ugyanaz, mint az első válaszé: az ismétlés nem fut le újra, tehát a `display` az EREDETI kérés nyelvén marad akkor is, ha a második kérés más `Accept-Language`-et küldött. A `Content-Language` fejléc ettől függetlenül mindig AZ AKTUÁLIS kérés nyelvét mondja ki. A kettő emiatt egy ismétlésen eltérhet — ez nem hiba, és nem érinti az `amount_minor`/`currency` párt, amit a kliens ténylegesen felhasznál. */
  display: string
}

/** Path and query parameters of `getEntitlements`. */
export interface GetEntitlementsParams {
  /** A fogyasztó app saját hivatkozása az ügyfélre, például `ventstudio:tenant_42`. */
  customer_ref: string
}

/** Successful response body of `getEntitlements`. */
export type GetEntitlementsResponse = {
  /** A plan kulcsa. Null, ha az ügyfélnek nincs előfizetése. */
  plan: string | null
  /** Az előfizetés állapota, amiből a hozzáférés következik. */
  status: string
  /** Kulcs → korlát. A `null` KORLÁTLAN, nem nulla: nulla kvótával a funkció egyáltalán nem használható, ami az ellenkező állítás. Visszavont hozzáférésnél üres. */
  features: Record<string, number | null>
  access: 'full' | 'read_only' | 'revoked'
  valid_until: string | null
  etag: string
  /** Additív (Vemoa M3.4, 2026-10-23). `true`: az ügyfél lemondta az előfizetést a periódus végére — a hozzáférés `valid_until`-ig az, amit az `access` mond, utána nem újul meg. A lemondás és a visszavonása új `etag`-et, új verziót és egy `entitlement.changed` eseményt ad; a többi pillanatkép etagje nem változott. */
  cancel_at_period_end: boolean
}

/** Path and query parameters of `getTokenBalance`. */
export interface GetTokenBalanceParams {
  customer_ref: string
  /** Melyik termék tokenjei. Kötelező: közös egyenlegből a vevő aláírásokra költené a tárhelyét. */
  product: string
}

/** Successful response body of `getTokenBalance`. */
export type GetTokenBalanceResponse = {
  product: string
  balance: number
  overdraft_limit: number
  low_balance_threshold: number | null
}

/** Request body of `consumeTokens`. */
export type ConsumeTokensRequest = {
  customer_ref: string
  product: string
  tokens?: number
  /** A hívó saját neve annak, amiért fizet — `ventsign:envelope_9f3a`. Körülvágásra kerül; a kis- és nagybetű SZÁMÍT. A `revoke:` előtag foglalt (422): azzal a ventPay a jóváírt token-rendelés visszavont tokenjeit jelöli, és így jelenik meg a `token_wallet.debited` webhookban is. */
  consumption_key: string
}

/** Successful response body of `consumeTokens`. */
export type ConsumeTokensResponse = {
  movement_id: string
  tokens: number
  /** Az egyenleg a mozgás UTÁN. Idempotens visszajátszásnál a tárolt válasz jön vissza, tehát ez a mozgás pillanatára vonatkozik — nem a mostani egyenleg. */
  balance_after: number
}

/** Request body of `purchaseTokens`. */
export type PurchaseTokensRequest = {
  customer_ref: string
  product: string
  tokens: number
  reference: string
  /** A tétel lejárata. A megadott pillanat INKLUZÍV, és a JÖVŐBEN kell lennie: egy múltbeli dátum azt jelentené, hogy a vevő kifizeti a csomagot, és a következő éjszakai futás teljesen leírja. */
  expires_at?: string
}

/** Successful response body of `purchaseTokens`. */
export type PurchaseTokensResponse = {
  product: string
  balance: number
}

/** Path and query parameters of `previewSubscriptionChange`. */
export interface PreviewSubscriptionChangeParams {
  subscription: string
}

/** Request body of `previewSubscriptionChange`. */
export type PreviewSubscriptionChangeRequest = {
  plan_version_id: string
  /** Elhagyva az előfizetés JELENLEGI darabszámát jelenti, nem egyet. A csomagváltás a csomagról szól; aki nem mond darabszámot, az nem mondott le licencekről. A megadott érték a váltás utáni darabszám. */
  quantity?: number
}

/** Successful response body of `previewSubscriptionChange`. */
export type PreviewSubscriptionChangeResponse = {
  data: ProrationResult
}

/** Path and query parameters of `changeSubscriptionPlan`. */
export interface ChangeSubscriptionPlanParams {
  subscription: string
}

/** Request body of `changeSubscriptionPlan`. */
export type ChangeSubscriptionPlanRequest = {
  plan_version_id: string
  /** Elhagyva az előfizetés JELENLEGI darabszámát jelenti, nem egyet. A csomagváltás a csomagról szól; aki nem mond darabszámot, az nem mondott le licencekről. A megadott érték a váltás utáni darabszám. */
  quantity?: number
  /** Zárt lista. Az indoklás az előfizetés eseménytörténetébe kerül, ami append-only és évekig őrzött — szabad szöveg ott nyitott csatorna volna a személyes adatnak, törlési út nélkül. A `system` szándékosan nincs a listán: a rendszer saját műveleteit nem a hívó nevezi meg. */
  reason: 'upgrade' | 'downgrade' | 'quantity_change' | 'customer_request' | 'correction' | 'migration'
  /** Amit egy ember a saját szavaival hozzátenne. Külön mezőben, saját megőrzési szabállyal: törölhető anélkül, hogy az auditnyom sérülne. Az auditsorba NEM kerül bele. */
  note?: string | null
}

/** Successful response body of `changeSubscriptionPlan`. */
export type ChangeSubscriptionPlanResponse = {
  data: SubscriptionChangeResult
}

/** Path and query parameters of `getSubscription`. */
export interface GetSubscriptionParams {
  subscription: string
}

/** Successful response body of `getSubscription`. */
export type GetSubscriptionResponse = {
  data: Subscription
}

/** Path and query parameters of `cancelSubscription`. */
export interface CancelSubscriptionParams {
  subscription: string
}

/** Request body of `cancelSubscription`. */
export type CancelSubscriptionRequest = {
  at_period_end?: boolean
}

/** Successful response body of `cancelSubscription`. */
export type CancelSubscriptionResponse = {
  data: Subscription
}

/** Path and query parameters of `resumeSubscription`. */
export interface ResumeSubscriptionParams {
  subscription: string
}

/** Successful response body of `resumeSubscription`. */
export type ResumeSubscriptionResponse = {
  data: Subscription
}

/** Path and query parameters of `listInvoices`. */
export interface ListInvoicesParams {
  customer_ref: string
  limit?: number
  /** Az előző oldal `meta.next_cursor` értéke. Értelmezhetetlen cursor 422, nem csendben az első oldal. */
  cursor?: string
}

/** Successful response body of `listInvoices`. */
export type ListInvoicesResponse = {
  data: Invoice[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Path and query parameters of `getInvoicePdf`. */
export interface GetInvoicePdfParams {
  invoice: string
}

/** Request body of `recordUsage`. */
export type RecordUsageRequest = {
  customer_ref: string
  meter: string
  /** EGÉSZ. Egy fogyasztási mennyiség megtörtént dolgokat számol; a tört érték mérés lenne, és lebegőpontos számot tenne a pénz mellé. */
  quantity: number
  occurred_at: string
  /** A jelentő saját neve erre a batch-re. Mérőnként EGYEDI. */
  reference: string
}

/** Successful response body of `recordUsage`. */
export type RecordUsageResponse = {
  usage_id: string
  meter: string
  quantity: number
  /** Elérte-e már számlát. A „rögzítve" és a „kiszámlázva" nem ugyanaz. */
  billed: boolean
}

/** Path and query parameters of `listPlans`. */
export interface ListPlansParams {
  cursor?: string
  limit?: number
}

/** Successful response body of `listPlans`. */
export type ListPlansResponse = {
  data: {
    id: string
    product_id: string
    key: string
    name: string
    active: boolean
  }[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Request body of `createPlan`. */
export type CreatePlanRequest = {
  product_key: string
  plan_key: string
  name: string
}

/** Successful response body of `createPlan`. */
export type CreatePlanResponse = {
  data: {
    id: string
    product_id: string
    key: string
    name: string
  }
}

/** Path and query parameters of `draftPlanVersion`. */
export interface DraftPlanVersionParams {
  plan: string
}

/** Successful response body of `draftPlanVersion`. */
export type DraftPlanVersionResponse = PlanVersion

/** Path and query parameters of `showPlanVersion`. */
export interface ShowPlanVersionParams {
  version: string
}

/** Successful response body of `showPlanVersion`. */
export type ShowPlanVersionResponse = {
  data: PlanVersionBody & {
    prices: Price[]
    /** Képességkulcs → limit. A `null` KORLÁTLAN, nem nulla. */
    features: Record<string, number | null>
  }
}

/** Path and query parameters of `addPrice`. */
export interface AddPriceParams {
  version: string
}

/** Request body of `addPrice`. */
export type AddPriceRequest = {
  currency: string
  interval: 'day' | 'week' | 'month' | 'year'
  interval_count?: number
  model: 'flat' | 'per_unit' | 'tiered_graduated' | 'tiered_volume' | 'package' | 'metered'
  /** Kötelező `flat`, `per_unit`, `package` és `metered` modellnél. Sávosnál az összegek a sávokon vannak. */
  amount_minor?: number
  package_size?: number
  meter_key?: string
  tiers?: {
    /** A null a végtelen felső sáv. Pontosan egy ilyen van, és az az utolsó. */
    up_to: number | null
    unit_amount_minor: number
    flat_amount_minor?: number
  }[]
}

/** Successful response body of `addPrice`. */
export type AddPriceResponse = {
  data: Price
}

/** Path and query parameters of `setPlanVersionFeature`. */
export interface SetPlanVersionFeatureParams {
  version: string
}

/** Request body of `setPlanVersionFeature`. */
export type SetPlanVersionFeatureRequest = {
  feature_key: string
  limit: number | null
}

/** Successful response body of `setPlanVersionFeature`. */
export type SetPlanVersionFeatureResponse = {
  data: {
    plan_version_id: string
    features: Record<string, number | null>
  }
}

/** Path and query parameters of `publishPlanVersion`. */
export interface PublishPlanVersionParams {
  version: string
}

/** Successful response body of `publishPlanVersion`. */
export type PublishPlanVersionResponse = {
  data: PlanVersionBody & {
    published_at?: string
  }
}

/** Request body of `createCoupon`. */
export type CreateCouponRequest = {
  code: string
  duration: 'once' | 'repeating' | 'forever'
  /** Kötelező `repeating` időtartamnál. */
  duration_in_periods?: number | null
  /** Bázispont — 10000 a száz százalék. Egész, hogy ne kelljen lebegőpontos kedvezmény. */
  percent_bp?: number | null
  amount_minor?: number | null
  currency?: string | null
  redeem_by?: string | null
  max_redemptions?: number | null
  stackable?: boolean
  plan_id?: string | null
}

/** Successful response body of `createCoupon`. */
export type CreateCouponResponse = {
  data: {
    id: string
    code: string
  }
}

/** Request body of `createCheckoutSession`. */
export type CreateCheckoutSessionRequest = {
  customer_ref: string
  plan_version_id: string
  currency: string
  interval?: 'day' | 'week' | 'month' | 'year'
  interval_count?: number
  success_url: string
  cancel_url: string
  customer?: {
    name?: string
    email?: string | null
  }
  billing?: {
    billing_address?: {
      street_address?: string
      locality?: string
      postal_code?: string
      country?: string
    }
    company_name?: string
    tax_number?: string
    eu_vat_number?: string
  }
}

/** Successful response body of `createCheckoutSession`. */
export type CreateCheckoutSessionResponse = {
  data: CheckoutSession
}

/** Request body of `createBillingPortalSession`. */
export type CreateBillingPortalSessionRequest = {
  customer_ref: string
  return_url: string
}

/** Successful response body of `createBillingPortalSession`. */
export type CreateBillingPortalSessionResponse = {
  data: {
    url: string
  }
}

/** Request body of `placeTokenOrder`. */
export type PlaceTokenOrderRequest = {
  customer_ref: string
  package_id: string
}

/** Successful response body of `placeTokenOrder`. */
export type PlaceTokenOrderResponse = {
  data: TokenOrder
}

/** Path and query parameters of `showTokenOrder`. */
export interface ShowTokenOrderParams {
  order: string
}

/** Successful response body of `showTokenOrder`. */
export type ShowTokenOrderResponse = {
  data: TokenOrder
}

/** Path and query parameters of `listSellableTokenPackages`. */
export interface ListSellableTokenPackagesParams {
  product_key?: string
  cursor?: string
  limit?: number
}

/** Successful response body of `listSellableTokenPackages`. */
export type ListSellableTokenPackagesResponse = {
  data: TokenPackage[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Path and query parameters of `listTokenPackages`. */
export interface ListTokenPackagesParams {
  cursor?: string
  limit?: number
}

/** Successful response body of `listTokenPackages`. */
export type ListTokenPackagesResponse = {
  data: TokenPackageAdmin[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Request body of `createTokenPackage`. */
export type CreateTokenPackageRequest = {
  product_key: string
  package_key: string
  name: string
  token_count: number
  expires_after_days?: number | null
  tax_rate_kind: 'standard' | 'reduced' | 'zero' | 'exempt'
  price: {
    amount_minor: number
    currency: 'HUF'
  }
}

/** Successful response body of `createTokenPackage`. */
export type CreateTokenPackageResponse = {
  data: TokenPackageAdmin
}

/** Path and query parameters of `discardTokenPackage`. */
export interface DiscardTokenPackageParams {
  package: string
}

/** Path and query parameters of `publishTokenPackage`. */
export interface PublishTokenPackageParams {
  package: string
}

/** Successful response body of `publishTokenPackage`. */
export type PublishTokenPackageResponse = {
  data: TokenPackageAdmin
}

/** Path and query parameters of `deactivateTokenPackage`. */
export interface DeactivateTokenPackageParams {
  package: string
}

/** Successful response body of `deactivateTokenPackage`. */
export type DeactivateTokenPackageResponse = {
  data: TokenPackageAdmin
}

/** Path and query parameters of `revenueReport`. */
export interface RevenueReportParams {
  /** Melyik világ adatai (ADR 0004 §7, §8). Alapértelmezés a hitelesítő világa: éles kliensnek az éles, teszt kliensnek a teszt — aki nem küldi, ugyanazt kapja, mint eddig. Éles kliens `false`-szal a tesztet kérheti; teszt kliens `true`-ra 403-at kap: teszt kulcs valódi számot nem olvas. A válasz a `Ventpay-Livemode` fejlécben megmondja, melyik világé. */
  livemode?: boolean
}

/** Successful response body of `revenueReport`. */
export type RevenueReportResponse = {
  as_of: string
  /** Devizakód → havi ütem. */
  monthly: Record<string, Money>
  annual: Record<string, Money>
  /** A havi ütem azon része, ami behajtás alatt áll (`past_due`). */
  at_risk?: Record<string, Money>
  /** A havi ütem azon része, ami az időszak végén lemond. */
  ending?: Record<string, Money>
  monthly_huf: Money
  annual_huf: Money
  fx: FxEvidence
  excluded: ExcludedFromRunRate
  provisional: Provisional
}

/** Path and query parameters of `subscriptionsReport`. */
export interface SubscriptionsReportParams {
  /** Melyik világ adatai (ADR 0004 §7, §8). Alapértelmezés a hitelesítő világa: éles kliensnek az éles, teszt kliensnek a teszt — aki nem küldi, ugyanazt kapja, mint eddig. Éles kliens `false`-szal a tesztet kérheti; teszt kliens `true`-ra 403-at kap: teszt kulcs valódi számot nem olvas. A válasz a `Ventpay-Livemode` fejlécben megmondja, melyik világé. */
  livemode?: boolean
  from?: string
  to?: string
}

/** Successful response body of `subscriptionsReport`. */
export type SubscriptionsReportResponse = {
  as_of: string
  window: {
    from: string
    to: string
  }
  /** Minden állapot szerepel, a nullák is. Egy elhagyott mező azt is jelenthetné, hogy az állapot nem létezik. **A MAI állapot**, nem az ablaké: a `started`, az `ended` és az `active_at_window_start` az ablakról szól, ez a blokk a mostról. Múltbeli ablaknál a kettő szándékosan két különböző időpontról beszél. */
  counts_by_state: Record<string, number>
  started: number
  ended: number
  /** A churn nevezője — az ablak ELEJI bázis, nem a mai. */
  active_at_window_start: number
  provisional: Provisional
}

/** Path and query parameters of `ledgerReport`. */
export interface LedgerReportParams {
  /** Melyik világ adatai (ADR 0004 §7, §8). Alapértelmezés a hitelesítő világa: éles kliensnek az éles, teszt kliensnek a teszt — aki nem küldi, ugyanazt kapja, mint eddig. Éles kliens `false`-szal a tesztet kérheti; teszt kliens `true`-ra 403-at kap: teszt kulcs valódi számot nem olvas. A válasz a `Ventpay-Livemode` fejlécben megmondja, melyik világé. */
  livemode?: boolean
  /** Amit az előző lap adott. Átlátszatlan — ne számold ki. */
  cursor?: string
  limit?: number
  from?: string
  to?: string
}

/** Successful response body of `ledgerReport`. */
export type LedgerReportResponse = {
  entries: JournalEntry[]
  /** Null, ha nincs több lap. */
  next_cursor: string | null
  /** Számlaszám → forintos tartozik és követel összeg az ABLAKRA. */
  trial_balance: Record<string, {
    debit: number
    credit: number
  }>
  balances: boolean
  /** Igaz, ha az ablakban van olyan tétel, amit a horizont még visszatart. Egy `next_cursor: null` ÖNMAGÁBAN nem tudja megmondani, hogy „ennyi van" vagy „ennyi ülepedett le" — egy beragadt tranzakció mellett az export némán hiányos lenne. Ilyenkor a lekérést később meg kell ismételni; a visszatartott tételek a helyükön jelennek meg. Az ABLAKRA felel, nem a lapra: egy ötven lapos export mind az ötven válaszában igaz marad, amíg egyetlen tétel is vissza van tartva. */
  withheld: boolean
  provisional: Provisional
}

/** Every /v1 operation, by its operationId. */
export const operations = {
  getEntitlements: { method: 'GET', path: '/entitlements' },
  getTokenBalance: { method: 'GET', path: '/tokens/balance' },
  consumeTokens: { method: 'POST', path: '/tokens/consume' },
  purchaseTokens: { method: 'POST', path: '/tokens/purchase' },
  previewSubscriptionChange: { method: 'POST', path: '/subscriptions/{subscription}/preview' },
  changeSubscriptionPlan: { method: 'POST', path: '/subscriptions/{subscription}/change' },
  getSubscription: { method: 'GET', path: '/subscriptions/{subscription}' },
  cancelSubscription: { method: 'POST', path: '/subscriptions/{subscription}/cancel' },
  resumeSubscription: { method: 'POST', path: '/subscriptions/{subscription}/resume' },
  listInvoices: { method: 'GET', path: '/invoices' },
  getInvoicePdf: { method: 'GET', path: '/invoices/{invoice}/pdf' },
  recordUsage: { method: 'POST', path: '/usage' },
  listPlans: { method: 'GET', path: '/catalog/plans' },
  createPlan: { method: 'POST', path: '/catalog/plans' },
  draftPlanVersion: { method: 'POST', path: '/catalog/plans/{plan}/versions' },
  showPlanVersion: { method: 'GET', path: '/catalog/plan-versions/{version}' },
  addPrice: { method: 'POST', path: '/catalog/plan-versions/{version}/prices' },
  setPlanVersionFeature: { method: 'POST', path: '/catalog/plan-versions/{version}/features' },
  publishPlanVersion: { method: 'POST', path: '/catalog/plan-versions/{version}/publish' },
  createCoupon: { method: 'POST', path: '/catalog/coupons' },
  createCheckoutSession: { method: 'POST', path: '/checkout-sessions' },
  createBillingPortalSession: { method: 'POST', path: '/billing-portal-sessions' },
  placeTokenOrder: { method: 'POST', path: '/token-orders' },
  showTokenOrder: { method: 'GET', path: '/token-orders/{order}' },
  listSellableTokenPackages: { method: 'GET', path: '/token-packages' },
  listTokenPackages: { method: 'GET', path: '/catalog/token-packages' },
  createTokenPackage: { method: 'POST', path: '/catalog/token-packages' },
  discardTokenPackage: { method: 'DELETE', path: '/catalog/token-packages/{package}' },
  publishTokenPackage: { method: 'POST', path: '/catalog/token-packages/{package}/publish' },
  deactivateTokenPackage: { method: 'POST', path: '/catalog/token-packages/{package}/deactivate' },
  revenueReport: { method: 'GET', path: '/reporting/revenue' },
  subscriptionsReport: { method: 'GET', path: '/reporting/subscriptions' },
  ledgerReport: { method: 'GET', path: '/reporting/ledger' },
} as const

export type OperationId = keyof typeof operations
