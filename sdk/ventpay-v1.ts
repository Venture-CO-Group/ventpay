// GENERATED from docs/openapi/ventpay-v1.yaml — do not edit by hand.
// Regenerate with `make sdk-types`; tests/Contract/SdkTypesInSyncTest.php
// fails when this file and the specification drift apart.
//
// Money is always { amount_minor: integer, currency }: never a float.
// `amount_minor` arrives as a JSON number; it is exact up to
// Number.MAX_SAFE_INTEGER (9 007 199 254 740 991 minor units) — do no
// arithmetic on it: the amounts come formatted from ventPay.
// Source: 50b0938d4d79d4e9869d757c23eb5f8f89c98a2770941ecf3de23b29e748a955

export const VENTPAY_OPENAPI_SHA256 = '50b0938d4d79d4e9869d757c23eb5f8f89c98a2770941ecf3de23b29e748a955'

/** `deposit` foglaló, `balance` maradék, `full` teljes ár, `pass` bérlet. */
export type MerchantPaymentPurpose = 'deposit' | 'balance' | 'full' | 'pass'

export type CardBrand = 'visa' | 'mastercard' | 'amex' | 'jcb' | 'unionpay' | 'diners' | 'discover' | 'other'

export interface MoneyInput {
  amount_minor: number
  currency: string
}

/** A jövőbeli, merchant által kezdeményezett terhelésekhez adott hozzájárulás szövege (12.3). A VENDÉG a hosztolt oldalon látja és fogadja el; a ventPay a szöveget, a verziót és az időt a visszakérdezett megerősítésből rögzíti. Vendég-PII (név, e-mail) nem kerülhet bele. */
export interface MandateInput {
  text_version: string
  /** A szerver csak az e-mail-címet tartalmazó szöveget utasítja el (422); más vendég-PII (név, telefonszám) kiszűrése a hívó felelőssége — a szöveg a merchant mandátum-sablonja, nem a vendég adata. */
  text: string
  /** A célok, amelyekre a vendég a későbbi terhelést engedi. */
  purposes: MerchantPaymentPurpose[]
  /** Egy későbbi terhelés felső összege, a fizetés pénznemében. */
  max_amount: MoneyInput
  /** Hány off-session terhelést enged a mandátum egy naptári napon (Europe/Budapest). Elhagyva 1 (HUMAN-QUEUE #161, tulajdonosi döntés, 2026-12-12). Minden terhelés számít, kivéve a `failed`, `canceled` és `expired` állapotúakat (a folyamatban lévő is); a napi korlát fölötti terhelés 422 `mandate-exceeded` (`reason: daily_charges`), írás és a szolgáltató hívása előtt. Ettől függetlenül a mandátumon naponta legfeljebb három **elbukott** kísérlet lehet (HUMAN-QUEUE #168, tulajdonosi döntés, 2026-12-12; 1.28.2): a negyedik kísérlet 422 `mandate-exceeded` (`reason: failed_attempts`), a szolgáltató hívása nélkül; ez nem kérésmező. A még folyamatban lévő kísérlet (`processing`, `requires_payment_method`) is számít, amíg le nem zárul — egy egyidejű sorozat ideiglenesen blokkolja a továbbiakat; a nap a kísérlet létrehozásáé (23:59-kor indított, 00:01-kor elbukott kísérlet az előző napra számít). **A fogyasztó app nevezze meg a napi korlátot a mandátum saját szövegében:** ezen a közvetlen úton a vendég a hosztolt oldalon csak ezt a szöveget látja, a ventPay nem fűz hozzá semmit (a fizetési linknél a `/m/pay` oldal és a helyettesítő mondat megnevezi). 1.28.1 óta. */
  max_charges_per_day?: number
}

export interface MerchantPaymentCreate {
  merchant: string
  /** A vendég a hívó app saját hivatkozásával (`<előtag>:<átlátszatlan-azonosító>`). Ismeretlen hivatkozásra a ventPay új ügyfelet hoz létre NÉV NÉLKÜL: a neve maga a hivatkozás (vendég-PII nem kell és nem kerül a ventPay-be). Ugyanez az ügyfél a bérlő többi végpontján is ezzel a hivatkozással mint névvel látszik. */
  customer_ref: string
  amount: MoneyInput
  purpose: MerchantPaymentPurpose
  /** A hosztolt oldalon a tétel neve; hiányában a merchant megjelenített neve. */
  description?: string
  save_payment_method_for?: 'off_session' | 'none'
  mandate?: MandateInput
  /** Off-session terhelés a vendég mentett kártyájára (V4b); `payment_method` kötelező mellé. */
  off_session?: boolean
  /** A vendég ennél a merchantnál mentett kártyája (`MerchantPaymentMethod.id`); csak `off_session`-nel. */
  payment_method?: string
  /** Kötelezően `https://` cím; ide tér vissza a vendég sikeres fizetés után. V5a: az originje (séma, hoszt, port) a bérlő engedélyezett visszatérési listáján kell legyen (`tenant_return_urls`, világonként) — különben, és üres listánál mindig, 422. */
  success_url: string
  /** Kötelezően `https://` cím; ide tér vissza a vendég, ha megszakítja. Originje a bérlő listáján (lásd `success_url`). */
  cancel_url: string
  metadata?: {
    /** A hívó saját hivatkozása (pl. foglalás). A szerver csak az e-mail-címet utasítja el (422); más vendég-PII (név, telefonszám) kiszűrése a hívó felelőssége. */
    external_ref?: string
  }
}

/** Kártyaadat nincs — márka, utolsó négy számjegy, lejárat hó/év (2. tiltás, D1 kivétel). */
export interface MerchantPaymentMethod {
  id: string
  type: 'card'
  brand: CardBrand
  last4: string
  exp_month: number
  exp_year: number
  /** `merchant`: a merchant fiókján mentve. `platform`: később (V6). */
  scope: 'merchant' | 'platform'
  mandate_recorded_at: string
}

export interface MerchantRefundCreate {
  /** Hiányában a még vissza nem térített teljes összeg. */
  amount?: MoneyInput
  reason?: 'customer_request' | 'duplicate' | 'suspected_fraud' | 'appointment_canceled_by_merchant' | null
}

export interface MerchantRefund {
  id: string
  merchant_payment_id: string
  amount: Money
  platform_fee_refunded: Money
  status: 'pending' | 'succeeded' | 'failed' | 'canceled'
  /** `api`: a ventPay-en át indított; `provider`: a merchant a szolgáltató felületén adta, egy ventPay-terhelésen. */
  origin: 'api' | 'provider'
  reason: 'customer_request' | 'duplicate' | 'suspected_fraud' | 'appointment_canceled_by_merchant' | null
  created_at: string
}

