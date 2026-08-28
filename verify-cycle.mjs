/**
 * Cycle complet d'un compte, piloté depuis le Dashboard.
 *
 * Chaque geste est fait dans le navigateur, puis vérifié **directement dans
 * MySQL** — pas via l'API qui vient de l'écrire. C'est la seule façon de
 * répondre à la question posée : « ce que le Dashboard affiche correspond-il
 * vraiment à ce que contient la base ? »
 *
 *   Dashboard Web (Vue 3)  →  api-cargo/api_web  →  MySQL
 *                                                    ↑
 *                                          contrôlé ici, en direct
 *
 *   node verify-cycle.mjs
 */
import { chromium } from 'playwright'
import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'

const FRONT = process.env.FRONT ?? 'http://127.0.0.1:4180'
const SOCKET = process.env.MYSQL_SOCKET ?? '/tmp/mysqlrun/mysql.sock'
const SCHEMA = process.env.MYSQL_DB ?? 'capbvkkqah_cargo_star'
const SHOTS = '/home/claude/shots'
mkdirSync(SHOTS, { recursive: true })

const results = []
const consoleErrors = []

function check(label, ok, detail = '') {
  results.push({ label, ok: Boolean(ok) })
  console.log(`${ok ? '  ok  ' : ' ÉCHEC'} ${label}${detail ? ` — ${detail}` : ''}`)
}

/** Interrogation directe de MySQL, sans passer par l'API. */
function sql(query) {
  const out = execFileSync(
    'mysql',
    [`--socket=${SOCKET}`, '-uroot', '-N', '-B', SCHEMA, '-e', query],
    { encoding: 'utf8' },
  ).trim()
  return out ? out.split('\n').map((line) => line.split('\t')) : []
}

/** La ligne brute du compte, telle que la base la conserve. */
function rowOf(email) {
  const [row] = sql(
    `SELECT id, nom, prenom, role, agence, statut, password_hash, ville
       FROM cargo_users WHERE email = ${quote(email)}`,
  )
  if (!row) return null
  const [id, nom, prenom, role, agence, statut, hash, ville] = row
  return { id, nom, prenom, role, agence, statut, hash, ville }
}

function quote(value) {
  return `'${String(value).replace(/'/g, "''")}'`
}

const browser = await chromium.launch({ executablePath: '/opt/pw-browsers/chromium' })
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })

page.on(
  'console',
  (m) =>
    m.type() === 'error' &&
    !/Failed to load resource|ERR_FAILED|ERR_ABORTED/.test(m.text()) &&
    consoleErrors.push(m.text()),
)

const shot = (name) => page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true })

/* ── Session administrateur ─────────────────────────────────────────────── */

await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
await page.evaluate(() => {
  localStorage.clear()
  localStorage.setItem('cargostar.lang', 'fr')
})
await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
await page.fill('#email', 'admin@cargo-star.com')
await page.fill('#password', 'Admin@2026')
await page.click('button[type=submit]')
await page.waitForURL(`${FRONT}/`, { timeout: 10000 })

await page.goto(`${FRONT}/utilisateurs`, { waitUntil: 'networkidle' })
await page.waitForTimeout(900)

const stamp = String(Date.now()).slice(-5) // chiffres seuls : le téléphone est validé
const email = `cycle.${stamp}@cargostar.com`
const modal = page.locator('[role=dialog]')

/* ══════════════════════ 1. Création depuis le Dashboard ═════════════════ */
console.log('\n— Création —')

// Un filtre est posé AVANT la création, sur une agence différente de celle
// du compte à créer : c'est exactement la situation qui faisait croire que
// la création avait échoué.
const agencySelect = page.locator('.card select').nth(1)
await agencySelect.selectOption('dakar')
await page.waitForTimeout(900)

await page.getByRole('button', { name: /Ajouter un utilisateur/ }).click()
await page.waitForTimeout(600)

await modal.locator('input').nth(0).fill('ZOUMANA')
await modal.locator('input').nth(1).fill('Cycle')
await page.waitForTimeout(300)
await modal.locator('input').nth(4).fill(`p.cycle${stamp}`)
await modal.locator('input[type=email]').first().fill(email)
await modal.locator('input').nth(3).fill(`+2250700${stamp}`)
await modal.locator('input[type=password]').nth(0).fill('Cargo2026')
await modal.locator('input[type=password]').nth(1).fill('Cargo2026')

// Agence Abidjan, alors que la liste est filtrée sur Dakar.
const formAgency = modal.locator('select').nth(1)
await formAgency.selectOption('abidjan')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(2200)

const created = rowOf(email)
check('le compte est écrit dans MySQL', Boolean(created), created ? `id ${created.id}` : '—')
check(
  'le mot de passe est haché, jamais en clair',
  Boolean(created?.hash) && created.hash.startsWith('$2y$') && !created.hash.includes('Cargo2026'),
  created?.hash?.slice(0, 7),
)
check('rôle enregistré', created?.role === 'agent', created?.role)
check('agence enregistrée', created?.agence === 'abidjan', created?.agence)

