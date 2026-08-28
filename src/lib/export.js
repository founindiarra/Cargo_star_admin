/**
 * Export CSV.
 *
 * Le fichier est destiné à être rouvert dans Excel, souvent sur des postes
 * francophones : on écrit donc un BOM UTF-8 (sans lui, « Dédouané » devient
 * « DÃ©douanÃ© ») et on sépare au point-virgule, séparateur attendu par
 * Excel en configuration française.
 */

function escapeCell(value) {
  const text = String(value ?? '')
  // Guillemets, séparateurs et sauts de ligne imposent d'entourer la valeur.
  if (/[";\n\r]/.test(text)) return `"${text.replace(/"/g, '""')}"`
  return text
}

/**
 * @param {Array<{key: string, label: string, format?: (row: any) => any}>} columns
 * @param {Array<object>} rows
 */
export function toCsv(columns, rows) {
  const header = columns.map((column) => escapeCell(column.label)).join(';')

  const body = rows.map((row) =>
    columns
      .map((column) => escapeCell(column.format ? column.format(row) : row[column.key]))
      .join(';'),
  )

  return [header, ...body].join('\r\n')
}

/** Déclenche le téléchargement d'un CSV. */
export function downloadCsv(filename, columns, rows) {
  const csv = toCsv(columns, rows)
  const blob = new Blob([`﻿${csv}`], { type: 'text/csv;charset=utf-8;' })

  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename.endsWith('.csv') ? filename : `${filename}.csv`

  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)

  // Libérer l'URL tout de suite couperait le téléchargement sur certains
  // navigateurs : on laisse passer un tour de boucle.
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

/** Nom de fichier horodaté, sans caractères problématiques. */
export function stampedName(prefix) {
  const now = new Date()
  const stamp = [
    now.getFullYear(),
    String(now.getMonth() + 1).padStart(2, '0'),
    String(now.getDate()).padStart(2, '0'),
  ].join('-')

  return `${prefix}-${stamp}`
}