export interface MerchantPaymentLinkCreate {
  merchant: string
  /** A vendég a hívó app hivatkozásával, mint a `MerchantPaymentCreate`-ben. Az oldalon nem látszik. */
  customer_ref: string
  amount: MoneyInput
  purpose: MerchantPaymentPurpose
  /** Az oldalon és a hosztolt oldalon a tétel neve; hiányában a merchant neve. E-mail-cím nem lehet benne, és a vendég neve sem (a link továbbítható; GDPR — az ügyfél törlése ezt a mezőt is üríti). */
  description?: string
  /** A jövőben, legfeljebb 14 nap múlva; hiányában 7 nap. */
  expires_at?: string
  save_payment_method_for?: 'off_session' | 'none'
  /** A `/m/pay` oldal a vendég SAJÁT, a ventPay-nél (platformszinten) mentett kártyáit is felkínálja, a hosztolt oldal mellett. Csak `save_payment_method_for: off_session` és mandátum mellett (különben 422): a kártya csak azután kerül a merchant fiókjára, hogy a vendég a merchantnak szóló mandátumot a ventPay oldalán elfogadta. A vendég jelenlétében, azonnal terhelődik (a `merchant_payment.off_session` ekkor `false`, 3-D Secure kérve). A kártyát a szolgáltató csak az első, SIKERES terhelés után csatolja, és a mandátum is csak ekkor lép életbe a későbbi off-session terhelésekre; sikertelen vagy félbehagyott első terhelésnél a kártya a merchantnál leválik. A kártyaadat (márka, utolsó négy számjegy, lejárat) csak a vendég oldalán látszik. */
  offer_saved_cards?: boolean
  mandate?: MandatePageInput
  metadata?: {
    /** A hívó saját hivatkozása (például foglalásazonosító). Vendég neve vagy más PII nem lehet benne. */
    external_ref?: string
  }
}

/** A `MandateInput` fizetési linkes változata: a VENDÉG a `/m/pay` oldalon látja teljes egészében és ott fogadja el. A hosztolt oldal gombja mellett is megjelenik — legfeljebb 1200 karakterig a teljes szöveg, hosszabbnál egy verziózott, a merchantot nevező mondat, ami az előző oldalon mutatott feltételekre utal. A ventPay a kártyát csak akkor menti, ha a hosztolt oldal visszakérdezve pontosan ezt a szöveget mutatta. Vendég-PII nem kerülhet bele. */
export interface MandatePageInput {
  text_version: string
  /** A szerver csak az e-mail-címet tartalmazó szöveget utasítja el (422); más vendég-PII kiszűrése a hívó felelőssége. */
  text: string
  purposes: MerchantPaymentPurpose[]
  /** Egy későbbi terhelés felső összege, a fizetés pénznemében. */
  max_amount: MoneyInput
  /** Hány off-session terhelést enged a mandátum egy naptári napon (Europe/Budapest). Elhagyva 1 (HUMAN-QUEUE #161, tulajdonosi döntés, 2026-12-12). Minden terhelés számít, kivéve a `failed`, `canceled` és `expired` állapotúakat (a folyamatban lévő is); a napi korlát fölötti terhelés 422 `mandate-exceeded` (`reason: daily_charges`), írás és a szolgáltató hívása előtt. Ettől függetlenül a mandátumon naponta legfeljebb három **elbukott** kísérlet lehet (HUMAN-QUEUE #168, tulajdonosi döntés, 2026-12-12; 1.28.2): a negyedik kísérlet 422 `mandate-exceeded` (`reason: failed_attempts`), a szolgáltató hívása nélkül; ez nem kérésmező. A még folyamatban lévő kísérlet (`processing`, `requires_payment_method`) is számít, amíg le nem zárul — egy egyidejű sorozat ideiglenesen blokkolja a továbbiakat; a nap a kísérlet létrehozásáé (23:59-kor indított, 00:01-kor elbukott kísérlet az előző napra számít). A `/m/pay` oldal a mandátum szövege alatt, a hosszú szöveg helyetti Checkout-mondat a mondatban megnevezi; ha a teljes szöveg a Checkouton is megjelenik (≤ 1200 karakter), a fogyasztó app a saját szövegében is nevezze meg. 1.28.1 óta. */
  max_charges_per_day?: number
}

export interface MerchantPaymentLink {
  id: string
  merchant_id: string
  /** A lejárt idejű nyitott link `expired`. */
  status: 'open' | 'paid' | 'expired' | 'revoked'
  amount: Money
  purpose: MerchantPaymentPurpose
  /** A linket elhasználó (első sikeres) fizetés. */
  merchant_payment_id: string | null
  expires_at: string
  /** `https://pay.ventureco.app/m/pay/{token}` — csak a létrehozó válaszban, egyszer. */
  url: string | null
}

export interface MerchantPayment {
  id: string
  merchant_id: string
  customer_id: string
  purpose: MerchantPaymentPurpose
  status: 'requires_payment_method' | 'requires_action' | 'processing' | 'succeeded' | 'partially_refunded' | 'refunded' | 'failed' | 'canceled' | 'expired'
  amount: Money
  amount_refunded: Money
  platform_fee: Money
  /** Tájékoztató; a merchant fiókján terhelt szolgáltatói díj, ha már ismert. */
  provider_fee: Money | null
  off_session: boolean
  /** Csak a létrehozó válaszban; utána null. */
  next_action: {
    type: 'redirect' | 'authenticate'
    /** A ventPay `/r/{token}` címe a hosztolt fizetőoldalhoz. */
    redirect_url?: string | null
    action_url?: string | null
    expires_at?: string | null
  } | null
  payment_method: MerchantPaymentMethod | null
  failure_code: 'card_declined' | 'insufficient_funds' | 'expired_card' | 'incorrect_cvc' | 'authentication_failed' | 'processing_error' | 'other' | null
  disputed: boolean
  external_ref: string | null
  created_at: string
  succeeded_at: string | null
}

/** `not_started`: a fiók létrejött, a merchant még nem kezdte el. `in_progress`: elkezdte, van esedékes követelmény. `pending_verification`: minden beadva, a szolgáltató ellenőriz. `active`: terhelhető. `restricted`: terhelés vagy kifizetés letiltva hiányzó vagy lejárt követelmény miatt. `rejected`: a szolgáltató elutasította (végleges). `disconnected`: a merchant leválasztotta a fiókját a platformról (végleges ennél a fióknál). */
export type MerchantStatus = 'not_started' | 'in_progress' | 'pending_verification' | 'active' | 'restricted' | 'rejected' | 'disconnected'

