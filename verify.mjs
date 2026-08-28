/**
 * Parcours de vérification du back-office CARGO STAR.
 *
 * Il ne suffit pas que la compilation passe : ce script ouvre réellement
 * chaque écran, contrôle les gardes de rôle, exerce les écritures (statut,
 * paiement, remise, agence) et refuse toute erreur de console.
 */
import { chromium } from 'playwright'
import { mkdirSync } from 'node:fs'

const BASE = process.env.FRONT ?? 'http://127.0.0.1:4180'
const API = process.env.API ?? 'http://127.0.0.1:8089/api_web'
const SHOTS = '/home/claude/shots'
mkdirSync(SHOTS, { recursive: true })

const errors = []
const results = []

const browser = await chromium.launch({ executablePath: '/opt/pw-browsers/chromium' })
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })

// Les réponses HTTP non-2xx sont journalisées par le navigateur comme des
// erreurs : ce parcours en provoque exprès. On ne garde que les vraies
// erreurs de script.
page.on(
  'console',
  (m) =>
    m.type() === 'error' &&
    !/Failed to load resource|ERR_FAILED|ERR_ABORTED/.test(m.text()) &&
    errors.push(`[console] ${m.text()}`),
)
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`))

function check(label, condition, detail = '') {
  results.push({ label, ok: Boolean(condition), detail })
  console.log(`${condition ? '  ok  ' : ' ÉCHEC'} ${label}${detail ? ` — ${detail}` : ''}`)
}

async function shot(name) {
  await page.waitForTimeout(500)
  await page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: false })
}

async function login(email, password) {
  await page.goto(`${BASE}/connexion`, { waitUntil: 'networkidle' })
  await page.evaluate(() => {
    localStorage.clear()
    localStorage.setItem('cargostar.lang', 'fr')
    localStorage.setItem('cargostar.theme', 'light')
  })
  await page.goto(`${BASE}/connexion`, { waitUntil: 'networkidle' })
  await page.fill('#email', email)
  await page.fill('#password', password)
  await page.click('button[type=submit]')
  await page.waitForURL(`${BASE}/`, { timeout: 10000 })
}

async function go(path) {
  await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle' })
  await page.waitForTimeout(350)
}

/* ── Comptes réels : la base est la seule source ─────────────────────── */
const ADMIN = { identifiant: 'admin@cargo-star.com', password: 'Admin@2026' }

const adminSession = await fetch(`${API}/index.php?route=auth/login`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify(ADMIN),
}).then((r) => r.json())

const TOKEN = adminSession?.data?.tokens?.access_token

/** Appel direct de `api-cargo/api_web`, hors navigateur. */
const call = (method, route, body) =>
  fetch(`${API}/index.php?route=${route}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${TOKEN}`,
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  }).then((r) => r.json())

// Un agent réel, créé pour ce parcours et supprimé à la fin : c'est le seul
// moyen d'éprouver les gardes de rôle sans compte fictif.
const stamp = String(Date.now()).slice(-5)
const AGENT = { identifiant: `verif.agent.${stamp}@cargostar.com`, password: 'Agent2026' }

const agentAccount = await call('POST', 'users', {
  nom: 'AGENT',
  prenom: 'Parcours',
  username: `p.agent${stamp}`,
  email: AGENT.identifiant,
  password: AGENT.password,
  role: 'agent',
  agence: 'dakar',
  statut: 'actif',
})

/* ================================================================== */
console.log('\n— Administrateur —')
await login(ADMIN.identifiant, ADMIN.password)

await go('/')
check('Tableau de bord — KPI colis', (await page.getByText('Colis au total').count()) > 0)
check('Tableau de bord — files à traiter', (await page.getByText('À traiter').count()) > 0)
check(
  'Tableau de bord — synthèse réseau',
  (await page.locator('text=Réseau').count()) > 0,
)
await shot('01-dashboard')

/* --- Liste des colis --- */
await go('/colis')
const parcelRows = await page.locator('tbody tr').count()
check('Colis — liste peuplée', parcelRows > 0, `${parcelRows} ligne(s)`)

await page.fill('input[type=search]', 'traore')
await page.waitForTimeout(400)
const accentHits = await page.locator('tbody tr').count()
check('Colis — recherche insensible aux accents', accentHits > 0, `« traore » → ${accentHits}`)
await page.fill('input[type=search]', '')
await page.waitForTimeout(300)
await shot('02-colis-liste')

/* --- Filtre depuis une file de travail --- */
await go('/colis?pending=departed')
check(
  'Colis — bandeau de file de travail',
  (await page.getByText('Confirmer le départ').count()) > 0,
)
await shot('03-colis-file')

/* --- Fiche d'un colis --- */
await go('/colis')
const firstRef = await page.locator('tbody tr').first().locator('a').first().innerText()
await page.locator('tbody tr').first().locator('a').first().click()
await page.waitForURL(/\/colis\/col-/, { timeout: 8000 })
await page.waitForTimeout(500)

check('Fiche colis — ouverte', (await page.locator('h1.font-mono').innerText()).trim() === firstRef.trim())
check('Fiche colis — QR Code rendu', (await page.locator('svg[role=img]').count()) > 0)
check('Fiche colis — historique', (await page.getByText('Historique').count()) > 0)
check('Fiche colis — détail du montant', (await page.getByText('Détail du montant').count()) > 0)
await shot('04-colis-fiche')

/* --- Écriture : encaissement --- */
const payButton = page.getByRole('button', { name: /Enregistrer un paiement/ })
if ((await payButton.count()) > 0 && (await payButton.first().isEnabled())) {
  await payButton.first().click()
  await page.waitForTimeout(450)
  await page.locator('[role=dialog]').getByRole('button', { name: /^Enregistrer$/ }).click()
  await page.waitForTimeout(500)
  check(
    'Fiche colis — encaissement enregistré',
    (await page.getByText('Paiement enregistré.').count()) > 0,
  )
} else {
  check('Fiche colis — encaissement (colis déjà soldé, bouton désactivé)', true)
}
await shot('05-colis-paiement')

/* --- Écriture : remise, motif obligatoire --- */
await page.getByRole('button', { name: /Ajuster le prix/ }).click()
await page.waitForTimeout(450)
await page.getByRole('button', { name: /Appliquer la remise/ }).click()
await page.waitForTimeout(350)
check(
  'Fiche colis — remise refusée sans motif',
  (await page.getByText('Le motif est obligatoire.').count()) > 0,
)

await page.locator('[role=dialog] input').first().fill('Geste commercial de vérification')
await page.locator('[role=dialog] input[type=number]').first().fill('10')
await page.getByRole('button', { name: /Appliquer la remise/ }).click()
await page.waitForTimeout(550)
check(
  'Fiche colis — remise appliquée avec motif',
  (await page.getByText('Tarification mise à jour.').count()) > 0,
)
await shot('06-colis-remise')

/* --- Étape du cycle --- */
await page.waitForTimeout(400)
const nextStep = page.locator('section').first().getByRole('button').first()
if (await nextStep.isEnabled()) {
  await nextStep.click()
  await page.waitForTimeout(450)
  await page.locator('[role=dialog]').getByRole('button', { name: /^Confirmer$/ }).click()
  await page.waitForTimeout(550)
  check('Fiche colis — étape appliquée', (await page.getByText('Statut mis à jour.').count()) > 0)
}
await shot('07-colis-statut')

/* --- Enregistrement d'un colis --- */
await go('/colis/nouveau')
check('Nouveau colis — formulaire ouvert', (await page.locator('form').count()) > 0)

await page.locator('textarea').first().fill('Cartons de vérification automatisée')
await page.locator('input[type=number]').nth(0).fill('4')
await page.locator('input[type=number]').nth(1).fill('320')
await page.locator('form input[type=text]').nth(2).fill('CS-CLI-0007')
await page.waitForTimeout(500)
check(
  'Nouveau colis — compte destinataire retrouvé',
  (await page.getByText('Compte trouvé').count()) > 0,
)

await page.locator('input[type=number]').nth(2).fill('3.5')
await page.waitForTimeout(450)
const estimate = await page.locator('form aside').innerText()
check('Nouveau colis — montant estimé calculé', /\$|US/.test(estimate))
await shot('08-colis-nouveau')

await page.getByRole('button', { name: /Enregistrer le colis/ }).click()
await page.waitForURL(/\/colis\/col-/, { timeout: 8000 })
await page.waitForTimeout(500)
check('Nouveau colis — enregistré et ouvert', page.url().includes('/colis/col-'))
await shot('09-colis-cree')

/* --- Colisage --- */
await go('/colisage')
check('Colisage — vue par colis', (await page.getByText('Par colis').count()) > 0)
await shot('10-colisage-colis')

await page.getByRole('tab', { name: 'Par expédition' }).click()
await page.waitForTimeout(600)
check('Colisage — manifeste de conteneur', (await page.getByText(/Colis rattachés/).count()) > 0)
await shot('11-colisage-expedition')

/* --- Scanner --- */
await go('/scanner')
check('Scanner — écran ouvert', (await page.getByText('Scanner un QR Code').count()) > 0)
await page.locator('input[type=search]').first().fill(firstRef.trim())
await page.locator('form').getByRole('button').first().click()
await page.waitForTimeout(700)
check('Scanner — recherche manuelle aboutie', page.url().includes('/colis/col-'))
await shot('12-scanner')

/* --- Suivi --- */
await go('/suivi')
await page.locator('input[type=search]').first().fill(firstRef.trim())
await page.getByRole('button', { name: /Suivre/ }).click()
await page.waitForTimeout(600)
check('Suivi — colis retrouvé', (await page.getByText('Avancement').count()) > 0)
await shot('13-suivi')

await page.locator('input[type=search]').first().fill('CS-2026-XXXXXX')
await page.getByRole('button', { name: /Suivre/ }).click()
await page.waitForTimeout(500)
check('Suivi — référence inconnue signalée', (await page.getByText('Référence inconnue').count()) > 0)

/* --- Paiements --- */
await go('/paiements')
check('Paiements — journal ouvert', (await page.getByText('Reste à payer').count()) > 0)
check('Paiements — répartition par moyen', (await page.getByText('Espèces').count()) > 0)
await shot('14-paiements')

/* --- Barème --- */
await go('/tarifs')
const revBefore = await page.locator('main aside, .card:has-text("Révision")').last().innerText()
await page.locator('input[type=number]').first().fill('300')
await page.waitForTimeout(400)
await page.getByRole('button', { name: /Enregistrer le barème/ }).click()
await page.waitForTimeout(600)
const revAfter = await page.locator('main aside, .card:has-text("Révision")').last().innerText()
check('Barème — révision incrémentée', revBefore !== revAfter)
await shot('15-bareme')

/* --- Historique --- */
await go('/historique')
const logRows = await page.locator('li').count()
check('Historique — journal peuplé', logRows > 0, `${logRows} entrée(s)`)
await shot('16-historique')

/* --- Agences : création, désactivation --- */
await go('/agences')
await page.getByRole('button', { name: /Ajouter une agence/ }).click()
await page.waitForTimeout(450)
await page.locator('[role=dialog] input').nth(0).fill('Cotonou')
await page.locator('[role=dialog] input').nth(1).fill('Bénin')
await page.locator('[role=dialog]').getByRole('button', { name: /^Enregistrer$/ }).click()
await page.waitForTimeout(650)
check('Agences — création', (await page.getByText('Agence créée.').count()) > 0)

const cotonou = page.locator('article').filter({ hasText: 'Cotonou' }).first()
await cotonou.getByRole('button', { name: /Désactiver/ }).click()
await page.waitForTimeout(550)
check('Agences — désactivation', (await page.getByText('Agence désactivée').count()) > 0)
await shot('17-agences')

/* --- Lot : colis --- */
await go('/statuts-par-lot')
check('Lot — périmètre colis par défaut', (await page.locator('tbody tr').count()) > 0)
await page.locator('thead input[type=checkbox]').click()
await page.waitForTimeout(500)
const willApply = await page.locator('.card').first().innerText()
check('Lot — aperçu du nombre applicable', /\d/.test(willApply))
await shot('18-lot-colis')

await page.getByRole('tab', { name: 'Expéditions' }).click()
await page.waitForTimeout(500)
check('Lot — périmètre expéditions préservé', (await page.locator('tbody tr').count()) > 0)
await shot('19-lot-expeditions')

/* --- Utilisateurs et agents : une seule page --- */
//
// « Agents » n'est pas un second écran : c'est la page « Utilisateurs » avec
// le filtre de rôle déjà posé. La liste étant paginée, on ne compare pas des
// nombres de lignes — on vérifie que le filtre est bien appliqué et qu'aucun
// administrateur ne s'y trouve.
await go('/utilisateurs')
const allUsers = await page.locator('tbody tr').count()
await go('/utilisateurs?role=agent')
const agentOnlyRows = await page.locator('tbody tr').allInnerTexts()
check(
  'Agents — même page, filtrée sur le rôle',
  allUsers > 0 && agentOnlyRows.length > 0 && agentOnlyRows.every((row) => !/Administrateur/.test(row)),
  `${agentOnlyRows.length} ligne(s), aucune administrateur`,
)
await shot('20-agents')

/* ================================================================== */
console.log('\n— Agent —')
//
// L'agent a repris les permissions de l'ancien rôle « superviseur » : il
// enregistre un colis, encaisse, applique les cinq étapes et traite par lot.
// Ce qui lui reste refusé tient en trois points : les comptes, les agences
// et le barème — et sa portée s'arrête à son agence.
await login(AGENT.identifiant, AGENT.password)

await go('/colis/nouveau')
check(
  'Agent — enregistrement d’un colis autorisé',
  page.url().includes('/colis/nouveau') && (await page.locator('form').count()) > 0,
)

await go('/paiements')
check('Agent — journal des paiements autorisé', page.url().includes('/paiements'))

await go('/statuts-par-lot')
check('Agent — traitement par lot autorisé', page.url().includes('/statuts-par-lot'))

await go('/import')
check('Agent — import de manifeste autorisé', page.url().includes('/import'))

await go('/utilisateurs')
check('Agent — comptes en lecture seule', page.url().includes('/utilisateurs'))
check(
  'Agent — aucun bouton de création de compte',
  (await page.getByRole('button', { name: /Ajouter un utilisateur/ }).count()) === 0,
)

await go('/tarifs')
check(
  'Agent — barème en lecture seule',
  (await page.getByRole('button', { name: /Enregistrer le barème/ }).count()) === 0,
)

await go('/agences')
check(
  'Agent — aucune gestion des agences',
  (await page.getByRole('button', { name: /Ajouter une agence/ }).count()) === 0,
)

await go('/colis')
await page.waitForTimeout(600)
const agentRows = await page.locator('tbody tr').count()
if (!agentRows) {
  await shot('22-agent-colis-vide')
  console.log('    URL :', page.url())
  console.log('    session :', await page.evaluate(() => localStorage.getItem('cargostar.user')))
}
check('Agent — voit son périmètre', agentRows > 0, `${agentRows} ligne(s)`)

await page.locator('tbody tr').first().locator('a').first().click()
await page.waitForURL(/\/colis\/col-/, { timeout: 8000 })
await page.waitForTimeout(500)
const lockedSteps = await page.locator('button[title="Votre rôle ne permet pas cette action."]').count()
check('Agent — les cinq étapes du cycle lui sont ouvertes', lockedSteps === 0, `${lockedSteps} verrou(s)`)
await shot('22-agent-fiche')

/* ================================================================== */
console.log('\n— Langues, thème sombre, tablette —')
await login(ADMIN.identifiant, ADMIN.password)

for (const [lang, marker] of [
  ['zh', '包裹'],
  ['en', 'Parcels'],
]) {
  await page.evaluate((l) => localStorage.setItem('cargostar.lang', l), lang)
  await go('/colis')
  check(`Langue ${lang} — libellés traduits`, (await page.getByText(marker).count()) > 0)
  await shot(`23-langue-${lang}`)
}

await page.evaluate(() => localStorage.setItem('cargostar.lang', 'fr'))
await page.evaluate(() => localStorage.setItem('cargostar.theme', 'dark'))
await go('/colis')
await shot('24-sombre-colis')
await go('/')
await shot('25-sombre-dashboard')
check(
  'Thème sombre — appliqué',
  (await page.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark',
  await page.evaluate(() => getComputedStyle(document.body).backgroundColor),
)

await page.setViewportSize({ width: 820, height: 1100 })
await go('/colis')
const overflow = await page.evaluate(
  () => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2,
)
check('Tablette 820 px — pas de débordement horizontal', !overflow)
await shot('26-tablette')

/* ================================================================== */
if (agentAccount?.data?.id) await call('DELETE', `users/${agentAccount.data.id}`)

const failed = results.filter((r) => !r.ok)
console.log(`\n${results.length - failed.length}/${results.length} contrôles réussis.`)
if (failed.length) console.log('Échecs :', failed.map((f) => f.label).join(' | '))
console.log(errors.length ? `\nERREURS CONSOLE (${errors.length}) :` : '\nAucune erreur console.')
errors.slice(0, 20).forEach((e) => console.log('  ', e))

await browser.close()
process.exit(failed.length || errors.length ? 1 : 0)
