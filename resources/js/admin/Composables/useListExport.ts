import { onBeforeUnmount, ref } from 'vue'
import { adminRequest, SignedOut } from './adminRequest'
import type { ListFilters } from './lists'

// The export of the CURRENT filtered list (U5). A small set answers with a
// signed link at once; a large one is queued and polled until its file is
// ready. The link is for this administrator and expires — the server says so,
// not this code.

type Answer = { status: 'ready'; download: string } | { status: 'queued'; id: string; poll: string }
type Poll = { status: 'queued' | 'ready' | 'failed' | 'expired'; download: string | null }

export type ExportState = 'idle' | 'working' | 'ready' | 'failed'

export function useListExport(path: string) {
  const state = ref<ExportState>('idle')
  const download = ref<string | null>(null)
  let timer: ReturnType<typeof setTimeout> | undefined

  const stop = (): void => {
    if (timer !== undefined) clearTimeout(timer)
    timer = undefined
  }

  async function poll(url: string): Promise<void> {
    try {
      const answer = await adminRequest<Poll>('GET', url)

      if (answer === null || answer.status === 'failed' || answer.status === 'expired') {
        state.value = 'failed'
        return
      }

      if (answer.status === 'ready' && answer.download !== null) {
        download.value = answer.download
        state.value = 'ready'
        return
      }

      timer = setTimeout(() => void poll(url), 2000)
    } catch (e) {
      if (e instanceof SignedOut) window.location.reload()
      else state.value = 'failed'
    }
  }

  async function start(filters: ListFilters): Promise<void> {
    stop()
    state.value = 'working'
    download.value = null

    try {
      const answer = await adminRequest<Answer>('POST', `${path}/export`, {
        body: { ...filters, format: 'csv' },
        write: true,
      })

      if (answer === null) {
        state.value = 'failed'
      } else if (answer.status === 'ready') {
        download.value = answer.download
        state.value = 'ready'
      } else {
        void poll(answer.poll)
      }
    } catch (e) {
      if (e instanceof SignedOut) window.location.reload()
      else state.value = 'failed'
    }
  }

  onBeforeUnmount(stop)

  return { state, download, start }
}