/** A ventPay saját, zárt kódlistája; a szolgáltató kódjainak leképzése az adapterben. Új kód felvétele bővítés: a fogyasztó az ismeretlen kódot `other`-ként kezelje. */
export type RequirementCode = 'business_details' | 'business_address' | 'business_tax_id' | 'business_registration' | 'representative_identity' | 'representative_identity_document' | 'representative_address' | 'representative_contact' | 'owners' | 'directors' | 'executives' | 'bank_account' | 'terms_acceptance' | 'industry' | 'website_or_description' | 'support_contact' | 'verification_document' | 'other'

/** A ventPay saját kódja arra, miért nem terhelhető vagy fizethető ki a merchant. */
export type MerchantDisabledReason = 'requirements_overdue' | 'verification_pending' | 'under_review' | 'rejected' | 'other' | null

export type BusinessCategory = 'hair_salon' | 'beauty_salon' | 'barber' | 'nail_salon' | 'massage' | 'spa' | 'fitness' | 'health_practitioner' | 'other_personal_service'

export type OnboardingComponent = 'onboarding' | 'management' | 'notifications'

export interface MerchantAddress {
  line1: string
  line2?: string | null
  city: string
  postal_code: string
  country: string
}

export interface MerchantCreate {
  /** `<app-előtag>:<opak-azonosító>`, a service client előtagjával (a `customer_ref` szabálya). Személyes adat nem lehet benne. */
  external_ref: string
  /** `sole_proprietor` = egyéni vállalkozó; a szolgáltató cégformájára az adapter képez le. */
  legal_form: 'individual' | 'sole_proprietor' | 'company' | 'non_profit'
  legal_name: string
  /** A szalon neve, ahogy a vendég látja. Kötelező — a jogi név (egyéni vállalkozónál a személy neve) nem kerül a helyére, mert a ventPay nem tárolja. */
  display_name: string
  /** Magyar adószám `12345678-1-12` alakban (magyar országnál ellenőrizve). Előtöltés, a ventPay nem tárolja. */
  tax_number?: string | null
  eu_vat_number?: string | null
  registered_address?: MerchantAddress
  /** Előtöltés; a szolgáltató felülete ellenőrzi és egészíti ki. A ventPay nem tárolja. */
  representative?: {
    first_name?: string
    last_name?: string
    email?: string
    phone?: string
  } | null
  email: string
  phone?: string | null
  url?: string | null
  business_category: BusinessCategory
  country: string
  currency: string
}

export interface Merchant {
  id: string
  external_ref: string
  display_name: string
  status: MerchantStatus
  charges_enabled: boolean
  payouts_enabled: boolean
  requirements: {
    currently_due: RequirementCode[]
    past_due: RequirementCode[]
    eventually_due: RequirementCode[]
    pending_verification: RequirementCode[]
    disabled_reason: MerchantDisabledReason
    current_deadline: string | null
  }
  country: string
  currency: string
  /** A bérlő beállítása (merchantra nem írható felül); a platformdíj-döntésig (HUMAN-QUEUE 153) 0. */
  platform_fee: {
    percent_bps: number
    fixed: Money
  }
  invoicing: MerchantInvoicing
  created_at: string
  updated_at: string
}

/** A merchant saját számlázója (V7a). A kulcsot soha nem adja vissza: csak az utolsó négy karakterét (`key_hint`, pl. `••••WXYZ`). */
export interface MerchantInvoicing {
  /** `not_checked` (V7a): az élő világban a Null driverrel futott teszt — nem kérdeztünk szolgáltatót, tehát nem igazolt. */
  status: 'not_configured' | 'configured' | 'verified' | 'not_checked' | 'failing'
  last_success_at: string | null
  last_error_code: 'invoicer_not_configured' | 'invoicer_key_invalid' | 'invoicer_agent_api_not_in_plan' | 'invoicer_rejected' | 'invoicer_unavailable' | null
  key_set_at: string | null
  /** A kulcs utolsó négy karaktere, `••••` előtaggal (V7a). Beállítás nélkül null. */
  key_hint: string | null
  last_tested_at: string | null
}

/** Miért nem lett kiállítva a merchant-számla (V7b). `invoicer_not_configured`, `invoicer_key_invalid`, `invoicer_agent_api_not_in_plan` (a merchant csomagjából hiányzik az Agent API), `invoicer_key_not_test_account` (a teszt világban csak a deklarált teszt-fiók kulcsa állít ki), `tax_profile_incomplete` (hiányzó áfa-sor vagy kötelező szöveg), `buyer_data_missing`: a merchant vagy a fogyasztó app teendője; a javítás után a bizonylat újrasorba áll. `invoicer_rejected`: a számlázó elutasította — végleges, emberi újranyitásig. `invoicer_unavailable`: a számlázó nem érhető el, a próbálkozások elfogytak. `advance_invoice_ambiguous`: több nyitott előlegszámla tartozik a foglaláshoz. */
export type MerchantInvoiceErrorCode = 'invoicer_not_configured' | 'invoicer_key_invalid' | 'invoicer_agent_api_not_in_plan' | 'invoicer_rejected' | 'invoicer_unavailable' | 'invoicer_key_not_test_account' | 'buyer_data_missing' | 'tax_profile_incomplete' | 'advance_invoice_ambiguous'

/** A merchant nevében kiállított bizonylat (V7b). A `number` a számlázó sorszáma. Vevőadat és szolgáltatói azonosító nincs benne. */
export interface MerchantFiscalDocument {
  id: string
  merchant_payment_id: string
  kind: 'advance_invoice' | 'final_invoice' | 'invoice' | 'storno' | 'correction'
  /** `pending`: kiállítás alatt vagy újrapróbálásra vár; `failed`: az `error_code` a teendő. */
  status: 'pending' | 'issued' | 'failed'
  number: string | null
  issued_at: string | null
  total: Money
  error_code: 'invoicer_not_configured' | 'invoicer_key_invalid' | 'invoicer_agent_api_not_in_plan' | 'invoicer_rejected' | 'invoicer_unavailable' | 'invoicer_key_not_test_account' | 'buyer_data_missing' | 'tax_profile_incomplete' | 'advance_invoice_ambiguous' | null
  /** Elmúlhat-e a hiba magától vagy a merchant javításával (újrasorba áll). Hiba nélkül null. */
  retryable: boolean | null
  pdf_available: boolean
}

/** Minden mező elhagyható; üres törzs = ma teljesített szolgáltatás, a foglaló a teljes ár. */
export interface MerchantFinalInvoiceCreate {
  /** A szolgáltatás (teljesítés) napja, a merchant időzónájában; nem lehet a jövőben, sem az előlegszámla teljesítési napja előtt. Elhagyva a mai nap. */
  service_date?: string | null
  /** A foglalón felüli, a ventPay-en kívül sem számlázott maradék. Ebben a verzióban csak 0 (a foglaló pénznemében); más érték `remaining-amount-not-supported`. */
  remaining_amount?: {
    amount_minor: number
    currency: string
  }
}

