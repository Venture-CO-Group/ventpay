<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { VtButton, VtModal } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { newRevokeKey, outcomeOfRefusal } from '../Composables/publicLinkRevoke'
import { usePublicLinkToast } from '../Composables/usePublicLinkToast'

// Withdraws a document's public link (M7.7, ADR 0007). Mounted by the document page
// only when the server says a link is live; the page and the write are the same
// role (`finance`), so a person who sees the button may press it — the write asks again.
// Asked twice (the dialog), because a customer's link stops working at once. The success is
// announced by the page (the redirect's flash), the refusals here.
const props = defineProps<{
  documentId: string
}>()

const { t } = useI18n()
const { announce } = usePublicLinkToast()

const confirming = ref(false)
const busy = ref(false)
// ONE Idempotency-Key per intention: kept across a retry of the same click, renewed once it went through.
let key = newRevokeKey()

const revoke = (): void => {
  busy.value = true

  // A non-Inertia answer (403, 404, 409, 500) would open Inertia's raw error modal:
  // take it as a toast instead, for this request only.
  const stop = router.on('invalid', (event) => {
    event.preventDefault()
    announce(outcomeOfRefusal(event.detail.response.status))
  })

  router.post(`/admin/documents/${props.documentId}/public-link/revoke`, {}, {
    headers: { 'Idempotency-Key': key },
    preserveScroll: true,
    onSuccess: () => {
      key = newRevokeKey()
    },
    onError: () => announce(outcomeOfRefusal(422)),
    onFinish: () => {
      stop()
      busy.value = false
      confirming.value = false
    },
  })
}
</script>

<template>
  <div class="plr">
    <VtButton variant="ghost" data-testid="public-link-revoke" @click="confirming = true">{{ t('publicLink.open') }}</VtButton>

    <VtModal :open="confirming" :title="t('publicLink.confirmTitle')" @close="confirming = false">
      <p class="plr__body">{{ t('publicLink.confirmBody') }}</p>
      <div class="plr__actions">
        <VtButton variant="ghost" :disabled="busy" @click="confirming = false">{{ t('publicLink.cancel') }}</VtButton>
        <VtButton variant="danger" :loading="busy" :disabled="busy" data-testid="public-link-confirm" @click="revoke">{{ t('publicLink.confirm') }}</VtButton>
      </div>
    </VtModal>
  </div>
</template>

<style scoped>
.plr__body {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.plr__actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-3);
}
</style>
