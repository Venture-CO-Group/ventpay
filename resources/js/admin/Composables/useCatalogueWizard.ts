import { useI18n } from 'vue-i18n'

// Shared by the three catalogue wizards (UI v2, U7).
//
// The backend answers a refusal with a CODE (`duplicate`, `not_publishable`,
// `invalid_amount`, ...) in a field's error — never a sentence — and the words
// are the screen's. Laravel's own rule messages ("The name field is required.")
// are English text the server wrote, so anything that is not a known code
// reads as the generic "check this field": no copy leaks around the i18n layer.

export function useCatalogueWizard() {
  const { t, te } = useI18n()

  const errorText = (message: string | undefined): string | undefined => {
    if (!message) {
      return undefined
    }

    return te(`catalogWizard.errors.${message}`)
      ? t(`catalogWizard.errors.${message}`)
      : t('catalogWizard.errors.field')
  }

  return { errorText }
}
