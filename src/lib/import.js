/**
 * Lecture des manifestes Excel et CSV.
 *
 * Les fichiers viennent des fournisseurs chinois et turcs : les en-têtes
 * changent d'un envoi à l'autre, parfois en chinois, parfois en anglais.
 * On reconnaît donc les colonnes par un dictionnaire d'alias, et tout ce
 * qui n'est pas reconnu reste « à définir » — jamais deviné en silence.
 *
 * Le .xlsx passe par `read-excel-file`, le .csv par l'analyseur ci-dessous.
 * SheetJS (`xlsx` sur npm) a été écarté : sa dernière version publiée sur
 * le registre traîne une pollution de prototype et un ReDoS sans correctif,
 * et c'est précisément ici qu'on ouvre des fichiers venus de l'extérieur.
 * Conséquence assumée : l'ancien format binaire .xls n'est pas lu, il faut
 * le réenregistrer en .xlsx ou en .csv.
 */

// Sous-chemin « browser » : le paquet n'expose pas de racine, et c'est
// cette variante qui lit un objet File du navigateur.
import readXlsxFile from 'read-excel-file/browser'

/** Taille maximale acceptée — au-delà, le navigateur souffre. */
export const MAX_FILE_SIZE = 5 * 1024 * 1024

/** Champs du colisage que l'on sait remplir. */
export const TARGET_FIELDS = [
  { key: 'baleNumber', labelKey: 'detail.bale', required: false },
  { key: 'natureFr', labelKey: 'detail.nature', required: true },
  { key: 'natureZh', labelKey: 'detail.natureZh', required: false },
  { key: 'quantity', labelKey: 'detail.quantity', required: true, numeric: true },
  { key: 'unit', labelKey: 'detail.unit', required: false },
  { key: 'cbm', labelKey: 'detail.cbm', required: false, numeric: true },
  { key: 'amount', labelKey: 'detail.lineAmount', required: false, numeric: true },
  { key: 'clientName', labelKey: 'detail.client', required: false },
  { key: 'clientPhone', labelKey: 'detail.phone', required: false },
]

/**
 * Alias d'en-têtes, par champ cible.
 * Comparés après normalisation (minuscules, sans accents ni ponctuation),
 * ce qui absorbe « N° balle », « No. Bale » et « n balle ».
 */
const ALIASES = {
  baleNumber: ['balle', 'nballe', 'lot', 'nlot', 'bale', 'balenumber', 'batch', 'baleno', '包号', '批次'],
  natureFr: [
    'nature',
    'naturedelamarchandise',
    'marchandise',
    'designation',
    'description',
    'produit',
    'goods',
    'commodity',
    'item',
    '品名',
    '货物名称',
  ],
  natureZh: ['naturezh', 'chinois', 'designationzh', 'zh', 'chinese', '中文品名', '中文'],
  quantity: ['quantite', 'qte', 'quantity', 'qty', 'nombre', 'pcs', '数量'],
  unit: ['unite', 'unit', 'uom', 'conditionnement', '单位'],
  cbm: ['cbm', 'volume', 'volumetotal', 'm3', 'cubage', 'volumecbm', '体积', '立方'],
  amount: ['montant', 'amount', 'prix', 'valeur', 'total', 'price', 'value', '金额', '价格'],
  clientName: ['client', 'clientname', 'destinataire', 'consignee', 'customer', 'nomclient', '客户', '收货人'],
  clientPhone: ['telephone', 'tel', 'phone', 'contact', 'mobile', 'numero', '电话', '手机'],
}

/** Minuscules, sans accents, sans ponctuation ni espaces. */
function normalizeHeader(value) {
  return String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9\u4e00-\u9fff]/g, '')
}

/* ------------------------------------------------------------------ */
/*  CSV                                                                */
/* ------------------------------------------------------------------ */

/**
 * Détecte le séparateur en comptant les occurrences hors guillemets sur
 * la première ligne. Les exports français sortent en point-virgule, les
 * anglophones en virgule, et certains outils en tabulation.
 */