export interface MerchantBillingDetailsInput {
  name: string
  address: {
    /** ISO 3166-1 alpha-2. */
    country: string
    postal_code: string
    city: string
    line1: string
  }
  tax_number?: string | null
  /** Közösségi adószám, országkóddal. */
  eu_vat_number?: string | null
  email?: string | null
}

export interface MerchantTaxProfile {
  vat_status: 'subject_exempt' | 'vat_registered'
  /** A ventPay adókulcs-táblájának fajtája (`standard`, `reduced`, …) vagy a fajtán belüli kulcskód (`reduced_5`, `reduced_18` — a két magyar kedvezményes kulcs, `v1.36.0`) — nem százalék, nem kódba égetve (11. tiltás). Alanyi adómentesnél null, áfakörösnél kötelező, és a merchant országában ma hatályos sornak kell lennie. */
  default_vat_rate_code?: string | null
}

export interface OnboardingSession {
  mode: 'embedded' | 'hosted'
  components: OnboardingComponent[]
  /** Csak az első válaszban (idempotens ismétlésen null). Átlátszatlan, verziózott base64url blob: a fejléce mondja meg az SDK-nak, melyik szolgáltató komponensét töltse be, a teste a rövid életű session titkát hordozza. KIZÁRÓLAG az `@venture-co-group/sdk` bontja ki. A fogyasztó backend továbbadja, nem olvassa, NEM NAPLÓZZA és NEM TÁROLJA (hibakövetőbe sem kerülhet). `hosted` módban mindig null. */
  client_bootstrap: string | null
  /** Csak `hosted` módban, és csak az első válaszban (idempotens ismétlésen null): a ventPay saját onboarding-oldala, a saját originjén (alapból `https://onboard.ventureco.app`, nem az API hosztja). Egyszer használható, 30 percig él; bearer-jog — nem naplózandó, nem tárolandó. `embedded` módban null. */
  hosted_url: string | null
  expires_at: string
}

