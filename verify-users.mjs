/**
 * Parcours de bout en bout de la page « Utilisateurs ».
 *
 * Front → API → MySQL, puis MySQL → API → front. Rien n'est simulé : le
 * navigateur parle à un PHP qui parle à une vraie base. Un compte créé ici
 * doit se retrouver en base, et un compte modifié en base doit réapparaître
 * après un rechargement.
 *
 *   node verify-users.mjs
 */
import { chromium } from 'playwright'
import { mkdirSync } from 'node:fs'

const FRONT = process.env.FRONT ?? 'http://127.0.0.1:4180'
const API = process.env.API ?? 'http://127.0.0.1:8089/api_web'
const SHOTS = '/home/claude/shots'
mkdirSync(SHOTS, { recursive: true })

const errors = []
const results = []

function check(label, ok, detail = '') {
  results.push({ label, ok: Boolean(ok) })
  console.log(`${ok ? '  ok  ' : ' ÉCHEC'} ${label}${detail ? ` — ${detail}` : ''}`)
}

const browser = await chromium.launch({ executablePath: '/opt/pw-browsers/chromium' })
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })

/**
 * Le navigateur journalise chaque réponse HTTP non-2xx comme une « erreur »
 * de console. Or ce parcours en provoque exprès — mot de passe faux, e-mail
 * en double, API coupée — et ce sont des refus corrects, gérés par l'écran.
 * On ne retient donc que les vraies erreurs de script.
 */
page.on(
  'console',
  (m) =>
    m.type() === 'error' &&
    !/Failed to load resource|ERR_FAILED|ERR_ABORTED/.test(m.text()) &&
    errors.push(`[console] ${m.text()}`),
)
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`))

async function shot(name) {
  await page.waitForTimeout(500)
  await page.screenshot({ path: `${SHOTS}/${name}.png` })
}

async function login(identifiant, password) {
  await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
  await page.evaluate(() => {
    localStorage.clear()
    localStorage.setItem('cargostar.lang', 'fr')
    localStorage.setItem('cargostar.theme', 'light')
  })
  await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
  await page.fill('#email', identifiant)
  await page.fill('#password', password)
  await page.click('button[type=submit]')
}

/* ── Jeton d'administration, pour interroger la base côté serveur ─────── */
/**
 * Appel direct de l'API `api-cargo/api_web`, hors navigateur.
 *
 * Le parcours s'en sert comme d'un témoin : ce que l'écran montre est
 * comparé à ce que le serveur répond, et donc à ce que MySQL contient.
 */
const call = (method, route, body) =>
  fetch(`${API}/index.php?route=${route}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      ...(TOKEN ? { Authorization: `Bearer ${TOKEN}` } : {}),
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  }).then((r) => r.json())

let TOKEN = ''
const adminLogin = await call('POST', 'auth/login', {
  identifiant: 'admin@cargo-star.com',
  password: 'Admin@2026',
})

TOKEN = adminLogin?.data?.tokens?.access_token ?? ''
check('API — session administrateur ouverte', Boolean(TOKEN))

const apiList = (query = '') => call('GET', `users&per_page=500${query}`)
const apiDelete = (id) => call('DELETE', `users/${id}`)

// Un parcours précédent a pu s'arrêter en cours de route : on repart propre,
// sinon les contrôles d'unicité échouent pour la mauvaise raison.
for (const stale of (await apiList()).data ?? []) {
  if (/^verif\./.test(stale.email ?? '')) await apiDelete(stale.id)
}

/* ══════════════════════════ Connexion ═══════════════════════════════════ */
console.log('\n— Connexion —')

await login('admin@cargo-star.com', 'mauvais-mot-de-passe')
await page.waitForTimeout(900)
check(
  'identifiants faux : message d’erreur, pas de session',
  (await page.locator('[role=alert]').count()) > 0 && page.url().includes('/connexion'),
)
await shot('u01-connexion-erreur')

await login('admin@cargo-star.com', 'Admin@2026')
await page.waitForURL(`${FRONT}/`, { timeout: 10000 })
check('connexion réelle contre l’API', page.url() === `${FRONT}/`)

/* ══════════════════════════ Liste ═══════════════════════════════════════ */
console.log('\n— Liste —')

await page.goto(`${FRONT}/utilisateurs`, { waitUntil: 'networkidle' })
await page.waitForTimeout(900)