function detectDelimiter(firstLine) {
  const candidates = [';', ',', '\t', '|']
  let best = ';'
  let bestCount = -1

  for (const candidate of candidates) {
    let count = 0
    let inQuotes = false

    for (let i = 0; i < firstLine.length; i += 1) {
      const char = firstLine[i]
      if (char === '"') inQuotes = !inQuotes
      else if (char === candidate && !inQuotes) count += 1
    }

    if (count > bestCount) {
      bestCount = count
      best = candidate
    }
  }

  return best
}

/**
 * Analyseur CSV conforme au RFC 4180 : guillemets, guillemets doublés,
 * séparateurs et sauts de ligne à l'intérieur d'un champ.
 * @returns {string[][]}
 */
function parseCsv(text, delimiter) {
  const rows = []
  let row = []
  let field = ''
  let inQuotes = false

  // Le BOM d'Excel se glisse en tête et collerait au premier en-tête.
  const source = text.charCodeAt(0) === 0xfeff ? text.slice(1) : text

  for (let i = 0; i < source.length; i += 1) {
    const char = source[i]

    if (inQuotes) {
      if (char === '"') {
        if (source[i + 1] === '"') {
          field += '"'
          i += 1
        } else {
          inQuotes = false
        }
      } else {
        field += char
      }
      continue
    }

    if (char === '"') {
      inQuotes = true
    } else if (char === delimiter) {
      row.push(field)
      field = ''
    } else if (char === '\n' || char === '\r') {
      // \r\n compte pour une seule fin de ligne
      if (char === '\r' && source[i + 1] === '\n') i += 1
      row.push(field)
      rows.push(row)
      row = []
      field = ''
    } else {
      field += char
    }
  }

  if (field !== '' || row.length) {
    row.push(field)
    rows.push(row)
  }

  return rows.filter((line) => line.some((cell) => String(cell).trim() !== ''))
}

/* ------------------------------------------------------------------ */
/*  Lecture                                                            */
/* ------------------------------------------------------------------ */

/** Transforme une matrice [en-têtes, ...lignes] en objets. */
function toObjects(matrix) {
  if (matrix.length < 2) throw new Error('EMPTY')

  const headers = matrix[0]
    .map((header) => String(header ?? '').trim())
    .map((header, index) => header || `Colonne ${index + 1}`)

  const rows = matrix.slice(1).map((line) => {
    const row = {}
    headers.forEach((header, index) => {
      const cell = line[index]
      row[header] = cell === null || cell === undefined ? '' : String(cell)
    })
    return row
  })

  return { headers, rows }
}

/**
 * Lit un fichier et renvoie { headers, rows }.
 * Les lignes sont des objets indexés par en-tête d'origine.
 */
export async function readSpreadsheet(file) {
  if (file.size > MAX_FILE_SIZE) throw new Error('TOO_BIG')

  const name = file.name.toLowerCase()

  if (name.endsWith('.csv') || name.endsWith('.txt') || file.type === 'text/csv') {
    const text = await file.text()
    const firstLine = text.split(/\r?\n/, 1)[0] ?? ''
    const matrix = parseCsv(text, detectDelimiter(firstLine))
    return toObjects(matrix)
  }

  if (name.endsWith('.xls')) {
    // Format binaire hérité : non lu, et le dire vaut mieux que renvoyer
    // un tableau vide sans explication.
    throw new Error('OLD_XLS')
  }

  const matrix = await readXlsxFile(file)
  return toObjects(matrix)
}

/**
 * Devine la correspondance colonne → champ.
 * Renvoie un objet { en-tête du fichier : champ cible ou '' }.
 */
