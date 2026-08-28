import { createI18n } from 'vue-i18n'

import en from './locales/en'
import fr from './locales/fr'
import zh from './locales/zh'

export const LANGUAGES = [
  { code: 'fr', label: 'Français', flag: '🇫🇷' },
  { code: 'zh', label: '中文', flag: '🇨🇳' },
  { code: 'en', label: 'English', flag: '🇬🇧' },
]

const STORAGE_KEY = 'cargostar.lang'

function initialLocale() {
  try {
    const saved = localStorage.getItem(STORAGE_KEY)
    if (saved && LANGUAGES.some((l) => l.code === saved)) return saved
  } catch {
    // Navigation privée : on retombe simplement sur la langue du navigateur.
  }

  const browser = (navigator.language || 'fr').slice(0, 2)
  return LANGUAGES.some((l) => l.code === browser) ? browser : 'fr'
}

export const i18n = createI18n({
  legacy: false,
  globalInjection: true,
  locale: initialLocale(),
  fallbackLocale: 'fr',
  messages: { fr, zh, en },
})

/**
 * Change la langue et le met en mémoire.
 * L'attribut `lang` du document suit : c'est lui qui déclenche l'interligne
 * plus généreux appliqué au chinois dans les tableaux denses.
 */
export function setLocale(code) {
  if (!LANGUAGES.some((l) => l.code === code)) return

  i18n.global.locale.value = code
  document.documentElement.setAttribute('lang', code)

  try {
    localStorage.setItem(STORAGE_KEY, code)
  } catch {
    // Sans stockage, la langue reste valable pour la session en cours.
  }
}

// Position de départ
document.documentElement.setAttribute('lang', i18n.global.locale.value)
