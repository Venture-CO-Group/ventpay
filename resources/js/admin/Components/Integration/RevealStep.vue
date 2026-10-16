<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { VtButton } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

// THE ONE REVEAL (ADR 0003 §2 step 6, "Titkok"). A direct `fetch`, not
// Inertia's `router.post`: the answer carries the secret itself, so it must
// never pass through anything that could keep a copy — no Inertia page
// prop, no flash, no history entry. The CSRF token travels the same way
// Inertia's own axios instance sends it, read straight from the cookie
// Laravel's session middleware already set; nothing new to protect.
const props = defineProps<{
  setup: IntegrationSetupDetail
}>()

// Every fact the parent needs to stop treating this step as current —
// `version`, `state`, `signingKeyVersion` and `signingKeyRevealedAt` — rides
// in the SAME response as the key (PR #99 review): no `router.reload()`
// follows a successful reveal any more. A reload is a SECOND request, and
// the one moment it can go wrong (a stale asset version forcing a full
// browser reload, an expired session) is also the only moment that would
// cost the key — a page torn down for a hard navigation takes every local
// ref with it, secret included, before anyone had the chance to copy it.
const emit = defineEmits<{
  revealed: [payload: { key: string; keyVersion: number; version: number; state: string; signingKeyRevealedAt: string | null }]
}>()

const { t } = useI18n()

const busy = ref(false)
const errorCode = ref<string | null>(null)
const key = ref(crypto.randomUUID())

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)

  return match ? decodeURIComponent(match[1] ?? '') : ''
}

// The server's own problem `type` (RFC 7807), reduced to the one word the
// screen's own `integrations.reveal.errors.*` dictionary knows — an unknown
// one still reads as something (`failed`), never a raw URL on screen.
const PROBLEM_TYPE_TO_CODE: Record<string, string> = {
  'integration-setup-key-already-revealed': 'already_revealed',
  'integration-setup-version-conflict': 'version_conflict',
  'integration-setup-invalid-transition': 'invalid_transition',
  forbidden: 'forbidden',
}

const reveal = async (): Promise<void> => {
  busy.value = true
  errorCode.value = null

  try {
    const response = await fetch(`/admin/integrations/${props.setup.id}/signing-key`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
        'Idempotency-Key': key.value,
      },
      body: JSON.stringify({ expected_version: props.setup.version }),
    })

    if (response.ok) {
      const body = (await response.json()) as {
        key: string
        keyVersion: number
        version: number
        state: string
        signingKeyRevealedAt: string | null
      }
      emit('revealed', body)

      return
    }

    const problem = (await response.json().catch(() => null)) as { type?: string } | null
    const slug = (problem?.type ?? '').split('/').pop() ?? ''
    errorCode.value = PROBLEM_TYPE_TO_CODE[slug] ?? 'failed'
  } catch {
    errorCode.value = 'network'
  } finally {
    busy.value = false
    key.value = crypto.randomUUID()
  }
}

const reload = (): void => router.reload()
</script>

<template>
  <div class="ireveal">
    <h2 class="ireveal__heading">{{ t('integrations.reveal.title') }}</h2>
    <p class="ireveal__hint">{{ t('integrations.reveal.hint') }}</p>
    <p class="ireveal__warning">{{ t('integrations.reveal.onceWarning') }}</p>

    <p v-if="errorCode === 'version_conflict'" class="ireveal__conflict" role="alert">
      {{ t('integrations.versionConflict.message') }}
      <VtButton type="button" variant="ghost" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
    </p>
    <p v-else-if="errorCode" class="ireveal__error" role="alert">{{ t(`integrations.reveal.errors.${errorCode}`) }}</p>

    <VtButton type="button" :loading="busy" :disabled="busy" @click="reveal">
      {{ t('integrations.reveal.reveal') }}
    </VtButton>
  </div>
</template>

<style scoped>
.ireveal {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.ireveal__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.ireveal__hint {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.ireveal__warning {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.ireveal__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.ireveal__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
