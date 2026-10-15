/**
 * An ISO-8601 instant as the viewer's own date and time. Display only: every
 * amount on these screens is formatted by the server, and nothing here parses
 * or adds money.
 */
export function formatInstant(iso: string, locale: string): string {
  const date = new Date(iso)

  if (Number.isNaN(date.getTime())) {
    return iso
  }

  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(date)
}
