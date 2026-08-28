/**
 * Parité Dashboard Web ↔ Dashboard Agent Mobile.
 *
 * Les fonctionnalités du Dashboard Agent mobile qui manquaient au Dashboard
 * Web ont été ajoutées. On vérifie ici qu'elles fonctionnent RÉELLEMENT, et
 * surtout qu'elles écrivent dans la MÊME base que le mobile :
 *
 *   1. les armateurs s'enregistrent depuis le Web et apparaissent en base ;
 *   2. le volet maritime d'un colis — armateur, conteneur, arrivée estimée
 *      et arrivée réelle — se saisit depuis le Web ;
 *   3. les deux dates s'affichent sous l'étape « Arrivée » de la frise ;
 *   4. le statut « À recevoir » existe, se filtre et se compte ;
 *   5. un colis annoncé depuis l'espace client mobile apparaît dans le
 *      Dashboard Web sans rien synchroniser ;
 *   6. la facture s'imprime.
 *
 * Chaque écriture est contrôlée **directement dans MySQL**, pas via l'API
 * qui vient de l'écrire.
 *
 *   node verify-parite.mjs
 */
import { chromium } from 'playwright'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'

const FRONT = process.env.FRONT ?? 'http://127.0.0.1:4180'
const SHARED = process.env.SHARED ?? 'http://127.0.0.1:8089/api_web'
const MOBILE = process.env.MOBILE_API ?? 'http://127.0.0.1:8100/api_mobile'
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

function sql(query) {
  const out = execFileSync(
    'mysql',
    [`--socket=${SOCKET}`, '-uroot', '-N', '-B', '--default-character-set=utf8mb4', SCHEMA, '-e', query],
    { encoding: 'utf8' },
  ).trim()
  return out ? out.split('\n').map((l) => l.split('\t')) : []
}

const lire = (chemin) => readFileSync(chemin, 'utf8')

const stamp = String(Date.now()).slice(-6)
const clientMail = `parite.${stamp}@cargostar.com`

