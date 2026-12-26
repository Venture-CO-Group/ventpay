import type { InjectionKey, Ref } from 'vue'

// The shell owns the bell's unread count; a screen that wants to show it (the
// dashboard) injects it instead of asking the server a second time.
export const UNREAD_ALARMS: InjectionKey<Ref<number>> = Symbol('unread-alarms')