export function guessMapping(headers) {
  const mapping = {}
  const taken = new Set()

  for (const header of headers) {
    const normalized = normalizeHeader(header)
    let matched = ''

    for (const [field, aliases] of Object.entries(ALIASES)) {
      if (taken.has(field)) continue

      // Correspondance exacte d'abord, puis « contient » : « volume total
      // (CBM) » doit tomber sur cbm sans prendre le pas sur une colonne
      // nommée exactement « CBM ».
      if (aliases.includes(normalized)) {
        matched = field
        break
      }
      if (!matched && aliases.some((alias) => normalized.includes(alias))) {
        matched = field
      }
    }

    if (matched) taken.add(matched)
    mapping[header] = matched
  }

  return mapping
}

/** Convertit « 1 234,56 » ou « 1,234.56 » en nombre. */
function toNumber(value) {
  if (typeof value === 'number') return value

  const text = String(value ?? '').trim()
  if (!text) return 0

  // On retire les espaces (y compris insécables) puis on tranche entre
  // séparateur décimal virgule et point selon la dernière ponctuation.
  const cleaned = text.replace(/[\s ']/g, '')
  const lastComma = cleaned.lastIndexOf(',')
  const lastDot = cleaned.lastIndexOf('.')

  const normalized =
    lastComma > lastDot
      ? cleaned.replace(/\./g, '').replace(',', '.')
      : cleaned.replace(/,/g, '')

  const parsed = Number.parseFloat(normalized.replace(/[^0-9.-]/g, ''))
  return Number.isFinite(parsed) ? parsed : 0
}

const KNOWN_UNITS = ['CTN', 'PCS', 'PKG', 'BOX']

function toUnit(value) {
  const text = String(value ?? '')
    .trim()
    .toUpperCase()
  return KNOWN_UNITS.includes(text) ? text : 'CTN'
}

/**
 * Applique la correspondance et sépare le bon grain de l'ivraie.
 *
 * Une ligne sans nature ni quantité exploitable n'est pas importable :
 * elle est écartée avec son motif, et le motif est montré à l'écran.
 */
export function buildLines(rows, mapping) {
  const fieldsByHeader = Object.entries(mapping).filter(([, field]) => field)

  const valid = []
  const invalid = []

  rows.forEach((row, index) => {
    const line = {}

    for (const [header, field] of fieldsByHeader) {
      const raw = row[header]

      if (field === 'quantity' || field === 'cbm' || field === 'amount') {
        line[field] = toNumber(raw)
      } else if (field === 'unit') {
        line[field] = toUnit(raw)
      } else {
        line[field] = String(raw ?? '').trim()
      }
    }

    const reasons = []
    if (!line.natureFr && !line.natureZh) reasons.push('nature')
    if (!line.quantity || line.quantity <= 0) reasons.push('quantity')

    // +2 : l'en-tête occupe la ligne 1, et les tableurs comptent à partir de 1.
    if (reasons.length) invalid.push({ row: index + 2, reasons, raw: row })
    else valid.push(line)
  })

  return { valid, invalid }
}

/** Colonnes du modèle proposé au téléchargement. */
export const TEMPLATE_COLUMNS = [
  { key: 'baleNumber', label: 'N° balle' },
  { key: 'natureFr', label: 'Nature de la marchandise' },
  { key: 'natureZh', label: '中文品名' },
  { key: 'quantity', label: 'Quantité' },
  { key: 'unit', label: 'Unité' },
  { key: 'cbm', label: 'Volume (CBM)' },
  { key: 'amount', label: 'Montant' },
  { key: 'clientName', label: 'Client' },
  { key: 'clientPhone', label: 'Téléphone' },
]

export const TEMPLATE_ROWS = [
  {
    baleNumber: 'B001',
    natureFr: 'Textile — prêt-à-porter',
    natureZh: '纺织品 — 成衣',
    quantity: 120,
    unit: 'CTN',
    cbm: 4.5,
    amount: 620,
    clientName: 'Kouassi Distribution',
    clientPhone: '+225 07 08 44 21',
  },
  {
    baleNumber: 'B002',
    natureFr: 'Chaussures',
    natureZh: '鞋类',
    quantity: 80,
    unit: 'BOX',
    cbm: 2.8,
    amount: 410,
    clientName: 'Traoré & Fils',
    clientPhone: '+223 76 55 12 08',
  },
]