export interface CheckoutSession {
  id: string
  status: 'open' | 'complete' | 'expired'
  /** A gateway oldalának címe. Elavult (1.33.0) — lásd `hosted_url`; az értéke változatlan. */
  url: string | null
  expires_at: string | null
  customer_id: string
  subscription_id: string
  subscription_state: string
  billing_missing: Array<'billing_address' | 'tax_number'>
  /** A férőhelyszám (1.33.0, additív). */
  quantity: number
  /** A ventPay saját `/r/<token>` címe (1.33.0, additív), ami átirányít az `url`-re; a gateway-oldal lejáratáig él. `null` az ugyanazzal a kulccsal megismételt kérésnél, ahol az `url` is hiányzik. */
  hosted_url: string | null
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
  /** A csomag saját devizájában: HUF (egész forint) vagy EUR (cent). */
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

export interface CustomerLicence {
  /** A termék kulcsa (a ventHub katalóguskulcsa, pl. `ventdocs`). */
  app: string
  state: 'trialing' | 'active' | 'past_due'
  /** Ma mindig null: a ventPay nem tudja, hány férőhely van használatban. */
  seats_used: number | null
  seats_total: number
  /** Listaár egy hónapra, forintban, MNB-árfolyamon. */
  monthly_huf: number | null
  kind: 'paid' | 'included'
  /** Az előfizetés saját devizája. */
  currency: string
  /** Hamis: teszt világ, valódi fizetés nélkül — hozzáférést nem alapozhat meg. */
  livemode: boolean
}

/** RFC 7807 problem+json. A `detail` sosem tartalmaz adatbázis- vagy belső hibaüzenetet. */
export interface Problem {
  type: string
  title: string
  status: number
  detail?: string
  /** Csak a 422 `mandate-exceeded` mellett, amikor egy napi korlát utasított el: `daily_charges` — a mandátum napi terhelés-korlátja (`max_charges_per_day`, #161); `failed_attempts` — aznap már három elbukott vagy még folyamatban lévő kísérlet (#168). 1.28.2 óta. */
  reason?: 'daily_charges' | 'failed_attempts'
}

/** Vemoa M3.4 (2026-10-23). */
export interface Subscription {
  id: string
  /** A fogyasztó app saját hivatkozása az ügyfélre. */
  customer_ref: string | null
  plan_version_id: string
  /** A férőhelyszám (1.33.0, additív). */
  quantity: number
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

/** M7.7 (ADR 0007) — egy publikus bizonylatoldal-link. Szolgáltatói mező nincs benne. */
export interface DocumentLink {
  id: string
  invoice_id: string
  billing_document_id: string
  status: 'active' | 'expired' | 'revoked'
  /** `https://…/p/invoice/{token}` — CSAK az első válaszban; ugyanazzal a kulccsal ismételve null. Titokként kezelendő: aki birtokolja, látja a bizonylat minimális adatait és letöltheti a PDF-et. E-mailben csak a törzsbe, a tárgyba soha. */
  url: string | null
  /** A ventPay elküldte-e a linket az ügyfélnek (`notify: true`, ismert cím és bekapcsolt értesítés mellett). */
  notified: boolean
  expires_at: string
  created_at: string
}

export interface SubscriptionChangeResult {
  id: string
  plan_version_id: string
  state: string
  current_period_end: string
  proration: ProrationResult
}

/** A férőhelyváltás eredménye (1.33.0) — a `SubscriptionChangeResult` alakja, a `quantity`-vel. */
export interface SubscriptionQuantityChangeResult {
  id: string
  plan_version_id: string
  state: string
  quantity: number
  current_period_end: string
  proration: ProrationResult
}

export interface ProrationResult {
  /** Az összegek a katalógus listaárából számolnak. A kedvezmény a spec 10.3 szerint KÜLÖN dokumentumsor, nem módosított egységár — élő kupon esetén tehát ezek az összegek nem azonosak azzal, amit a vevő fizetni fog. */
  amount_basis: 'list_price_before_discounts'
  /** Ha igaz, az előfizetésre élő kedvezmény vonatkozik, és a `period_net` NEM a fizetendő összeg — a kedvezménysort a számlázási futás számolja. Szándékosan logikai érték, nem darabszám: a helyes összeg kiszámításához ma nincs végpont, és egy szám arra bátorítaná a klienst, hogy maga próbálja meg. */
  discounts_apply: boolean
  lines: ProrationLine[]
  /** A periódus teljes arányosítási nettója, nem ennek a váltásnak az ára. Egy periódusban a második váltás ezt a számot elmozdítja. Mindig ADÓ NÉLKÜLI: `inclusive` (bruttó) soroknál a sor adóját kivonjuk belőle ugyanazzal az egy kerekítéses számítással, amit a bizonylat használ (M7.4) — a sor `amount`-ja ettől még a kiírt (bruttó) ár. Ez az arányosítás SAJÁT nettója: vegyes (nettó + bruttó soros) bizonylatnál ±1 minor egységgel eltérhet a végleges bizonylat nettójától, mert a bizonylat a bruttó csoportot az összes során egyben kerekíti, a következő előre számlázott díjat is beleértve. Ugyanez igaz, ha az adódöntés VIES nélkül született (előnézet). */
  period_net: Money
  /** Additív (M7.4). Hamis, ha egy bruttó sor adója még nem dönthető el (pl. nincs számlázási cím): ekkor a `period_net` a sorok kiírt összege, nem adó nélküli érték. Nettó soroknál mindig igaz. */
  period_net_determined: boolean
  /** Additív (tulajdonosi döntés, 2026-12-26). A BRUTTÓ összeg, amit a vevő a periódus arányosítási soraiért fizet: a bizonylat nettója plusz a teljes adója, ugyanazzal a bizonylat-számítással, amit a számlázási futás használ (csoportonként egy kerekítés). Bruttó (`inclusive`) soroknál az adó a kiírt árban benne van, nettó soroknál rákerül. A kliens pénzt nem számol: ezt kell kiírni. `null`, ha az adó még nem dönthető el (pl. nincs számlázási cím) — ilyenkor a `period_total_determined` hamis. Ugyanúgy a lista árból számol, mint a `period_net`: élő kedvezménynél (`discounts_apply`) NEM a fizetendő összeg. Szándékos, hogy a `period_net`-tel vett különbsége megmutatja az alkalmazott adót a hívó saját vevőjére: ugyanezt az információt a hívó számlája is mutatja. */
  period_total?: Money | null
  /** Additív. Igaz, ha a `period_total` ki van számolva; hamis, ha az adó még nem dönthető el, és a `period_total` `null`. A `period_net_determined`-del ellentétben nettó soroknál is hamis lehet, mert a rájuk kerülő adó is eldöntetlen. */
  period_total_determined?: boolean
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
  /** Additív (M7.4). `exclusive`: az `amount` nettó, az adó rákerül. `inclusive`: az `amount` bruttó (a kiírt ár), az adó benne van. A `period_net` mindkét esetben adó nélküli. A számla mindig nettót, adót és bruttót mutat. */
  tax_behavior?: 'exclusive' | 'inclusive'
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
  /** Additív (M7.4). `inclusive` árnál az `amount` bruttó (az adót tartalmazza), `exclusive` árnál nettó. */
  tax_behavior?: 'exclusive' | 'inclusive'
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

/** M7.5 (ADR 0009) — a lemondás oka, zárt lista; bővülhet. */
export type CancellationReasonCode = 'too_expensive' | 'not_using' | 'missing_features' | 'switching_service' | 'technical_issues' | 'temporary_pause' | 'other'

/** M7.5 (ADR 0009) — egy mentőajánlat, ahogy az ügyfél látja. Pontosan az egyik `percent_off` és `amount_off` közül nem null. A kuponkód nincs benne. */
export interface SaveOffer {
  id: string
  kind: 'discount'
  /** Formázott százalék (`"20%"`), csak megjelenítésre. */
  percent_off: string | null
  amount_off: Money | null
  duration: 'once' | 'repeating' | 'forever'
  duration_in_periods: number | null
  /** Egy mondat a kérés nyelvén („20% kedvezmény a következő 3 számlázási időszakra"). */
  description: string
}

/** M7.5 (ADR 0009) — egy lemondási kérés; ok-kód, kimenet, szabad szöveg nélkül. */
export interface CancellationRequest {
  id: string
  subscription_id: string
  channel: 'api' | 'hosted' | 'admin'
  reason_code: CancellationReasonCode | null
  outcome: 'cancelled' | 'offer_accepted' | 'abandoned' | null
  save_offer_id: string | null
  created_at: string
  completed_at: string | null
}

/** M7.5 (ADR 0009, ADR 0007) — a hosztolt lemondási oldal sessionje. */
export interface CancellationSession {
  id: string
  subscription_id: string
  /** `https://…/p/cancel/{token}` — CSAK az első válaszban; ugyanazzal a kulccsal ismételve null. Titokként kezelendő: aki birtokolja, lemondhat. */
  url: string | null
  expires_at: string
}

/** M7.6 (ADR 0007) — a hosztolt kártyafrissítő link. Szolgáltatói mező nincs benne. */
export interface CardUpdateLink {
  id: string
  subscription_id: string
  customer_id: string
  status: 'active' | 'used' | 'expired' | 'revoked'
  /** `https://…/p/card/{token}` — CSAK az első válaszban; ugyanazzal a kulccsal ismételve null. Titokként kezelendő: aki birtokolja, kártyát menthet az előfizetésre. E-mailben csak a törzsbe, a tárgyba soha. */
  url: string | null
  expires_at: string
  created_at: string
}

export interface Money {
  amount_minor: number
  currency: string
  /** Lokalizált, ember által olvasható alak a kérés nyelvén (`Accept-Language`, #86 mintája) — ezres tagolással, a deviza tizedesjegyeivel és a pénznemjellel, a nyelv saját szokása szerint (`3 218 400 Ft`, `€32.00`, `32,00 €`). HUMAN-QUEUE #98 (tulajdonosi döntés, 2026-10-01): additív `/v1`-mező. KIZÁRÓLAG megjelenítésre — a kliens NEM elemezheti vissza, az alak nyelvenként és verziók között is változhat anélkül, hogy ez breaking change lenne. Az összeg igazsága változatlanul az `amount_minor` és a `currency`. A `display` nyelve NEM feltétlenül ugyanaz, mint a `Content-Language` fejlécé: a fejléc azt mondja, milyen nyelven van a VÁLASZ SZÖVEGE (hibaüzenetek, mezőleírások — csak a lefordított nyelvekre korlátozva), a `display` pedig egy szélesebb nyelvlistán negociál, mert egy szám csoportosítása nem igényel fordítást. Egy `Accept-Language: de`-vel érkező kérésen a `Content-Language` tehát `en` lehet (a német még nincs lefordítva), miközben a `display` ténylegesen németül (`.` ezres, `,` tizedes) jön. IDEMPOTENS ISMÉTLÉSEN a válasz TÖRZSE — a `display` mezővel együtt — byte-ra ugyanaz, mint az első válaszé: az ismétlés nem fut le újra, tehát a `display` az EREDETI kérés nyelvén marad akkor is, ha a második kérés más `Accept-Language`-et küldött. A `Content-Language` fejléc ettől függetlenül mindig AZ AKTUÁLIS kérés nyelvét mondja ki. A kettő emiatt egy ismétlésen eltérhet — ez nem hiba, és nem érinti az `amount_minor`/`currency` párt, amit a kliens ténylegesen felhasznál. */
  display: string
}

/** Path and query parameters of `getEntitlements`. */
export interface GetEntitlementsParams {
  /** A fogyasztó app saját hivatkozása az ügyfélre, például `ventstudio:tenant_42`. Érvénytelen UTF-8 vagy NUL bájt 422. */
  customer_ref: string
  /** Additív (2026-12-27). A termék kulcsa (például `ventwatch`): csak e termék előfizetései számítanak. Az ilyen előfizetés nélküli ügyfél 200, `access: revoked`, `status: none` — az ismeretlen ügyfél továbbra is 404. A válasz ekkor `product` és `livemode` mezőt is visz, az `etag` pedig termékenként más. Elírt termékkulcs is `revoked`-ot ad. A ventSuite-előfizető a benne foglalt app-csomagot kapja (`v1.56.0`); ha az appra saját, élő előfizetése is van, a nagyobb csomag érvényes. Termékhez kötött (fogyasztó) kliens csak a saját termékéről kérdezhet, másról 404. Kulcsforma: `^[a-z0-9_-]+$`, legfeljebb 64 karakter; más 422. Plan-engedélylistás hívó csak olyan termékről kérdezhet, amelynek van publikált planja a listáján; másról 404, az ügyféltől függetlenül. Engedélylista nélküli hívó a bérlő bármely termékéről kérdezhet. Ajánlott regisztráció: `--reader` a SAJÁT termék plan-azonosítóival (`--plan=…`). Üres érték 422. */
  product?: string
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
  /** Additív, CSAK `product` mellett. Hamis: teszt világ, valódi fizetés nélkül — hozzáférést nem alapozhat meg. */
  livemode?: boolean
  /** Additív, CSAK `product` mellett; a kérdezett termék kulcsa. */
  product?: string
  /** Additív (`v1.57.0`), CSAK `product` mellett. A válaszadó előfizetés megvett egységeinek száma (fő, oldal, domain); átalánydíjas csomagnál 1. Mindig a MOST érvényes szám: az időszak végére ütemezett csökkentés a fordulóig nem látszik. Null, ha nincs előfizetés, ha a hozzáférés `revoked`, vagy ha a csomagot gyűjtőcsomag (ventSuite) adja — annak a darabszáma nem az app férőhelyszáma. Az ügyfél egy termékre tartott több saját előfizetése nem adódik össze: csak a válaszadóé számít. Férőhelyek száma fejenkénti csomagnál: `quantity ?? features['people.max']` (ebben a sorrendben: a `people.max` ott a csomag felső határa is lehet). KIVÉTEL az átalánydíjas, többfős csomag (például ventPost `team`: `quantity` 1, `people.max` 3): ott a létszám a `features['people.max']`. A darabszám változása új `etag`-et ad; a `product` nélküli válasz nem változik tőle. A változást a `subscription.changed` esemény jelzi, NEM az `entitlement.changed`. */
  quantity?: number | null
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
  /** A hívó saját neve annak, amiért fizet — `ventsign:envelope_9f3a`. Körülvágásra kerül; a kis- és nagybetű SZÁMÍT. A `revoke:` előtag foglalt (422): azzal a ventPay a jóváírt token-rendelés visszavont tokenjeit jelöli, és így jelenik meg a `token_wallet.debited` webhookban is. Egy termékhez kötött kliens (`tokens.consume`, `--consumes`) kulcsa a termékével kezdődik (`ventstudio:…`), különben 422. */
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

/** Path and query parameters of `changeSubscriptionQuantity`. */
export interface ChangeSubscriptionQuantityParams {
  subscription: string
}

/** Request body of `changeSubscriptionQuantity`. */
export type ChangeSubscriptionQuantityRequest = {
  quantity: number
}

/** Successful response body of `changeSubscriptionQuantity`. */
export type ChangeSubscriptionQuantityResponse = {
  data: SubscriptionQuantityChangeResult
}

/** Path and query parameters of `cancelSubscription`. */
export interface CancelSubscriptionParams {
  subscription: string
}

/** Request body of `cancelSubscription`. */
export type CancelSubscriptionRequest = {
  at_period_end?: boolean
  /** M7.5 (ADR 0009), additív, opcionális: a lemondás oka egy zárt kódlistából. A lemondási kérésen marad (statisztika); a kimenő webhookba nem kerül. */
  reason_code?: CancellationReasonCode
  /** M7.5, additív, opcionális: az ügyfél saját szavai. 730 napig őrizzük, auditba, API-naplóba és webhookba nem kerül. */
  reason_text?: string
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

/** Path and query parameters of `createCancellationSession`. */
export interface CreateCancellationSessionParams {
  subscription: string
}

/** Request body of `createCancellationSession`. */
export type CreateCancellationSessionRequest = {
  /** https; az originje a bérlő visszatérési listáján kell legyen (`tenant_return_urls`), különben 422. Az oldalon „Vissza" linkként jelenik meg. */
  return_url?: string
  /** Az oldal nyelve; hiányában az `Accept-Language`. */
  locale?: 'en' | 'hu' | 'de' | 'fr' | 'it' | 'es' | 'ru'
}

/** Successful response body of `createCancellationSession`. */
export type CreateCancellationSessionResponse = {
  data: CancellationSession
}

/** Path and query parameters of `createCardUpdateLink`. */
export interface CreateCardUpdateLinkParams {
  subscription: string
}

/** Request body of `createCardUpdateLink`. */
export type CreateCardUpdateLinkRequest = {
  /** Az oldal nyelve; hiányában az `Accept-Language`. */
  locale?: 'en' | 'hu' | 'de' | 'fr' | 'it' | 'es' | 'ru'
}

/** Successful response body of `createCardUpdateLink`. */
export type CreateCardUpdateLinkResponse = {
  data: CardUpdateLink
}

/** Path and query parameters of `getSaveOffer`. */
export interface GetSaveOfferParams {
  subscription: string
}

/** Successful response body of `getSaveOffer`. */
export type GetSaveOfferResponse = {
  data: {
    subscription_id: string
    available: boolean
    offer: SaveOffer | null
  }
}

/** Path and query parameters of `acceptSaveOffer`. */
export interface AcceptSaveOfferParams {
  subscription: string
}

/** Request body of `acceptSaveOffer`. */
export type AcceptSaveOfferRequest = {
  /** A `GET …/save-offer` válaszának `offer.id`-je. */
  save_offer_id: string
  reason_code?: CancellationReasonCode
  /** Az ügyfél szavai; 730 napig, auditba és webhookba nem kerül. */
  reason_text?: string
}

/** Successful response body of `acceptSaveOffer`. */
export type AcceptSaveOfferResponse = {
  data: CancellationRequest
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

/** Path and query parameters of `createDocumentLink`. */
export interface CreateDocumentLinkParams {
  /** A kiállított bizonylat azonosítója (`GET /invoices`). */
  invoice: string
}

/** Request body of `createDocumentLink`. */
export type CreateDocumentLinkRequest = {
  /** Az oldal nyelve; hiányában az `Accept-Language`. */
  locale?: 'en' | 'hu' | 'de' | 'fr' | 'it' | 'es' | 'ru'
  /** A ventPay e-mailben is elküldi a linket az ügyfélnek. */
  notify?: boolean
}

/** Successful response body of `createDocumentLink`. */
export type CreateDocumentLinkResponse = {
  data: DocumentLink
}

/** Path and query parameters of `listCustomerLicences`. */
export interface ListCustomerLicencesParams {
  /** A hívó saját ügyfél-hivatkozása: előtag nélküli azonosító (a ventSSO-szervezet azonosítója) a hívó előtagját kapja; teljes hivatkozás (`venthub:org_1`) változatlan. */
  customer: string
}

/** Successful response body of `listCustomerLicences`. */
export type ListCustomerLicencesResponse = {
  data: CustomerLicence[]
}

/** Path and query parameters of `getCustomerSpend`. */
export interface GetCustomerSpendParams {
  /** A hívó saját ügyfél-hivatkozása: előtag nélküli azonosító (a ventSSO-szervezet azonosítója) a hívó előtagját kapja; teljes hivatkozás (`venthub:org_1`) változatlan. */
  customer: string
  months?: number
}

/** Successful response body of `getCustomerSpend`. */
export type GetCustomerSpendResponse = {
  currency: 'HUF'
  /** Az árfolyamforrás: `mnb` élesben. */
  fx_source: string
  data: {
    month: string
    /** Forint (HUF kitevő 0). */
    amount_huf: number
  }[]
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
  /** Additív (M7.4). `exclusive`: az összeg nettó, az adó rákerül. `inclusive`: az összeg bruttó — amit a vevő fizet —, az adót ebből vonjuk ki, egy kerekítéssel. A kulcs az adókulcs-táblából jön. A megjelentetett verzióval együtt megváltoztathatatlan. */
  tax_behavior?: 'exclusive' | 'inclusive'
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
  /** A férőhelyszám (1.33.0). A felső határ telepítés-beállítás. */
  quantity?: number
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
    /** A gateway oldalának címe. Elavult — lásd `hosted_url`. */
    url: string
    /** A ventPay saját, rövid életű `/r/<token>` címe (1.33.0, additív). */
    hosted_url: string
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
    currency: 'HUF' | 'EUR'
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

/** Request body of `createMerchant`. */
export type CreateMerchantRequest = MerchantCreate

/** Successful response body of `createMerchant`. */
export type CreateMerchantResponse = {
  data: Merchant
}

/** Path and query parameters of `listMerchants`. */
export interface ListMerchantsParams {
  external_ref?: string
  status?: MerchantStatus
  limit?: number
  /** Az előző oldal `meta.next_cursor` értéke. Értelmezhetetlen cursor 422. */
  cursor?: string
}

/** Successful response body of `listMerchants`. */
export type ListMerchantsResponse = {
  data: Merchant[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Path and query parameters of `getMerchant`. */
export interface GetMerchantParams {
  merchant: string
}

/** Successful response body of `getMerchant`. */
export type GetMerchantResponse = {
  data: Merchant
}

/** Path and query parameters of `updateMerchant`. */
export interface UpdateMerchantParams {
  merchant: string
}

/** Request body of `updateMerchant`. */
export type UpdateMerchantRequest = {
  display_name?: string
  email?: string
  phone?: string
  url?: string | null
}

/** Successful response body of `updateMerchant`. */
export type UpdateMerchantResponse = {
  data: Merchant
}

/** Path and query parameters of `createMerchantOnboardingSession`. */
export interface CreateMerchantOnboardingSessionParams {
  merchant: string
}

/** Request body of `createMerchantOnboardingSession`. */
export type CreateMerchantOnboardingSessionRequest = {
  mode: 'embedded' | 'hosted'
  components: OnboardingComponent[]
  /** Csak `hosted` módban, ott kötelező: ide tér vissza a merchant (https cím vagy az app deep linkje). Originje a bérlő engedélyezett listáján kell legyen. */
  return_url?: string | null
  /** A komponens nyelve; nélküle a böngészőé. */
  locale?: 'en' | 'hu' | 'de' | 'fr' | 'it' | 'es' | 'ru' | null
}

/** Successful response body of `createMerchantOnboardingSession`. */
export type CreateMerchantOnboardingSessionResponse = {
  data: OnboardingSession
}

/** Path and query parameters of `putMerchantInvoicer`. */
export interface PutMerchantInvoicerParams {
  merchant: string
}

/** Request body of `putMerchantInvoicer`. */
export type PutMerchantInvoicerRequest = {
  /** A merchant számlázó-fiókjának API-kulcsa (Számlázz.hu-nál az agent-kulcs). Csak írható. */
  api_key?: string
  settings: {
    language: 'hu' | 'en' | 'de'
    /** A számlázó küldje-e ki a saját e-mailjével a vendégnek (a ventPay nem küld). */
    send_email: boolean
    invoice_prefix?: string | null
    block_name?: string | null
  }
  tax_profile: MerchantTaxProfile
}

/** Successful response body of `putMerchantInvoicer`. */
export type PutMerchantInvoicerResponse = {
  data: MerchantInvoicing
}

/** Path and query parameters of `deleteMerchantInvoicer`. */
export interface DeleteMerchantInvoicerParams {
  merchant: string
}

/** Path and query parameters of `testMerchantInvoicer`. */
export interface TestMerchantInvoicerParams {
  merchant: string
}

/** Successful response body of `testMerchantInvoicer`. */
export type TestMerchantInvoicerResponse = {
  data: MerchantInvoicing
}

/** Request body of `createMerchantPayment`. */
export type CreateMerchantPaymentRequest = MerchantPaymentCreate

/** Successful response body of `createMerchantPayment`. */
export type CreateMerchantPaymentResponse = {
  data: MerchantPayment
}

/** Path and query parameters of `listMerchantPayments`. */
export interface ListMerchantPaymentsParams {
  merchant?: string
  external_ref?: string
  customer_ref?: string
  limit?: number
  /** Az előző oldal `meta.next_cursor` értéke. Értelmezhetetlen cursor 422. */
  cursor?: string
}

/** Successful response body of `listMerchantPayments`. */
export type ListMerchantPaymentsResponse = {
  data: MerchantPayment[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Path and query parameters of `getMerchantPayment`. */
export interface GetMerchantPaymentParams {
  payment: string
}

/** Successful response body of `getMerchantPayment`. */
export type GetMerchantPaymentResponse = {
  data: MerchantPayment
}

/** Path and query parameters of `createMerchantRefund`. */
export interface CreateMerchantRefundParams {
  payment: string
}

/** Request body of `createMerchantRefund`. */
export type CreateMerchantRefundRequest = MerchantRefundCreate

/** Successful response body of `createMerchantRefund`. */
export type CreateMerchantRefundResponse = {
  data: MerchantRefund
}

/** Path and query parameters of `listMerchantRefunds`. */
export interface ListMerchantRefundsParams {
  payment: string
}

/** Successful response body of `listMerchantRefunds`. */
export type ListMerchantRefundsResponse = {
  data: MerchantRefund[]
}

/** Path and query parameters of `listMerchantFiscalDocuments`. */
export interface ListMerchantFiscalDocumentsParams {
  payment: string
}

/** Successful response body of `listMerchantFiscalDocuments`. */
export type ListMerchantFiscalDocumentsResponse = {
  data: MerchantFiscalDocument[]
}

/** Path and query parameters of `createMerchantFinalInvoice`. */
export interface CreateMerchantFinalInvoiceParams {
  payment: string
}

/** Request body of `createMerchantFinalInvoice`. */
export type CreateMerchantFinalInvoiceRequest = MerchantFinalInvoiceCreate

/** Successful response body of `createMerchantFinalInvoice`. */
export type CreateMerchantFinalInvoiceResponse = {
  data: MerchantFiscalDocument
}

/** Path and query parameters of `getMerchantFiscalDocumentPdf`. */
export interface GetMerchantFiscalDocumentPdfParams {
  document: string
}

/** Request body of `createMerchantPaymentLink`. */
export type CreateMerchantPaymentLinkRequest = MerchantPaymentLinkCreate

/** Successful response body of `createMerchantPaymentLink`. */
export type CreateMerchantPaymentLinkResponse = {
  data: MerchantPaymentLink
}

/** Path and query parameters of `revokeMerchantPaymentLink`. */
export interface RevokeMerchantPaymentLinkParams {
  link: string
}

/** Successful response body of `revokeMerchantPaymentLink`. */
export type RevokeMerchantPaymentLinkResponse = {
  data: MerchantPaymentLink
}

/** Path and query parameters of `listMerchantCustomerPaymentMethods`. */
export interface ListMerchantCustomerPaymentMethodsParams {
  merchant: string
  /** A ventPay `customer_id`-ja (uuid). */
  customer: string
  limit?: number
  /** Az előző oldal `meta.next_cursor` értéke. Értelmezhetetlen cursor 422. */
  cursor?: string
}

/** Successful response body of `listMerchantCustomerPaymentMethods`. */
export type ListMerchantCustomerPaymentMethodsResponse = {
  data: MerchantPaymentMethod[]
  meta: {
    next_cursor: string | null
    limit: number
  }
}

/** Path and query parameters of `putMerchantCustomerBilling`. */
export interface PutMerchantCustomerBillingParams {
  merchant: string
  /** A ventPay `customer_id`-ja (uuid). */
  customer: string
}

/** Request body of `putMerchantCustomerBilling`. */
export type PutMerchantCustomerBillingRequest = MerchantBillingDetailsInput

/** Successful response body of `putMerchantCustomerBilling`. */
export type PutMerchantCustomerBillingResponse = {
  data: {
    merchant_id: string
    customer_id: string
    stored: boolean
  }
}

/** Path and query parameters of `deleteMerchantCustomerPaymentMethod`. */
export interface DeleteMerchantCustomerPaymentMethodParams {
  merchant: string
  customer: string
  payment_method: string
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
  changeSubscriptionQuantity: { method: 'PATCH', path: '/subscriptions/{subscription}' },
  cancelSubscription: { method: 'POST', path: '/subscriptions/{subscription}/cancel' },
  resumeSubscription: { method: 'POST', path: '/subscriptions/{subscription}/resume' },
  createCancellationSession: { method: 'POST', path: '/subscriptions/{subscription}/cancellation-sessions' },
  createCardUpdateLink: { method: 'POST', path: '/subscriptions/{subscription}/card-update-links' },
  getSaveOffer: { method: 'GET', path: '/subscriptions/{subscription}/save-offer' },
  acceptSaveOffer: { method: 'POST', path: '/subscriptions/{subscription}/save-offer/accept' },
  listInvoices: { method: 'GET', path: '/invoices' },
  getInvoicePdf: { method: 'GET', path: '/invoices/{invoice}/pdf' },
  createDocumentLink: { method: 'POST', path: '/invoices/{invoice}/document-links' },
  listCustomerLicences: { method: 'GET', path: '/customers/{customer}/licences' },
  getCustomerSpend: { method: 'GET', path: '/customers/{customer}/spend' },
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
  createMerchant: { method: 'POST', path: '/merchants' },
  listMerchants: { method: 'GET', path: '/merchants' },
  getMerchant: { method: 'GET', path: '/merchants/{merchant}' },
  updateMerchant: { method: 'PATCH', path: '/merchants/{merchant}' },
  createMerchantOnboardingSession: { method: 'POST', path: '/merchants/{merchant}/onboarding-sessions' },
  putMerchantInvoicer: { method: 'PUT', path: '/merchants/{merchant}/invoicer' },
  deleteMerchantInvoicer: { method: 'DELETE', path: '/merchants/{merchant}/invoicer' },
  testMerchantInvoicer: { method: 'POST', path: '/merchants/{merchant}/invoicer/test' },
  createMerchantPayment: { method: 'POST', path: '/merchant-payments' },
  listMerchantPayments: { method: 'GET', path: '/merchant-payments' },
  getMerchantPayment: { method: 'GET', path: '/merchant-payments/{payment}' },
  createMerchantRefund: { method: 'POST', path: '/merchant-payments/{payment}/refunds' },
  listMerchantRefunds: { method: 'GET', path: '/merchant-payments/{payment}/refunds' },
  listMerchantFiscalDocuments: { method: 'GET', path: '/merchant-payments/{payment}/fiscal-documents' },
  createMerchantFinalInvoice: { method: 'POST', path: '/merchant-payments/{payment}/final-invoice' },
  getMerchantFiscalDocumentPdf: { method: 'GET', path: '/merchant-fiscal-documents/{document}/pdf' },
  createMerchantPaymentLink: { method: 'POST', path: '/merchant-payment-links' },
  revokeMerchantPaymentLink: { method: 'POST', path: '/merchant-payment-links/{link}/revoke' },
  listMerchantCustomerPaymentMethods: { method: 'GET', path: '/merchants/{merchant}/customers/{customer}/payment-methods' },
  putMerchantCustomerBilling: { method: 'PUT', path: '/merchants/{merchant}/customers/{customer}/billing' },
  deleteMerchantCustomerPaymentMethod: { method: 'DELETE', path: '/merchants/{merchant}/customers/{customer}/payment-methods/{payment_method}' },
} as const

export type OperationId = keyof typeof operations
