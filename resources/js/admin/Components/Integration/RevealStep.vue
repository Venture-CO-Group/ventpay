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

const emit = defineEmits<{
  revealed: [key: string, keyVersion: number]
}>()

const { t } = useI18n()

const busy = ref(false)
const errorCode = ref<string | null>(null)
const key = ref(crypto.randomUUID())

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)

  return match ? decodeURIComponent(match[1] ?? '') : ''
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
      const body = (await response.json()) as { key: string; keyVersion: number }
      emit('revealed', body.key, body.keyVersion)
      // The canonical facts only — `state`, `version`, `signingKeyVersion`,
      // `signingKeyRevealedAt` — never the secret, which travelled in the
      // response above and nowhere else.
      router.reload({ only: ['setup'] })

      return
    }

    const problem = (await response.json().catch(() => null)) as { type?: string } | null
    const type = problem?.type ?? ''
    errorCode.value = type.includes('already-revealed')
      ? 'already_revealed'
      : type.includes('version-conflict')
        ? 'version_conflict'
        : 'failed'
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
      <VtButton type="button" variant="subtle" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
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
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.ireveal__hint {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.ireveal__warning {
  margin: 0;
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}

.ireveal__error {
  margin: 0;
  color: var(--vt-color-danger);
  font-size: var(--vt-fs-body-sm);
}

.ireveal__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}
</style>