const rows = await page.locator('tbody tr').count()
const dbRows = (await apiList()).data
const dbCount = dbRows.length
const dbEmails = new Set(dbRows.map((u) => u.email))

check('la liste affiche des comptes', rows > 0, `${rows} lignes`)

// La liste est paginée : ce n'est pas le nombre de lignes qui doit égaler
// la base, mais leur contenu. Chaque ligne affichée doit correspondre à un
// compte réel — aucune donnée fictive ne doit se glisser dans le tableau.
const shownEmails = await page.locator('tbody tr').allInnerTexts()
const shownAddresses = shownEmails.join(' ').match(/[\w.+-]+@[\w.-]+\.\w+/g) ?? []
check(
  'chaque ligne affichée existe en base',
  shownAddresses.length > 0 && shownAddresses.every((mail) => dbEmails.has(mail)),
  `${shownAddresses.length} adresse(s) vérifiée(s)`,
)

// Le compteur d'en-tête, lui, porte sur tout le réseau : c'est lui qui doit
// annoncer le total réel de la base.
const tile = await page.locator('section').first().innerText()
check(
  'le compteur d’en-tête annonce le total réel de la base',
  new RegExp(`\\b${dbCount}\\b`).test(tile),
  `base : ${dbCount} — tuiles : ${tile.replace(/\n+/g, ' ')}`,
)

// L'administrateur de référence est en base : la recherche doit le retrouver.
await page.fill('input[type=search]', 'admin@cargo-star.com')
await page.waitForTimeout(900)
check(
  'le compte administrateur de la base est retrouvé',
  (await page.locator('tbody tr').allInnerTexts()).join(' ').includes('admin@cargo-star.com'),
)
await page.fill('input[type=search]', '')
await page.waitForTimeout(900)

check(
  'aucun rôle « superviseur » ni « super administrateur »',
  !shownEmails.join(' ').match(/Superviseur|Super administrateur/),
)
await shot('u02-liste-reelle')

/* — Filtres et recherche — */
await page.fill('input[type=search]', 'wei')
await page.waitForTimeout(800)
check('recherche « wei »', (await page.locator('tbody tr').count()) >= 1)
await page.fill('input[type=search]', '')
await page.waitForTimeout(800)

const roleSelect = page.locator('.card select').first()
const roleOptions = await roleSelect.locator('option').allInnerTexts()
check(
  'le sélecteur de rôle ne propose que Administrateur et Agent',
  roleOptions.filter((o) => o.trim()).length === 3, // « Rôle » + 2 rôles
  roleOptions.map((o) => o.trim()).join(' | '),
)

await roleSelect.selectOption('agent')
await page.waitForTimeout(900)
const agentTexts = await page.locator('tbody tr').allInnerTexts()
check(
  'filtre rôle = Agent',
  agentTexts.length > 0 && agentTexts.every((row) => !/Administrateur/.test(row)),
  `${agentTexts.length} ligne(s), aucune administrateur`,
)
await roleSelect.selectOption('')
await page.waitForTimeout(900)
await shot('u03-filtre-role')

/* ══════════════════════════ Création ════════════════════════════════════ */
console.log('\n— Création —')

const stamp = String(adminLogin.data.user.id) + Date.now().toString(36).slice(-5)
const email = `verif.${stamp}@cargostar.com`

await page.getByRole('button', { name: /Ajouter un utilisateur/ }).click()
await page.waitForTimeout(600)

const modal = page.locator('[role=dialog]')
await modal.locator('input').nth(0).fill('Verification')
await modal.locator('input').nth(1).fill('Parcours')
await page.waitForTimeout(400)
const suggested = await modal.locator('input').nth(4).inputValue()
check('identifiant proposé automatiquement', suggested.length > 0, suggested)

// L'identifiant proposé est le même à chaque exécution : on le rend unique,
// sinon c'est le contrôle d'unicité qui répondrait, pas la création.
await modal.locator('input').nth(4).fill(`p.verif${stamp}`)
await modal.locator('input[type=email]').first().fill(email)
await modal.locator('input[type=password]').nth(0).fill('Cargo2026')
await modal.locator('input[type=password]').nth(1).fill('Cargo2026')

await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1400)
await shot('u04-creation')

