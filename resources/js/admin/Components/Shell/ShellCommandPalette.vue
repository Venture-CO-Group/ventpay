<script setup lang="ts">
// Cmd/Ctrl+K (ADR 0010). "Go to" and "Actions" come from the server, already
// cut by role (`shell.palette`); this component only translates their keys.
// "Results" come from POST /admin/search. Enter on a result opens its screen.
import { router } from '@inertiajs/vue3'
import { VtCommandPalette, type VtCommandGroup, type VtCommandItem } from '@venture-co-group/ui'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAdminSearch } from '../../Composables/useAdminSearch'

type Palette = { go: { key: string; href: string }[]; actions: { key: string }[] }

const props = defineProps<{
  open: boolean
  palette: Palette
  mode: 'live' | 'test'
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  action: [key: string]
}>()

const { t } = useI18n()
const { results, loading, timedOut, query: search, clear } = useAdminSearch()
const typed = ref('')

watch(
  () => props.open,
  (open) => {
    if (!open) {
      typed.value = ''
      clear()
    }
  },
)

function onQuery(q: string): void {
  typed.value = q
  search(q)
}

const matches = (label: string): boolean => label.toLowerCase().includes(typed.value.trim().toLowerCase())

const groups = computed<VtCommandGroup[]>(() => {
  const go: VtCommandItem[] = props.palette.go
    .map((entry) => ({ id: `go:${entry.href}`, label: t(`nav.${entry.key}`), description: t(`shell.desc.${entry.key}`) }))
    .filter((item) => matches(item.label))

  const world = t(`shell.mode.${props.mode === 'test' ? 'live' : 'test'}`)
  const actions: VtCommandItem[] = props.palette.actions
    .map((entry) => ({ id: `action:${entry.key}`, label: t(`palette.action.${entry.key}`, { world }) }))
    .filter((item) => matches(item.label))

  const found: VtCommandGroup[] = (['customer', 'payment', 'document'] as const)
    .map((type) => ({
      key: type,
      label: t(`palette.group.${type}`),
      items: results.value
        .filter((hit) => hit.type === type)
        .map((hit) => ({ id: `hit:${hit.href}`, label: hit.label, description: hit.sublabel ?? undefined })),
    }))
    .filter((group) => group.items.length > 0)

  return [
    ...found,
    ...(go.length > 0 ? [{ key: 'go', label: t('palette.group.go'), items: go }] : []),
    ...(actions.length > 0 ? [{ key: 'actions', label: t('palette.group.actions'), items: actions }] : []),
  ]
})

const title = computed(() => `${t('palette.title')} · ${t(props.mode === 'test' ? 'palette.testMode' : 'palette.liveMode')}`)
const emptyText = computed(() => (timedOut.value ? t('palette.timedOut') : t('palette.empty')))

function onSelect(item: VtCommandItem): void {
  emit('update:open', false)

  const [kind, ...rest] = item.id.split(':')
  const value = rest.join(':')

  if (kind === 'action') emit('action', value)
  else router.visit(value)
}
</script>

<template>
  <VtCommandPalette
    :open="open"
    :groups="groups"
    :loading="loading"
    :title="title"
    :placeholder="t('palette.placeholder')"
    :empty-text="emptyText"
    :loading-text="t('palette.loading')"
    @update:open="emit('update:open', $event)"
    @query="onQuery"
    @select="onSelect"
  />
</template>
