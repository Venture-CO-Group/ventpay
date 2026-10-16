import { onBeforeUnmount, ref } from 'vue'
import { adminRequest, SignedOut } from './adminRequest'

// The palette's search (ADR 0010): 200 ms debounce, minimum two characters,
// and a request still in flight is aborted when a newer one starts.

export type SearchResult = {
  type: 'customer' | 'payment' | 'document'
  id: string
  label: string
  sublabel: string | null
  href: string
}

type SearchResponse = { results: SearchResult[]; timedOut?: boolean }

export const SEARCH_DEBOUNCE_MS = 200
export const SEARCH_MIN_LENGTH = 2

export function useAdminSearch() {
  const results = ref<SearchResult[]>([])
  const loading = ref(false)
  const timedOut = ref(false)

  let timer: ReturnType<typeof setTimeout> | undefined
  let controller: AbortController | undefined

  function cancel(): void {
    if (timer !== undefined) clearTimeout(timer)
    controller?.abort()
    controller = undefined
  }

  function clear(): void {
    cancel()
    results.value = []
    loading.value = false
    timedOut.value = false
  }

  function query(q: string): void {
    cancel()

    if (q.trim().length < SEARCH_MIN_LENGTH) {
      clear()
      return
    }

    loading.value = true
    timer = setTimeout(() => void run(q.trim()), SEARCH_DEBOUNCE_MS)
  }

  async function run(q: string): Promise<void> {
    controller = new AbortController()
    const mine = controller

    try {
      const body = await adminRequest<SearchResponse>('POST', '/admin/search', { body: { q }, signal: mine.signal })
      if (mine.signal.aborted) return

      results.value = body?.results ?? []
      timedOut.value = body?.timedOut === true
    } catch (error) {
      if (error instanceof SignedOut) {
        window.location.reload()
        return
      }
      if (mine.signal.aborted) return

      results.value = []
    } finally {
      if (controller === mine) {
        loading.value = false
      }
    }
  }

  onBeforeUnmount(cancel)

  return { results, loading, timedOut, query, clear }
}