const afterCreate = await apiList()
const created = afterCreate.data.find((u) => u.email === email)
check('le compte est bien écrit en base', Boolean(created), created ? `id ${created.id}` : 'absent')
check('rôle par défaut = agent', created?.role === 'agent')
check('la liste affiche le nouveau compte', (await page.locator('tbody tr').allInnerTexts()).join(' ').includes(email))

/* — Refus de doublon, renvoyé par l'API et posé sur le champ — */
await page.getByRole('button', { name: /Ajouter un utilisateur/ }).click()
await page.waitForTimeout(600)
await modal.locator('input').nth(0).fill('Doublon')
await modal.locator('input').nth(1).fill('Test')
await modal.locator('input').nth(4).fill(`p.doublon${stamp}`)
await modal.locator('input[type=email]').first().fill(email)
await modal.locator('input[type=password]').nth(0).fill('Cargo2026')
await modal.locator('input[type=password]').nth(1).fill('Cargo2026')
await modal.getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1200)
check(
  'e-mail déjà utilisé : refus de l’API affiché dans le formulaire',
  (await page.locator('[role=dialog]').innerText()).match(/déjà utilisée|déjà utilisé/) !== null,
)
await shot('u05-doublon')
await page.keyboard.press('Escape')
await page.waitForTimeout(500)

/* ══════════════════════════ Modification ════════════════════════════════ */
console.log('\n— Modification —')

await page.fill('input[type=search]', 'Parcours')
await page.waitForTimeout(900)

const row = page.locator('tbody tr').first()
await row.locator('button').nth(1).click() // crayon : modifier
await page.waitForTimeout(700)

// Droit accordé à cette personne seule, en plus de ceux de son rôle.
// L'agent n'a pas « Modifier le barème » : la case est donc décochable.
const extra = page.locator('[role=dialog] label', { hasText: 'Modifier le barème' }).first()
check('une permission hors rôle est proposée à la coche', (await extra.count()) > 0)
await extra.locator('input[type=checkbox]').check()
await page.locator('[role=dialog]').getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1400)

const afterPerm = (await apiList()).data.find((u) => u.email === email)
check(
  'permission individuelle enregistrée en base',
  afterPerm?.permissions_sup?.includes('tariffs.edit'),
  (afterPerm?.permissions_sup ?? []).join(', ') || 'aucune',
)
check(
  'elle s’ajoute aux droits effectifs du compte',
  afterPerm?.permissions?.includes('tariffs.edit'),
)
await shot('u06-permission')

await page.fill('input[type=search]', 'Parcours')
await page.waitForTimeout(900)
await page.locator('tbody tr').first().locator('button').nth(1).click()
await page.waitForTimeout(700)

const roleField = page.locator('[role=dialog] select').first()
await roleField.selectOption('admin')
await page.locator('[role=dialog]').getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(1400)

const afterRole = (await apiList()).data.find((u) => u.email === email)
check('changement de rôle propagé en base', afterRole?.role === 'admin', afterRole?.role)
await shot('u06b-role')

/* ══════════════════════════ Désactivation ═══════════════════════════════ */
console.log('\n— Activation —')

await page.fill('input[type=search]', 'Parcours')
await page.waitForTimeout(900)
await page.locator('tbody tr').first().locator('button').nth(2).click()
await page.waitForTimeout(700)
check(
  'confirmation demandée avant désactivation',
  (await page.locator('[role=dialog]').count()) > 0,
)
await page.locator('[role=dialog]').getByRole('button', { name: /Désactiver/ }).click()
await page.waitForTimeout(1400)

const afterOff = (await apiList()).data.find((u) => u.email === email)
check('désactivation propagée en base', afterOff?.statut === 'inactif', afterOff?.statut)
await shot('u07-desactivation')

await page.locator('tbody tr').first().locator('button').nth(2).click()
await page.waitForTimeout(1400)
const afterOn = (await apiList()).data.find((u) => u.email === email)
check('réactivation propagée en base', afterOn?.statut === 'actif', afterOn?.statut)

/* ══════════════════════════ Sens inverse ════════════════════════════════ */
console.log('\n— Base → API → front —')

await call('PUT', `users/${afterOn.id}`, { prenom: 'Modifie Hors Interface' })

await page.reload({ waitUntil: 'networkidle' })
await page.waitForTimeout(1200)
await page.fill('input[type=search]', 'Modifie')
await page.waitForTimeout(1000)
check(
  'une modification faite hors interface remonte au front',
  (await page.locator('tbody tr').allInnerTexts()).join(' ').includes('Modifie Hors Interface'),
)
await shot('u08-sens-inverse')

