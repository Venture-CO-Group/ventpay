// The wizard's own shapes (ADR 0003 §2) — one place, so every step component
// and both pages agree on what a setup looks like rather than each
// repeating its own slice of it.

/** `App\Modules\Integrations\Domain\SetupState`, in the server's own words. */
export type IntegrationSetupState =
  | 'draft'
  | 'named'
  | 'scoped'
  | 'client_registered'
  | 'endpoint_registered'
  | 'key_revealed'
  | 'tested'
  | 'awaiting_ventsso'
  | 'completed'
  | 'abandoned'

/** `App\Modules\Webhooks\Domain\ProbeResult`. */
export type ProbeOutcome = 'passed' | 'signature_unverified' | 'failed'

/** The row `IntegrationSetupsController::index()` lists. */
export type IntegrationSetupSummary = {
  id: string
  state: IntegrationSetupState
  appName: string | null
  customerRefPrefix: string | null
  createdAt: string
}

/** The row `IntegrationSetupController` renders — every field the stepper needs. */
export type IntegrationSetupDetail = {
  id: string
  state: IntegrationSetupState
  version: number
  appName: string | null
  customerRefPrefix: string | null
  scopes: string[]
  planAllowList: string[] | null
  serviceClientId: string | null
  webhookEndpointId: string | null
  eventNames: string[]
  signingKeyVersion: number | null
  signingKeyRevealedAt: string | null
  probeOutcome: ProbeOutcome | null
  completedAt: string | null
  abandonedAt: string | null
  createdAt: string
  // ADR 0003 §2 step 4, local/testing only — `null` everywhere else,
  // including every production deployment.
  devTokenSample: string | null
}

/** The forward sequence `SetupState::sequence()` names, `draft` excluded —
 * nothing outside the aggregate ever observes a setup in `draft`. */
export const SETUP_SEQUENCE: IntegrationSetupState[] = [
  'named',
  'scoped',
  'client_registered',
  'endpoint_registered',
  'key_revealed',
  'tested',
  'awaiting_ventsso',
  'completed',
]

export function isTerminal(state: IntegrationSetupState): boolean {
  return state === 'completed' || state === 'abandoned'
}

/**
 * The furthest step this setup's OWN DATA shows it reached — independent of
 * `state`, so an `abandoned` setup still shows how far it got rather than
 * reading as though nothing had happened yet. `Abandoned` itself is reached
 * from any non-terminal state (ADR 0003 §2), so it carries no information
 * about progress on its own.
 */
export function reachedState(setup: IntegrationSetupDetail): IntegrationSetupState {
  if (setup.completedAt !== null) return 'completed'
  if (setup.state === 'awaiting_ventsso') return 'awaiting_ventsso'
  if (setup.probeOutcome === 'passed') return 'tested'
  if (setup.signingKeyRevealedAt !== null) return 'key_revealed'
  if (setup.webhookEndpointId !== null) return 'endpoint_registered'
  if (setup.serviceClientId !== null) return 'client_registered'
  if (setup.scopes.length > 0) return 'scoped'

  return 'named'
}

/**
 * Each wizard step component is named after the STATE IT PRODUCES — the
 * `ScopesStep` is "done" once the setup is at least `scoped`, and it is the
 * ACTIONABLE one only while the setup sits exactly one short of that, at
 * `named`. The furthest-reached state is therefore always one step BEHIND
 * the step that is `current`.
 */
export type StepStatus = 'done' | 'current' | 'upcoming'

export function stepStatus(step: IntegrationSetupState, setup: IntegrationSetupDetail): StepStatus {
  const stepIndex = SETUP_SEQUENCE.indexOf(step)
  const reachedIndex = SETUP_SEQUENCE.indexOf(reachedState(setup))

  if (stepIndex <= reachedIndex) return 'done'
  if (stepIndex === reachedIndex + 1 && !isTerminal(setup.state)) return 'current'

  return 'upcoming'
}

/**
 * The one step outcome actionable right now — the component `IntegrationSetup.vue`
 * renders below the stepper — or `null` once the setup is terminal
 * (`completed`/`abandoned`), where nothing is actionable any more except, for
 * a non-terminal setup, the abandon button the page keeps separate from the
 * stepper entirely.
 */
export function activeStep(setup: IntegrationSetupDetail): IntegrationSetupState | null {
  if (isTerminal(setup.state)) return null

  const reachedIndex = SETUP_SEQUENCE.indexOf(reachedState(setup))
  const next = SETUP_SEQUENCE[reachedIndex + 1]

  return next ?? null
}
