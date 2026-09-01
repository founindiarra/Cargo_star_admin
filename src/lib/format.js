/**
 * Mise en forme des nombres, dates et volumes.
 * Tout passe par Intl : les séparateurs suivent la langue de l'interface.
 */

const LOCALE_TAG = { fr: 'fr-FR', en: 'en-GB', zh: 'zh-CN' }

/**
 * La devise du produit : le franc CFA.
 *
 * CARGO STAR encaisse à Abidjan, en francs. Le code par défaut vivait ici en
 * dollars parce que le barème d'origine y était libellé ; le laisser voudrait
 * dire qu'un montant dont la devise n'est pas transmise s'afficherait en
 * dollars sans que rien ne le signale — soit une facture fausse d'un facteur
 * six cents.
 *
 * Le XOF ne s'écrit pas avec des centimes : un franc est la plus petite
 * unité. `formatMoney` n'en met donc aucun par défaut.
 */
export const DEFAULT_CURRENCY = 'XOF'

function tag(locale) {
  return LOCALE_TAG[locale] ?? 'fr-FR'
}

/** Nombre entier, séparateurs de milliers. */
export function formatNumber(value, locale = 'fr', digits = 0) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '—'
  return new Intl.NumberFormat(tag(locale), {
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(Number(value))
}

/**
 * Montant avec devise.
 *
 * Les totaux s'écrivent sans décimales — personne ne discute les centimes sur
 * une facture de conteneur, et le franc CFA n'en a pas. `digits` sert aux
 * tarifs unitaires libellés dans une devise qui, elle, en a : 12,50 $ au kilo
 * arrondi à 13 $ ne correspondrait plus à ce que l'agent a saisi.
 *
 * Une devise nulle ou vide retombe sur le franc CFA plutôt que de faire
 * échouer `Intl` : un colis dont la devise manque doit s'afficher, quitte à
 * afficher la devise de la maison.
 */
export function formatMoney(value, locale = 'fr', currency = DEFAULT_CURRENCY, digits = 0) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '—'
  return new Intl.NumberFormat(tag(locale), {
    style: 'currency',
    currency: currency || DEFAULT_CURRENCY,
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(Number(value))
}

/** Tarif unitaire : décimales conservées seulement si le tarif en a. */
export function formatRate(value, locale = 'fr', currency = DEFAULT_CURRENCY) {
  return formatMoney(value, locale, currency, Number.isInteger(Number(value)) ? 0 : 2)
}

/** Volume en mètres cubes — l'unité de facturation du groupage. */
export function formatCbm(value, locale = 'fr') {
  if (value === null || value === undefined) return '—'
  return `${formatNumber(value, locale, 2)} m³`
}

/** Date courte : 22 août 2026. */
export function formatDate(value, locale = 'fr') {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return new Intl.DateTimeFormat(tag(locale), {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  }).format(date)
}

/** Date et heure, pour les journaux d'événements. */
export function formatDateTime(value, locale = 'fr') {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return new Intl.DateTimeFormat(tag(locale), {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date)
}

/**
 * Écart en jours par rapport à aujourd'hui.
 * Négatif = dans le passé (retard), positif = à venir.
 */
export function daysFromNow(value, now = new Date()) {
  if (!value) return null
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return null
  return Math.round((date - now) / 86400000)
}

/** « dans 3 jours », « il y a 2 jours ». */
export function formatRelativeDays(value, locale = 'fr', now = new Date()) {
  const days = daysFromNow(value, now)
  if (days === null) return '—'
  return new Intl.RelativeTimeFormat(tag(locale), { numeric: 'auto' }).format(days, 'day')
}

/** Recherche insensible aux accents, à la casse et aux espaces. */
export function normalize(value) {
  return String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toUpperCase()
    .replace(/\s+/g, '')
}

/** Somme d'un champ numérique sur une liste. */
export function sumBy(items, key) {
  return items.reduce((total, item) => total + (Number(item[key]) || 0), 0)
}