// Le point du défaut signalé : le compte doit être visible tout de suite,
// même si un filtre l'excluait au moment de la création.
const visibleNow = (await page.locator('tbody tr').allInnerTexts()).join(' ').includes(email)
check('le compte créé apparaît immédiatement dans la liste', visibleNow)
check(
  'l’écran explique pourquoi le compte n’était pas visible',
  (await page.locator('body').innerText()).includes('Les filtres actifs le masquaient'),
)
await shot('c01-creation-sous-filtre')

/* ══════════════════════ 2. Récupération de la liste ═════════════════════ */
console.log('\n— Liste —')

await page.reload({ waitUntil: 'networkidle' })
await page.waitForTimeout(1400)
check(
  'après rechargement, le compte est toujours là',
  (await page.locator('tbody tr').allInnerTexts()).join(' ').includes(email),
)

const [[dbTotal]] = sql(
  "SELECT COUNT(*) FROM cargo_users WHERE role IN ('admin','agent')",
)
const tiles = await page.locator('section').first().innerText()
check(
  'le compteur d’en-tête correspond au COUNT(*) de MySQL',
  new RegExp(`\\b${dbTotal}\\b`).test(tiles),
  `MySQL : ${dbTotal} — écran : ${tiles.replace(/\n+/g, ' ')}`,
)

/* ══════════════════════ 3. Modification ═════════════════════════════════ */
console.log('\n— Modification —')

async function openRow(action) {
  await page.fill('input[type=search]', email)
  await page.waitForTimeout(1000)
  await page.locator('tbody tr').first().locator('button').nth(action).click()
  await page.waitForTimeout(700)
}

await openRow(1) // crayon : modifier
await modal.locator('input').nth(1).fill('Kouassi')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1800)
check('prénom modifié dans MySQL', rowOf(email)?.prenom === 'Kouassi', rowOf(email)?.prenom)

/* ══════════════════════ 4. Changement de rôle ═══════════════════════════ */
console.log('\n— Rôle —')

await openRow(1)
await modal.locator('select').first().selectOption('admin')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1800)
check('rôle passé à administrateur dans MySQL', rowOf(email)?.role === 'admin', rowOf(email)?.role)

/* ══════════════════════ 5. Association à une agence ═════════════════════ */
console.log('\n— Agence —')

await openRow(1)
await modal.locator('select').nth(1).selectOption('bamako')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1800)
check('agence changée dans MySQL', rowOf(email)?.agence === 'bamako', rowOf(email)?.agence)

// On remet le rôle agent : un administrateur de plus fausserait les
// garde-fous du reste du parcours.
await openRow(1)
await modal.locator('select').first().selectOption('agent')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1800)
check('retour au rôle agent', rowOf(email)?.role === 'agent', rowOf(email)?.role)
await shot('c02-modifications')

/* ══════════════════════ 6. Désactivation ════════════════════════════════ */
console.log('\n— Désactivation —')

await page.fill('input[type=search]', email)
await page.waitForTimeout(1000)
await page.locator('tbody tr').first().getByRole('button', { name: /Désactiver/ }).click()
await page.waitForTimeout(600)
check('confirmation demandée', (await page.locator('[role=dialog]').count()) > 0)
await page.locator('[role=dialog]').getByRole('button', { name: /Désactiver/ }).last().click()
await page.waitForTimeout(1800)
check('compte inactif dans MySQL', rowOf(email)?.statut === 'inactif', rowOf(email)?.statut)
await shot('c03-desactivation')

/* ══════════════════════ 7. Suppression ══════════════════════════════════ */
console.log('\n— Suppression —')

await page.fill('input[type=search]', email)
await page.waitForTimeout(1000)
await page.locator('tbody tr').first().locator('button').last().click()
await page.waitForTimeout(600)
await page.locator('[role=dialog]').getByRole('button', { name: /Supprimer/ }).last().click()
await page.waitForTimeout(1800)
check('la ligne a disparu de MySQL', rowOf(email) === null)
await shot('c04-suppression')

/* ══════════════════════ Bilan ═══════════════════════════════════════════ */
const failed = results.filter((r) => !r.ok)
console.log(`\n${results.length - failed.length}/${results.length} contrôles réussis.`)
if (failed.length) console.log('Échecs :', failed.map((f) => f.label).join(' | '))
console.log(
  consoleErrors.length ? `\nERREURS CONSOLE (${consoleErrors.length}) :` : '\nAucune erreur console.',
)
consoleErrors.forEach((e) => console.log('  ', e))

await browser.close()
process.exit(failed.length || consoleErrors.length ? 1 : 0)
