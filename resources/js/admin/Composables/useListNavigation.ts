import { router } from '@inertiajs/vue3'
import type { VtFilter } from '@venture-co-group/ui'
import { STATE_KEY, type ListFilters, type ListKind, type SavedView } from './lists'

// The URL is the list's state (U5): filters, the open drawer, a saved view's
// parameters. Every move below is an Inertia visit to a URL — shareable, with
// Back working — and never local state that the address bar does not know.

const OPERATOR = 'is'

export function filtersToBar(filters: ListFilters, kind: ListKind): VtFilter[] {
  const stateKey = STATE_KEY[kind]

  return Object.entries(filters)
    .filter(([key]) => key !== stateKey)
    .map(([field, value]) => ({ field, operator: OPERATOR, value }))
}

export function barToFilters(bar: VtFilter[], kind: ListKind, current: ListFilters): ListFilters {
  const stateKey = STATE_KEY[kind]
  const next: ListFilters = stateKey !== null && current[stateKey] ? { [stateKey]: current[stateKey] } : {}

  for (const filter of bar) {
    // A later chip for the same field wins; an empty value is no filter.
    if (filter.value.trim() !== '') next[filter.field] = filter.value.trim()
  }

  return next
}

function reopen(path: string, id: string | null): void {
  const params = new URLSearchParams(window.location.search)

  if (id === null) params.delete('open')
  else params.set('open', id)

  router.get(path, Object.fromEntries(params), { only: ['drawer', 'open'], preserveState: true, preserveScroll: true })
}

export function useListNavigation(path: string, kind: ListKind) {
  const visit = (params: ListFilters, extra: { open?: string } = {}): void => {
    router.get(path, { ...params, ...extra }, { preserveScroll: true })
  }

  return {
    /** New filters: a fresh list (the old cursor means nothing under them). */
    applyFilters: (filters: ListFilters): void => visit(filters),

    selectView: (view: SavedView): void => visit(view.params),

    /**
     * A row opens its drawer: a partial reload, so only the drawer is asked
     * for. The rest of the address (filters, cursor, limit) is kept as it is.
     */
    open: (id: string): void => reopen(path, id),

    close: (): void => reopen(path, null),

    kind,
  }
}

/** Writes carry an Idempotency-Key; a retry of the same click is the same key. */
export const writeHeaders = (): Record<string, string> => ({ 'Idempotency-Key': crypto.randomUUID() })

/** A link inside the same list: the current filters, with `patch` laid over them. */
export function listHref(path: string, filters: ListFilters, patch: Record<string, string | null> = {}): string {
  const params = new URLSearchParams()
  const merged: Record<string, string | null> = { ...filters, ...patch }

  for (const [key, value] of Object.entries(merged)) {
    if (value !== null && value !== '') params.set(key, value)
  }

  const query = params.toString()
  return query === '' ? path : `${path}?${query}`
}
