import type { FormDataConvertible } from '@inertiajs/core'
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

// Shared across every step of the integration wizard (ADR 0003 §2): one
// Idempotency-Key per intention, kept across a retry of the same submission
// and renewed only once the write actually went through — the same rule
// `Connectors.vue` and `DunningProcess.vue` already follow by hand, pulled
// into one place because the wizard has six of these forms, not one or two.
//
// `expected_version` conflicts get their OWN signal (`versionConflict`)
// rather than a generic error string: the task is "reload and look at
// what is actually there now", not "fix a field and resubmit".

export type WizardStepErrors = Partial<Record<string, string>>

export function useWizardStep(bag: string) {
  const page = usePage()
  const errors = computed<WizardStepErrors>(
    () => (page.props.errors as Record<string, WizardStepErrors> | undefined)?.[bag] ?? {},
  )
  // `IntegrationSetupStepsController::attempt()` reports every domain
  // refusal under the `wizard` field of the step's own error bag, as a code
  // the screen — not the server — turns into words.
  const code = computed<string | null>(() => errors.value.wizard ?? null)
  const versionConflict = computed(() => code.value === 'version_conflict')

  const busy = ref(false)
  const key = ref(crypto.randomUUID())
  const renewKey = (): void => {
    key.value = crypto.randomUUID()
  }

  const submit = (path: string, data: Record<string, FormDataConvertible>, onSuccess?: () => void): void => {
    busy.value = true
    router.post(path, data, {
      headers: { 'Idempotency-Key': key.value },
      errorBag: bag,
      preserveScroll: true,
      onSuccess: () => {
        // Inertia resolves `onSuccess` for a redirect carrying errors too —
        // only a write that truly went through may renew the key or reset
        // the form (the same guard `DunningProcess.vue` already applies).
        if (Object.keys(errors.value).length > 0) {
          return
        }

        renewKey()
        onSuccess?.()
      },
      onFinish: () => {
        busy.value = false
      },
    })
  }

  // A stale `expected_version`: reload the page rather than resubmit blind.
  // `router.reload()` keeps the same URL and asks the server for this
  // setup's CURRENT state, the one thing a version conflict actually means
  // is missing from the screen.
  const reload = (): void => {
    router.reload({ onFinish: () => renewKey() })
  }

  return { errors, code, versionConflict, busy, key, submit, reload, renewKey }
}
