// The words for an alarm kind, in the viewer's language — ours, never the
// server's: the list and the realtime nudge both carry only the kind.

type Translate = (key: string) => string
type Exists = (key: string) => boolean

export function notificationText(kind: string, t: Translate, te: Exists): { title: string; body: string } {
  const key = kind.replace(/\./g, '_')
  const known = te(`notifications.kind.${key}.title`)

  return {
    title: known ? t(`notifications.kind.${key}.title`) : t('notifications.generic'),
    body: known ? t(`notifications.kind.${key}.body`) : t('notifications.genericBody'),
  }
}