const login = (identifiant, password) =>
  fetch(`${SHARED}/index.php?route=auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ identifiant, password }),
  })
    .then((r) => r.json())
    .then((r) => r.data?.tokens?.access_token ?? null)

const appel = (jeton, route, method = 'GET', body) =>
  fetch(`${SHARED}/index.php?route=${route}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${jeton}`,
      'X-Cargo-Source': 'mobile',
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  }).then((r) => r.json())

/* ═══════════ 0. Le registre des permissions est aligné ═════════════════ */
console.log('\n— Alignement des trois registres —')

const rolesWeb = lire('src/lib/roles.js')
const statusWeb = lire('src/lib/status.js')
const rolesServeur = lire('/home/claude/api-cargo/api_web/domain/Roles.php')
const agentMobile = lire('/home/claude/mobile/types/agent.ts')

check('le Web connaît la permission carrier.manage', rolesWeb.includes("'carrier.manage'"))
check('le serveur aussi', rolesServeur.includes("'carrier.manage'"))
check('le mobile aussi', agentMobile.includes("'carrier.manage'"))
check(
  'l’agent l’a des trois côtés',
  rolesWeb.split("id: 'agent'")[1]?.includes("'carrier.manage'") &&
    rolesServeur.split("'agent' =>")[1]?.includes("'carrier.manage'") &&
    agentMobile.split('agent: [')[1]?.includes("'carrier.manage'"),
)
check('aucun rôle « superviseur » n’est réintroduit', !/superviseur|supervisor'/i.test(rolesWeb))
check('le Web connaît le statut « awaiting »', statusWeb.includes("AWAITING_STATUS = 'awaiting'"))
check(
  'la frise des cinq étapes reste intacte',
  statusWeb.includes("export const STATUSES = ['preparation', 'received', 'departed', 'arrived', 'collected']"),
)

/* ═══════════ Préparation ═══════════════════════════════════════════════ */
console.log('\n— Préparation —')

const jetonAdmin = await login('admin@cargo-star.com', 'Admin@2026')
check('session administrateur', Boolean(jetonAdmin))

await fetch(`${MOBILE}/api/auth.php?action=register`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    nom: 'PARITE',
    prenom: 'Verif',
    email: clientMail,
    telephone: `+2250703${stamp}`,
    password: 'Client2026',
    pays: 'CI',
  }),
}).then((r) => r.json())
const jetonClient = await login(clientMail, 'Client2026')
check('session client', Boolean(jetonClient))

/*
 * Un colis annoncé depuis l'espace client — exactement le geste du mobile.
 * C'est lui qu'on doit retrouver dans le Dashboard Web.
 */
const declare = await appel(jetonClient, 'colis/declaration', 'POST', {
  produit: 'Groupe électrogène',
  quantite: 2,
  prix: 1450,
  photos: [],
})
const parcelId = declare.data?.id
const reference = declare.data?.reference
check('colis annoncé depuis l’espace client mobile', Boolean(parcelId), reference)
check('il naît « À recevoir »', declare.data?.status === 'awaiting', declare.data?.status)

/* ═══════════ L'application ═════════════════════════════════════════════ */
const browser = await chromium.launch({ executablePath: '/opt/pw-browsers/chromium' })
const context = await browser.newContext({ viewport: { width: 1400, height: 950 } })
const page = await context.newPage()

const BRUIT = /Failed to load resource|ERR_FAILED|ERR_ABORTED|status of 4|status of 5|favicon/

page.on('console', (m) => m.type() === 'error' && !BRUIT.test(m.text()) && consoleErrors.push(m.text()))
page.on('pageerror', (e) => !BRUIT.test(e.message) && consoleErrors.push(`[pageerror] ${e.message}`))

const shot = (n) => page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: true })
const text = () => page.locator('body').innerText()

/*
 * L'interface suit la langue du navigateur ; Chromium démarre en anglais.
 * On la fixe en français avant le premier rendu, parce que les contrôles
 * ci-dessous lisent des libellés — et qu'un test qui échoue sur la langue
 * ne dit rien du produit.
 */
await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
await page.evaluate(() => {
  try {
    localStorage.setItem('cargostar.lang', 'fr')
  } catch {}
})
await page.goto(`${FRONT}/connexion`, { waitUntil: 'networkidle' })
await page.waitForTimeout(1400)

const champs = page.locator('input:visible')
await champs.nth(0).fill('admin@cargo-star.com')
await champs.nth(1).fill('Admin@2026')
await page.getByRole('button', { name: /connexion|se connecter|sign in/i }).first().click()
await page.waitForTimeout(3000)

check('administrateur connecté au Dashboard Web', !page.url().includes('/connexion'), page.url())

/* ═══════════ 1. Les armateurs ══════════════════════════════════════════ */
console.log('\n— 1. Armateurs —')

await page.goto(`${FRONT}/armateurs`, { waitUntil: 'networkidle' })
await page.waitForTimeout(2200)
const ecranArmateurs = await text()

check('l’écran des armateurs existe', /Armateurs/i.test(ecranArmateurs), page.url())
check('il liste ceux de la base', /Maersk/.test(ecranArmateurs) && /MSC/.test(ecranArmateurs))
check('il propose d’en enregistrer un', /Enregistrer un armateur/i.test(ecranArmateurs))
await shot('w01-armateurs')

const nomArmateur = `Web Lines ${stamp}`

await page.getByRole('button', { name: /Enregistrer un armateur/i }).first().click()
await page.waitForTimeout(900)

const saisie = page.locator('input:visible')
await saisie.nth(0).fill(nomArmateur)
await saisie.nth(1).fill('WBLU')
await saisie.nth(2).fill('https://suivi.web-lines.test/c/{conteneur}')
await shot('w02-formulaire-armateur')

await page.getByRole('button', { name: /^Enregistrer$/i }).last().click()
await page.waitForTimeout(2600)

const [armateurEnBase] = sql(
  `SELECT id, nom, tracking_url, source FROM cargo_carriers WHERE nom = '${nomArmateur}'`,
)
check('MySQL porte l’armateur créé depuis le Web', Boolean(armateurEnBase), armateurEnBase?.[0])
check('avec son gabarit de suivi', Boolean(armateurEnBase) && armateurEnBase[2].includes('{conteneur}'))
check(
  'et l’origine « web » est journalisée',
  Boolean(armateurEnBase) && armateurEnBase[3] === 'web',
  armateurEnBase?.[3],
)

// Le mobile le voit — c'est la même table.
const listeMobile = await appel(jetonClient, 'armateurs')
check(
  'l’application Mobile voit le même armateur',
  (listeMobile.data ?? []).some((a) => a.nom === nomArmateur),
)

/* ═══════════ 4. « À recevoir » dans le Dashboard Web ═══════════════════ */
console.log('\n— 4. Statut « À recevoir » —')

// Filtré sur l'étape : la liste est paginée, et un colis tout juste
// annoncé n'est pas forcément sur la première page de l'ensemble.
await page.goto(`${FRONT}/colis?status=awaiting`, { waitUntil: 'networkidle' })
await page.waitForTimeout(3000)
const liste = await text()

check('le colis annoncé sur mobile apparaît dans le Dashboard Web', liste.includes(reference ?? '###'),
  reference)
check('le statut « À recevoir » est affiché', /À recevoir/i.test(liste))
check('un colis non tarifé n’affiche pas « 0 »', !new RegExp(`${reference}[^\\n]*0,00`).test(liste))
await shot('w03-liste-a-recevoir')

// Le filtre de statut le propose.
const options = await page.locator('select:visible option').allInnerTexts()
check('« À recevoir » est proposé dans le filtre de statut', options.some((o) => /À recevoir/i.test(o)),
  options.filter((o) => /recevoir|Prépa/i.test(o)).join(' | '))

/* ═══════════ 2 et 3. Volet maritime et les deux dates ══════════════════ */
console.log('\n— 2 et 3. Conteneur, armateur et les deux dates —')

await page.goto(`${FRONT}/colis/${parcelId}`, { waitUntil: 'networkidle' })
await page.waitForTimeout(3000)
const fiche = await text()

check('la fiche du colis s’ouvre', fiche.includes(reference ?? '###'), page.url())
check('elle porte le volet « Transport maritime »', /Transport maritime/i.test(fiche))
check('il propose de renseigner le conteneur', /Renseigner le conteneur/i.test(fiche))
await shot('w04-fiche-transport')

await page.getByRole('button', { name: /Renseigner le conteneur/i }).first().click()
await page.waitForTimeout(1000)

// L'armateur, puis le conteneur, puis les deux dates.
//
// Le champ est visé par son texte d'exemple et non par son rang : la page
// porte aussi le sélecteur de photos, dont le champ « fichier » vient en
// premier dans le DOM et ne se remplit pas.
await page.locator('select:visible').last().selectOption({ label: 'Maersk' })
await page.locator('input[placeholder="CSQU3054383"]:visible').fill('CSQU3054383')
await page.locator('input[type="date"]:visible').nth(0).fill('2027-02-18')
await page.locator('input[type="date"]:visible').nth(1).fill('2027-02-25')
await shot('w05-saisie-transport')

await page.getByRole('button', { name: /^Enregistrer$/i }).last().click()
await page.waitForTimeout(3000)

const [transport] = sql(
  `SELECT carrier, container_number, eta, arrived_at FROM cargo_parcels WHERE id = ${parcelId}`,
)
check('MySQL porte l’armateur saisi depuis le Web', transport?.[0] === 'maersk', transport?.[0])
check('MySQL porte le conteneur', transport?.[1] === 'CSQU3054383', transport?.[1])
check('MySQL porte l’arrivée ESTIMÉE', String(transport?.[2] ?? '').startsWith('2027-02-18'), transport?.[2])
check('MySQL porte l’arrivée RÉELLE', String(transport?.[3] ?? '').startsWith('2027-02-25'), transport?.[3])
check('les deux dates restent distinctes', transport?.[2] !== transport?.[3])

// L'application Mobile lit exactement la même chose.
const suiviMobile = await appel(jetonClient, `colis/${parcelId}/suivi`)
check('le Mobile voit le conteneur saisi depuis le Web',
  suiviMobile.data?.conteneur === 'CSQU3054383', suiviMobile.data?.conteneur)
check('le Mobile voit les deux mêmes dates',
  String(suiviMobile.data?.eta ?? '').startsWith('2027-02-18') &&
    String(suiviMobile.data?.arrivee_reelle ?? '').startsWith('2027-02-25'))
check('le Mobile reçoit le lien de suivi de l’armateur',
  String(suiviMobile.data?.tracking_url ?? '').includes('CSQU3054383'))

// Retour sur la fiche : les deux dates doivent être dans la frise.
await page.reload({ waitUntil: 'networkidle' })
await page.waitForTimeout(3000)
const apres = await text()

check('l’armateur s’affiche sur la fiche', /Maersk/.test(apres))
check('le conteneur s’affiche sur la fiche', /CSQU3054383/.test(apres))
check('« Arrivée estimée » est affichée', /Arrivée estimée/i.test(apres))
check('« Arrivée réelle » est affichée', /Arrivée réelle/i.test(apres))

/*
 * Le contrôle de position porte sur la SEULE frise.
 *
 * La page nomme « Arrivée » et « Retrait » à trois endroits : les boutons
 * d'étape, le volet maritime, et la frise. Chercher dans toute la page
 * comparerait des occurrences sans rapport. On isole donc la section
 * « Historique » — la barre latérale porte le même mot, mais elle vient
 * avant dans le document, d'où `lastIndexOf`.
 */
const frise = apres.slice(apres.lastIndexOf('Historique'))

const iArrivee = frise.search(/^Arrivée$/mi)
const iEstimee = frise.search(/Arrivée estimée/i)
const iReelle = frise.search(/Arrivée réelle/i)
const iRetrait = frise.search(/^Retrait$/mi)

check('les deux dates suivent l’étape « Arrivée » dans la frise', iArrivee >= 0 && iEstimee > iArrivee,
  `Arrivée@${iArrivee} → estimée@${iEstimee}`)
check('elles précèdent l’étape « Retrait »', iRetrait > iReelle && iReelle > 0,
  `réelle@${iReelle} → Retrait@${iRetrait}`)
check('le suivi du navire est proposé', /Suivre le bateau/i.test(apres))
check('avec le choix de l’armateur', /Ouvrir le suivi de l’armateur/i.test(apres))
await shot('w06-frise-deux-dates')

/* ═══════════ 6. La facture ═════════════════════════════════════════════ */
console.log('\n— 6. Documents —')

check('l’étiquette est toujours proposée', /Étiquette à coller/i.test(apres))
check('la facture est désormais proposée', /Facture/i.test(apres))

await page.getByRole('button', { name: /^Facture$/i }).first().click()
await page.waitForTimeout(1200)
const facture = await text()
check('la facture s’ouvre', /CARGO STAR/.test(facture) && facture.includes(reference ?? '###'))
check('elle porte le conteneur', /CSQU3054383/.test(facture))
await shot('w07-facture')

/* ═══════════ Ce qui existait ne doit pas avoir bougé ═══════════════════ */
console.log('\n— Aucune régression sur l’existant —')

for (const [chemin, attendu] of [
  ['/', /Tableau de bord|Colis/i],
  ['/colisage', /Colisage|Manifeste/i],
  ['/scanner', /Scanner/i],
  ['/suivi', /Suivi/i],
  ['/paiements', /Paiement/i],
  ['/tarifs', /Barème|Tarif/i],
  ['/statuts-par-lot', /lot/i],
  ['/agences', /Agence/i],
  ['/utilisateurs', /Utilisateur|Compte/i],
  ['/historique', /Historique/i],
]) {
  await page.goto(`${FRONT}${chemin}`, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1400)
  const contenu = await text()
  check(`l’écran ${chemin} répond toujours`, attendu.test(contenu) && contenu.length > 200,
    `${contenu.length} caractères`)
}

/* ═══════════ Ménage et bilan ═══════════════════════════════════════════ */
try {
  sql(`DELETE FROM cargo_parcel_events WHERE parcel_id = ${parcelId};
       DELETE FROM cargo_parcels WHERE id = ${parcelId};
       DELETE FROM cargo_activity WHERE reference = '${reference}';
       DELETE FROM cargo_users WHERE email = '${clientMail}';
       DELETE FROM cargo_carriers WHERE nom = '${nomArmateur}';`)
} catch {}

const failed = results.filter((r) => !r.ok)
console.log(`\n${results.length - failed.length}/${results.length} contrôles réussis.`)
if (failed.length) console.log('Échecs :', failed.map((f) => f.label).join(' | '))
console.log(consoleErrors.length ? `\nERREURS CONSOLE (${consoleErrors.length}) :` : '\nAucune erreur console.')
consoleErrors.slice(0, 6).forEach((e) => console.log('  ', e.slice(0, 200)))

await browser.close()
process.exit(failed.length ? 1 : 0)
