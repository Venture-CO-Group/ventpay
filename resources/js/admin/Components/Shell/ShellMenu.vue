<script setup lang="ts">
// One dropdown for the whole top bar — the navigation groups, the tenant
// switcher, the language and the avatar menu. Ported from ventSec's NavMenu
// (itself ventMail's VmDropdown), so the family behaves the same: a click
// toggles, one open at a time, Esc closes and returns focus to the button,
// ↓ opens and enters the list, ↑ ↓ Home End move, Tab out or a click outside
// closes, and a navigation closes it.
import { router } from '@inertiajs/vue3'
import { nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { openMenu } from './openMenu'

const props = defineProps<{
  id: string
  /** The button's accessible name when its content alone is not enough. */
  label?: string
  align?: 'start' | 'end'
  testid?: string
}>()

const open = ref(false)
const root = ref<HTMLElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const panelId = `menu-${props.id}-${useId()}`

watch(openMenu, (id) => {
  if (id !== props.id) open.value = false
})

function items(): HTMLElement[] {
  return panel.value
    ? Array.from(panel.value.querySelectorAll<HTMLElement>('[role^="menuitem"]:not([aria-disabled="true"])'))
    : []
}

async function show(focusFirst: boolean): Promise<void> {
  open.value = true
  openMenu.value = props.id

  if (focusFirst) {
    await nextTick()
    items()[0]?.focus()
  }
}

function close(returnFocus = false): void {
  if (!open.value) return

  open.value = false

  if (openMenu.value === props.id) openMenu.value = null

  if (returnFocus) void nextTick(() => trigger.value?.focus())
}

function onTriggerClick(event: MouseEvent): void {
  if (open.value) {
    close(true)
  } else {
    // detail === 0: a keyboard activation, which also enters the list.
    void show(event.detail === 0)
  }
}

function onTriggerKey(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    void show(true)
  } else if (event.key === 'Escape' && open.value) {
    close(true)
  }
}

function onPanelKey(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.stopPropagation()
    close(true)

    return
  }

  const list = items()
  const index = list.indexOf(document.activeElement as HTMLElement)
  const move = (to: HTMLElement | null | undefined): void => {
    event.preventDefault()
    to?.focus()
  }

  if (event.key === 'ArrowDown') move(list[Math.min(index + 1, list.length - 1)])
  else if (event.key === 'ArrowUp') move(index <= 0 ? trigger.value : list[index - 1])
  else if (event.key === 'Home') move(list[0])
  else if (event.key === 'End') move(list[list.length - 1])
}

function onFocusOut(event: FocusEvent): void {
  const next = event.relatedTarget

  if (next instanceof Node && root.value && !root.value.contains(next)) close()
}

function onDocumentPointer(event: PointerEvent): void {
  if (open.value && root.value && event.target instanceof Node && !root.value.contains(event.target)) close()
}

let stopNavigate: (() => void) | undefined

onMounted(() => {
  document.addEventListener('pointerdown', onDocumentPointer)
  stopNavigate = router.on('navigate', () => close())
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onDocumentPointer)
  stopNavigate?.()

  if (openMenu.value === props.id) openMenu.value = null
})
</script>

<template>
  <div ref="root" class="menu" :class="{ 'menu--open': open }" @focusout="onFocusOut">
    <button
      :id="`${panelId}-trigger`"
      ref="trigger"
      type="button"
      class="menu__trigger"
      aria-haspopup="menu"
      :aria-expanded="open"
      :aria-controls="open ? panelId : undefined"
      :aria-label="label"
      :data-testid="testid"
      @click="onTriggerClick"
      @keydown="onTriggerKey"
    >
      <slot name="trigger" :open="open" />
    </button>
    <div
      v-if="open"
      :id="panelId"
      ref="panel"
      class="menu__panel vt-glass"
      :class="{ 'menu__panel--end': align === 'end' }"
      role="menu"
      :aria-labelledby="`${panelId}-trigger`"
      @keydown="onPanelKey"
    >
      <slot :close="close" />
    </div>
  </div>
</template>

<style scoped>
.menu {
  position: relative;
}

.menu__trigger {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  block-size: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border: 0;
  border-radius: var(--vt-radius-md);
  background: transparent;
  color: var(--vt-text-secondary);
  font: inherit;
  text-wrap: nowrap;
  cursor: pointer;
}

.menu__trigger:hover,
.menu--open > .menu__trigger {
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
}

.menu__trigger:focus-visible {
  outline: calc(var(--vt-space-1) / 2) solid var(--vt-accent);
  outline-offset: calc(var(--vt-space-1) / 2);
}

.menu__panel {
  position: absolute;
  inset-block-start: calc(100% + var(--vt-space-2));
  inset-inline-start: 0;
  z-index: var(--vt-z-dropdown);
  min-inline-size: calc(calc(var(--vt-space-8) * 4) * 2.25);
  padding: var(--vt-space-2);
  border: thin solid var(--vt-border-strong);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
  box-shadow: var(--vt-elevation-popover);
}

.menu__panel--end {
  inset-inline-start: auto;
  inset-inline-end: 0;
}
</style>
