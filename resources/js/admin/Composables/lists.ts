// The shapes the list screens share (UI v2 U5) — what `ListPageExtras` and
// `ListDrawer` send, in one place so the toolbar, the drawer and the six pages
// agree on them.

export type ListKind = 'customers' | 'subscriptions' | 'payments' | 'documents' | 'dunning' | 'tokens' | 'merchants' | 'merchant_payments'

/** The query string's own shape: key → value, already normalised by the server. */
export type ListFilters = Record<string, string>

export type SavedView = { id: string; name: string; params: ListFilters }

export type DrawerField = {
  key: string
  value: string | number | boolean | null
  as: 'text' | 'state' | 'date' | 'datetime' | 'money' | 'number' | 'bool' | 'interval'
  unit?: string
}

export type DrawerEvent = {
  id: string
  kind: string
  at: string
  state: string | null
  code: string | null
  amount: string | null
}

export type DrawerData = {
  id: string
  kind: ListKind
  fields: DrawerField[]
  timeline: DrawerEvent[]
  metadata: Record<string, string>
  metadataEditable: boolean
}

/** The props every filterable list receives beside its rows. */
export type ListExtras = {
  filters: ListFilters
  filterFields: string[]
  views: SavedView[]
  activeViewId: string | null
  open: string | null
  drawer: DrawerData | null
}

/** The query keys that are the list's own state filter, per list. */
export const STATE_KEY: Record<ListKind, string | null> = {
  customers: null,
  subscriptions: 'state',
  payments: 'state',
  documents: 'status',
  dunning: 'state',
  tokens: null,
  merchants: 'state',
  merchant_payments: null,
}