/* ══════════════════════════ Mot de passe ════════════════════════════════ */
console.log('\n— Mot de passe —')

// La réinitialisation vit dans la fiche détaillée, pas dans la ligne :
// c'est une action qu'on déclenche après avoir vérifié de qui il s'agit.
await page.locator('tbody tr').first().locator('button').first().click()
await page.waitForTimeout(800)
await page.locator('[role=dialog]').getByRole('button', { name: /Réinitialiser/ }).click()
await page.waitForTimeout(1500)
const toast = await page.locator('body').innerText()
const generated = toast.match(/nouveau mot de passe[^:]*:\s*([A-Za-z0-9]{8,})/i)?.[1]
check('mot de passe réinitialisé et affiché une fois', Boolean(generated), generated ?? '—')

if (generated) {
  const relog = await fetch(`${API}/index.php?route=auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ identifiant: email, password: generated }),
  }).then((r) => r.json())
  check('le mot de passe affiché ouvre réellement une session', relog.success === true)
}
await shot('u09-mot-de-passe')

await page.keyboard.press('Escape')
await page.waitForTimeout(600)

/* ══════════════════════════ Suppression ═════════════════════════════════ */
console.log('\n— Suppression —')

await page.locator('tbody tr').first().locator('button').last().click()
await page.waitForTimeout(700)
check('confirmation demandée avant suppression', (await page.locator('[role=dialog]').count()) > 0)
await page.locator('[role=dialog]').getByRole('button', { name: /^Supprimer$/ }).click()
await page.waitForTimeout(1400)

const afterDelete = (await apiList()).data.find((u) => u.email === email)
check('le compte a disparu de la base', !afterDelete)
await shot('u10-suppression')

/* ══════════════════════════ Rôle agent ══════════════════════════════════ */
console.log('\n— Session agent —')

const agentEmail = `verif.agent.${stamp}@cargostar.com`
const agentCreated = await call('POST', 'users', {
  nom: 'AGENT',
  prenom: 'Parcours',
  username: `p.agent${stamp}`,
  email: agentEmail,
  password: 'Agent2026',
  role: 'agent',
  agence: 'abidjan',
  statut: 'actif',
})
check('compte agent créé pour le parcours', agentCreated.success === true)

await login(agentEmail, 'Agent2026')
await page.waitForURL(`${FRONT}/`, { timeout: 10000 })
await page.goto(`${FRONT}/utilisateurs`, { waitUntil: 'networkidle' })
await page.waitForTimeout(1000)

check('agent : la page s’ouvre en lecture', (await page.locator('tbody tr').count()) > 0)
check(
  'agent : aucun bouton de création',
  (await page.getByRole('button', { name: /Ajouter un utilisateur/ }).count()) === 0,
)
check(
  'agent : cloisonné sur son agence',
  (await page.locator('tbody tr').allInnerTexts()).every((row) => !row.includes('Foshan')),
)
await shot('u11-agent')

await apiDelete(agentCreated.data.id)

/* ══════════════════════════ API injoignable ═════════════════════════════ */
console.log('\n— API injoignable —')

await login('admin@cargo-star.com', 'Admin@2026')
await page.waitForURL(`${FRONT}/`, { timeout: 10000 })
await page.route('**/index.php?route=users*', (route) => route.abort())
await page.goto(`${FRONT}/utilisateurs`, { waitUntil: 'domcontentloaded' })
await page.waitForTimeout(1600)
check(
  'panne d’API : l’écran le dit et propose de réessayer',
  (await page.getByText(/injoignable/i).count()) > 0,
)
await shot('u12-api-injoignable')
await page.unroute('**/index.php?route=users*')

/* ══════════════════════════ Bilan ═══════════════════════════════════════ */
const failed = results.filter((r) => !r.ok)
console.log(`\n${results.length - failed.length}/${results.length} contrôles réussis.`)
if (failed.length) console.log('Échecs :', failed.map((f) => f.label).join(' | '))
console.log(errors.length ? `\nERREURS CONSOLE (${errors.length}) :` : '\nAucune erreur console.')
errors.slice(0, 15).forEach((e) => console.log('  ', e))

await browser.close()
process.exit(failed.length || errors.length ? 1 : 0)
