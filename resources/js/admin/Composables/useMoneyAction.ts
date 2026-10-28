import { router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

// One admin money action (refund, credit, restore): ONE Idempotency-Key per
// intention, kept across a retry of the same submission and renewed only after
// the write went through — a double click or a retried request is one write.
// A refusal (limit, step-up, ceiling) wrote nothing and the server gave the key
// back, so the same key is sent again once the cause is gone.
//
// The answer comes back as a code in the form's own error bag (`action`), which
// the dialog translates. No money is computed here: the figures come from the
// backend, formatted.

export type MoneyBag = Partial<Record<'action' | 'amount' | 'reason_code' | 'reason' | 'tenant_offboarded' | 'step_up_url', string>>

export function useMoneyAction(endpoint: () => string, bag: string) {
  const page = usePage()
  const key = ref(crypto.randomUUID())
  const busy = ref(false)
  const errors = computed<MoneyBag>(() => ((page.props.errors ?? {}) as Record<string, MoneyBag>)[bag] ?? {})

  const submit = (data: Record<string, string | number>, onDone: () => void): void => {
    busy.value = true
    router.post(endpoint(), data, {
      headers: { 'Idempotency-Key': key.value },
      errorBag: bag,
      preserveScroll: true,
      onSuccess: () => {
        if (Object.keys(errors.value).length > 0) return
        key.value = crypto.randomUUID()
        onDone()
      },
      onFinish: () => {
        busy.value = false
      },
    })
  }

  return { busy, errors, submit }
}
