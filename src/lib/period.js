/**
 * Plages de dates.
 *
 * Un tableau de bord qui additionne tout l'historique répond à une question
 * que personne ne pose. « Combien de colis ? » veut presque toujours dire
 * « combien cette semaine », « combien ce mois-ci » — et, au moment de la
 * clôture, « combien entre ces deux dates précises ».
 *
 * Les bornes sont **inclusives et alignées sur la journée locale** : du
 * premier instant du jour de début au dernier instant du jour de fin. Une
 * comparaison brute sur des horodatages exclurait tout ce qui a été
 * enregistré l'après-midi du dernier jour, et le total du mois serait faux
 * d'une journée sans que rien ne le signale.
 */

/** Raccourcis proposés, dans l'ordre d'affichage. */
export const PERIOD_PRESETS = ['7d', '30d', 'month', 'quarter', 'year', 'all', 'custom']

/** Valeur par défaut d'un écran : la plage, pas les bornes. */
export function defaultPeriod(preset = '30d') {
  return { preset, from: '', to: '' }
}

function startOfDay(date) {
  const copy = new Date(date)
  copy.setHours(0, 0, 0, 0)
  return copy
}

function endOfDay(date) {
  const copy = new Date(date)
  copy.setHours(23, 59, 59, 999)
  return copy
}

function daysAgo(count, now) {
  const copy = new Date(now)
  copy.setDate(copy.getDate() - (count - 1))
  return startOfDay(copy)
}

/**
 * Traduit une période en bornes exploitables.
 *
 * @param {{preset: string, from?: string, to?: string}} period
 * @param {Date} [now]
 * @returns {{from: Date|null, to: Date|null, preset: string}}
 *   `from` et `to` valent `null` quand la période ne borne pas de ce côté —
 *   « tout l'historique », ou une plage personnalisée à moitié remplie.
 */
export function resolvePeriod(period, now = new Date()) {
  const preset = period?.preset ?? 'all'

  if (preset === 'all') return { from: null, to: null, preset }

  if (preset === 'custom') {
    // Une plage à moitié saisie reste utile : « depuis le 3 » a un sens.
    const from = period.from ? startOfDay(new Date(period.from)) : null
    const to = period.to ? endOfDay(new Date(period.to)) : null

    // Bornes inversées : on les remet dans l'ordre plutôt que de rendre une
    // plage vide, qui afficherait « aucun résultat » sans expliquer pourquoi.
    if (from && to && from > to) return { from: startOfDay(to), to: endOfDay(from), preset }
    return { from, to, preset }
  }

  const to = endOfDay(now)

  if (preset === '7d') return { from: daysAgo(7, now), to, preset }
  if (preset === '30d') return { from: daysAgo(30, now), to, preset }

  if (preset === 'month') {
    return { from: startOfDay(new Date(now.getFullYear(), now.getMonth(), 1)), to, preset }
  }

  if (preset === 'quarter') {
    const firstMonth = Math.floor(now.getMonth() / 3) * 3
    return { from: startOfDay(new Date(now.getFullYear(), firstMonth, 1)), to, preset }
  }

  if (preset === 'year') {
    return { from: startOfDay(new Date(now.getFullYear(), 0, 1)), to, preset }
  }

  return { from: null, to: null, preset: 'all' }
}

/** Vrai si l'horodatage tombe dans la plage. Une valeur absente est exclue. */
export function isWithin(value, range) {
  if (!range || (!range.from && !range.to)) return true
  if (!value) return false

  const time = new Date(value).getTime()
  if (Number.isNaN(time)) return false

  if (range.from && time < range.from.getTime()) return false
  if (range.to && time > range.to.getTime()) return false
  return true
}

/**
 * Filtre une liste sur la plage.
 * `pick` dit quelle date fait foi — la création d'un colis, l'envoi d'une
 * alerte, la date d'un encaissement : ce n'est pas la même selon l'écran.
 */
export function filterByPeriod(items, range, pick) {
  if (!range || (!range.from && !range.to)) return items
  return items.filter((item) => isWithin(pick(item), range))
}

/** Bornes lisibles, pour le sous-titre d'un écran ou l'en-tête d'un export. */
export function describePeriod(range, locale = 'fr') {
  if (!range || (!range.from && !range.to)) return null

  const format = (date) =>
    new Intl.DateTimeFormat(
      { fr: 'fr-FR', en: 'en-GB', zh: 'zh-CN' }[locale] ?? 'fr-FR',
      { day: 'numeric', month: 'short', year: 'numeric' },
    ).format(date)

  if (range.from && range.to) return `${format(range.from)} — ${format(range.to)}`
  if (range.from) return `≥ ${format(range.from)}`
  return `≤ ${format(range.to)}`
}

/* ------------------------------------------------------------------ */
/*  Mémorisation                                                       */
/* ------------------------------------------------------------------ */

/**
 * La période choisie sur un écran lui reste attachée d'une visite à
 * l'autre : revenir au tableau de bord et retrouver « tout l'historique »
 * alors qu'on travaillait sur le mois oblige à refaire le geste à chaque
 * aller-retour.
 */
export function loadPeriod(key, fallback = '30d') {
  try {
    const raw = localStorage.getItem(`cargostar.period.${key}`)
    if (!raw) return defaultPeriod(fallback)

    const saved = JSON.parse(raw)
    if (!PERIOD_PRESETS.includes(saved.preset)) return defaultPeriod(fallback)
    return { preset: saved.preset, from: saved.from ?? '', to: saved.to ?? '' }
  } catch {
    // Navigation privée, stockage bloqué : la période vaut pour la session.
    return defaultPeriod(fallback)
  }
}

export function savePeriod(key, period) {
  try {
    localStorage.setItem(`cargostar.period.${key}`, JSON.stringify(period))
  } catch {
    /* sans stockage, la période reste valable pour l'onglet */
  }
}
