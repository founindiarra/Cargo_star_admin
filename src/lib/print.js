/**
 * Impression d'un document isolé.
 *
 * Imprimer la page telle quelle sortirait la barre latérale, les filtres et
 * la pagination avec le document. On recopie donc le seul fragment utile
 * dans un cadre invisible, avec sa propre feuille de style, et c'est ce
 * cadre qui part à l'imprimante.
 *
 * Aucune bibliothèque PDF n'est embarquée : « Imprimer en PDF » dans le
 * dialogue du navigateur donne le fichier. En ajouter une pour un document
 * que le navigateur sait déjà produire alourdirait le paquet sans rien
 * apporter — et il faudrait alors y refaire la mise en page, les polices et
 * les sauts de page.
 */

/** Styles communs à tous les documents imprimés. */
const BASE_CSS = `
  *{box-sizing:border-box}
  body{margin:0;font:12px/1.5 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;color:#111}
  h1{font-size:18px;margin:0 0 2px}
  h2{font-size:13px;margin:16px 0 6px}
  .muted{color:#666;font-size:11px}
  table{width:100%;border-collapse:collapse;margin-top:10px}
  th,td{text-align:left;padding:5px 4px;border-bottom:1px solid #ddd;font-size:11px}
  th{font-size:9px;text-transform:uppercase;letter-spacing:.06em;color:#555;border-bottom:1px solid #999}
  td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
  tr.total td{font-weight:700;border-top:2px solid #333;border-bottom:none}
  .lbl{font-size:9px;text-transform:uppercase;letter-spacing:.06em;color:#555}
`

/**
 * Envoie un fragment du document à l'imprimante.
 *
 * @param {object} options
 * @param {string} options.elementId  identifiant du fragment à imprimer
 * @param {string} options.title      titre de la fenêtre, repris dans le nom du PDF
 * @param {string} [options.page]     règle `@page` (format et marges)
 * @param {string} [options.css]      styles propres à ce document
 * @returns {boolean} faux si le fragment est absent — rien n'a été imprimé
 */
export function printFragment({ elementId, title, page = 'size:A4;margin:16mm', css = '' }) {
  const node = document.getElementById(elementId)
  if (!node) return false

  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  document.body.appendChild(frame)

  const doc = frame.contentDocument
  doc.open()
  doc.write(
    '<!doctype html><html><head><meta charset="utf-8">' +
      `<title>${escapeHtml(title)}</title>` +
      `<style>@page{${page}}${BASE_CSS}${css}</style>` +
      '</head><body>' +
      node.innerHTML +
      '</body></html>',
  )
  doc.close()

  frame.contentWindow.focus()
  frame.contentWindow.print()

  // Retirer le cadre tout de suite couperait l'impression sur certains
  // navigateurs : on laisse passer un tour.
  setTimeout(() => frame.remove(), 1500)
  return true
}

/** Le titre finit dans le nom du fichier PDF : il ne doit pas casser le HTML. */
function escapeHtml(value) {
  return String(value ?? '').replace(
    /[&<>"]/g,
    (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[char],
  )
}

/* ------------------------------------------------------------------ */
/*  Formats                                                            */
/* ------------------------------------------------------------------ */

/**
 * Règle `@page` d'une étiquette, à ses dimensions exactes.
 *
 * C'est LA ligne qui décide du papier. Sans elle — ou avec une taille qui
 * ne correspond pas au rouleau — le navigateur retombe sur le format par
 * défaut de l'imprimante, en général A4, et pose l'étiquette dessus : on
 * obtient une petite vignette perdue au milieu d'une grande feuille.
 *
 * Marge nulle, et c'est délibéré : la marge est portée par l'étiquette
 * elle-même, qui occupe alors toute la page. Une marge `@page` laisserait
 * une bande blanche que la découpe ne peut pas rattraper.
 *
 * Reste une limite du navigateur, qu'aucun code ne franchit : si le pilote
 * d'imprimante n'expose pas cette taille de papier, il faut la choisir —
 * ou la créer — dans le dialogue d'impression. La règle ci-dessous la
 * propose ; elle ne peut pas l'imposer.
 */
export function labelPage(widthMm, heightMm) {
  return `size:${widthMm}mm ${heightMm}mm;margin:0`
}

/** Demi-A5 (A6 paysage), le format d'origine — conservé comme défaut. */
export const LABEL_PAGE = labelPage(148, 105)

/**
 * Facture remise au client — A4.
 *
 * Marges resserrées par rapport au défaut : la facture tient sur une page,
 * et une facture qui déborde sur une deuxième page pour trois lignes de
 * total est une facture qu'on remet en deux morceaux.
 */
export const INVOICE_PAGE = 'size:A4;margin:14mm 15mm'

/**
 * Manifeste d'une expédition : paysage, marges réduites.
 *
 * Le tableau de colisage compte huit colonnes ; en portrait, la nature de
 * la marchandise se casse sur trois lignes et le document devient illisible
 * à quai, précisément là où on le lit.
 */
export const MANIFEST_PAGE = 'size:A4 landscape;margin:10mm'
