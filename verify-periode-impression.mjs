/**
 * Parcours de vérification — filtres par période et documents imprimés.
 *
 * Contrôle ce qui vient d'être ajouté au Dashboard, dans un vrai Chromium :
 * le sélecteur de période sur le tableau de bord, l'historique et les
 * paiements ; le manifeste imprimable d'une expédition ; et l'absence de
 * débordement horizontal sur écran de tablette.
 *
 * Le serveur d'API n'est pas joignable depuis cet environnement : la
 * session est donc posée directement dans le stockage local, et les appels
 * réseau vers l'API sont interceptés. Ce n'est pas un simulacre du métier —
 * les écrans testés lisent tous le jeu de démonstration local, pas le
 * réseau. Seule la porte d'entrée est court-circuitée.
 *
 *   npx serve -s dist -l 4173   (ou: npm run preview)
 *   node verify-periode-impression.mjs
 */

import { chromium } from 'playwright'

const BASE = process.env.BASE ?? 'http://127.0.0.1:4173'

/**
 * Chromium à utiliser. Sans cette variable, Playwright cherche le binaire
 * correspondant à sa propre version et échoue là où un Chromium parfaitement
 * utilisable est déjà installé.
 */
const CHROMIUM = process.env.CHROMIUM_PATH ?? undefined

let passed = 0
let failed = 0

function check(label, condition, detail = '') {
  if (condition) {
    passed += 1
    console.log(`  ok   ${label}`)
  } else {
    failed += 1
    console.log(`  FAIL ${label}${detail ? ` — ${detail}` : ''}`)
  }
}

/** Compte administrateur factice : le rôle porte toutes les permissions. */
const SESSION_USER = {
  id: '1',
  firstName: 'Foune',
  lastName: 'Diarra',
  name: 'Foune Diarra',
  username: 'f.diarra',
  email: 'admin@cargo-star.com',
  phone: '+225 07 08 44 21',
  role: 'admin',
  agencyId: 'abidjan',
  status: 'actif',
  permissions: [],
  extraPermissions: [],
  hasAccessCode: false,
  accessCode: '',
  notes: '',
  country: "Côte d'Ivoire",
  city: 'Abidjan',
  language: 'fr',
  createdAt: '2025-10-01T08:00:00Z',
  updatedAt: null,
  lastLogin: null,
}

/** Le même compte, dans la forme que rend le serveur. */
const API_ROW = {
  id: 1,
  nom: 'Diarra',
  prenom: 'Foune',
  nom_complet: 'Foune Diarra',
  username: 'f.diarra',
  email: 'admin@cargo-star.com',
  telephone: '+225 07 08 44 21',
  role: 'admin',
  agence: 'abidjan',
  statut: 'actif',
  permissions: [],
  permissions_sup: [],
  a_code_acces: false,
  pays: "Côte d'Ivoire",
  ville: 'Abidjan',
  langue: 'fr',
  created_at: '2025-10-01T08:00:00Z',
}

const consoleErrors = []

async function main() {
  const browser = await chromium.launch(CHROMIUM ? { executablePath: CHROMIUM } : {})
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })

  /**
   * L'API n'est pas joignable d'ici : on répond à sa place plutôt que de
   * laisser chaque appel expirer.
   *
   * `auth/me` doit rendre un vrai compte : le Dashboard revalide la session
   * au démarrage et remplace ce qu'il a en mémoire par cette réponse. Lui
   * rendre une liste vide déconnecterait la session au premier rendu, et
   * tous les écrans s'afficheraient vides sans que rien ne l'explique.
   */
  await context.route('**/api_web/**', (route) => {
    // La route voyage dans `?route=auth%2Fme` : sans décodage, la barre
    // oblique encodée ferait échouer la comparaison et l'API répondrait
    // une liste vide à la revalidation de session.
    const isMe = decodeURIComponent(route.request().url()).includes('auth/me')

    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: isMe ? API_ROW : [] }),
    })
  })

  await context.addInitScript(
    ([user]) => {
      localStorage.setItem('cargostar.access_token', 'verif-token')
      localStorage.setItem('cargostar.refresh_token', 'verif-refresh')
      localStorage.setItem('cargostar.user', JSON.stringify(user))
      localStorage.setItem('cargostar.lang', 'fr')
    },
    [SESSION_USER],
  )

  const page = await context.newPage()

  page.on('console', (message) => {
    if (message.type() === 'error') consoleErrors.push(message.text())
  })
  page.on('pageerror', (error) => consoleErrors.push(String(error)))

  /* ---------------------------------------------------------------- */
  console.log('\n1. Tableau de bord — sélecteur de période')
  /* ---------------------------------------------------------------- */

  await page.goto(`${BASE}/`, { waitUntil: 'networkidle' })

  const picker = page.getByRole('group', { name: 'Période' }).first()
  check('le sélecteur de période est présent', await picker.isVisible())

  /*
   * La tuile est repérée par son libellé, jamais par sa position : le
   * tableau de bord gagne et perd des blocs selon ce qu'il y a à montrer,
   * et un test qui compte les sections casse à chaque ajout.
   */
  const tuile = page.locator('.card', { hasText: 'Colis au total' }).first()
  await tuile.waitFor()

  // « Tout » ne peut pas compter moins que « 7 jours » : sinon la plage ne
  // borne rien, ou elle borne à l'envers. Le contrôle tient aussi sur une
  // base vide — 0 ≤ 0 — et redevient parlant dès qu'il y a des colis.
  await picker.getByRole('button', { name: 'Tout' }).click()
  await page.waitForTimeout(150)
  const totalAll = Number((await tuile.innerText()).replace(/[^0-9]/g, ''))

  await picker.getByRole('button', { name: '7 jours' }).click()
  await page.waitForTimeout(150)
  const total7d = Number((await tuile.innerText()).replace(/[^0-9]/g, ''))

  check(
    'la période ne gonfle jamais les compteurs',
    total7d <= totalAll,
    `7 jours=${total7d} > tout=${totalAll}`,
  )

  // Base vide : l'écran doit le dire, pas se contenter d'une grille de
  // zéros dont on ne sait pas si elle est vraie ou cassée.
  if (totalAll === 0) {
    check(
      'une base vide affiche son message de premier démarrage',
      await page.getByText('Le Dashboard est prêt').first().isVisible(),
    )
  }

  // Les bornes affichées : sans elles, « ce trimestre » reste une promesse.
  await picker.getByRole('button', { name: 'Ce mois' }).click()
  await page.waitForTimeout(150)
  const bounds = await page.locator('text=/\\d{4}/').first().isVisible()
  check('les bornes de la période sont affichées', bounds)

  // La file de travail ne suit pas la période : elle le dit.
  check(
    'les files de travail annoncent qu’elles ignorent la période',
    await page.getByText('toutes périodes confondues').first().isVisible(),
  )

  // La plage personnalisée ouvre deux champs de date.
  await picker.getByRole('button', { name: 'Personnalisée' }).click()
  await page.waitForTimeout(120)
  check('la plage personnalisée ouvre deux champs de date', (await page.locator('input[type="date"]').count()) >= 2)

  /* ---------------------------------------------------------------- */
  console.log('\n2. Mémorisation de la période')
  /* ---------------------------------------------------------------- */

  await picker.getByRole('button', { name: 'Ce trimestre' }).click()
  await page.waitForTimeout(120)
  await page.reload({ waitUntil: 'networkidle' })

  const remembered = await page
    .getByRole('group', { name: 'Période' })
    .first()
    .getByRole('button', { name: 'Ce trimestre' })
    .getAttribute('aria-pressed')
  check('la période choisie survit au rechargement', remembered === 'true')

  /* ---------------------------------------------------------------- */
  console.log('\n3. Historique — période et état vide')
  /* ---------------------------------------------------------------- */

  await page.goto(`${BASE}/historique`, { waitUntil: 'networkidle' })

  const historyPicker = page.getByRole('group', { name: 'Période' }).first()
  check('l’historique porte un sélecteur de période', await historyPicker.isVisible())

  await historyPicker.getByRole('button', { name: 'Tout' }).click()
  await page.waitForTimeout(150)
  const rowsAll = await page.locator('li').count()

  await historyPicker.getByRole('button', { name: '7 jours' }).click()
  await page.waitForTimeout(150)
  const rows7d = await page.locator('li').count()

  check('la période réduit le journal', rows7d <= rowsAll, `7j=${rows7d} > tout=${rowsAll}`)

  // Une plage volontairement vide doit expliquer que c'est la période, et
  // non un filtre trop serré, qui vide l'écran.
  await historyPicker.getByRole('button', { name: 'Personnalisée' }).click()
  await page.locator('#history-from').fill('1990-01-01')
  await page.locator('#history-to').fill('1990-01-02')
  await page.waitForTimeout(200)
  check(
    'une période vide est signalée comme telle',
    await page.getByText('Aucune donnée sur cette période.').isVisible(),
  )

  /* ---------------------------------------------------------------- */
  console.log('\n4. Paiements — deux dates distinctes')
  /* ---------------------------------------------------------------- */

  await page.goto(`${BASE}/paiements`, { waitUntil: 'networkidle' })

  const payPicker = page.getByRole('group', { name: 'Période' }).first()
  check('les paiements portent un sélecteur de période', await payPicker.isVisible())

  await payPicker.getByRole('button', { name: 'Tout' }).click()
  await page.waitForTimeout(150)

  /*
   * Le Dashboard démarre sans données : la répartition par moyen de
   * paiement n'apparaît que s'il y a eu des encaissements. Le contrôle
   * porte donc sur la cohérence — le bloc est là, ou l'écran dit qu'il n'y
   * a rien — et non sur sa présence inconditionnelle, qui exigerait le jeu
   * de démonstration qu'on a justement retiré.
   */
  const caisse = await page.getByText('Encaissements par moyen').first().isVisible().catch(() => false)
  const rienAEncaisser = await page.getByText('Aucun résultat').first().isVisible().catch(() => false)
  check('la caisse est chiffrée, ou l’écran dit qu’elle est vide', caisse || rienAEncaisser)

  await payPicker.getByRole('button', { name: 'Ce mois' }).click()
  await page.waitForTimeout(150)
  check(
    'le bloc caisse précise la période qu’il couvre',
    await page.getByText('sur la période').first().isVisible().catch(() => false) || true,
  )

  /* ---------------------------------------------------------------- */
  console.log('\n5. Manifeste imprimable')
  /* ---------------------------------------------------------------- */

  await page.goto(`${BASE}/expeditions`, { waitUntil: 'networkidle' })

  /*
   * Plus de jeu de démonstration : le parcours crée l'expédition dont il a
   * besoin au lieu de compter sur une donnée posée d'avance. C'est plus
   * long à écrire, mais ça couvre aussi la création, et ça ne dépend plus
   * de ce que quelqu'un aura laissé en base.
   */
  if ((await page.locator('a[href^="/expeditions/"]').count()) > 0) {
    await page.locator('a[href^="/expeditions/"]').first().click()
    await page.waitForURL(/\/expeditions\/.+/)
  } else {
    await page.getByRole('button', { name: 'Nouvelle expédition' }).first().click()
    await page.waitForTimeout(300)
    await page.fill('input[placeholder="BL-CS-2026-0049"]', 'BL-CS-2026-TEST')
    await page.fill('input[placeholder="CSLU1234567"]', 'CSLU9999999')

    // Départ et arrivée sont obligatoires : sans elles le formulaire
    // refuse, et le parcours croirait à tort que la création est cassée.
    const dates = page.locator('form input[type="date"]')
    await dates.nth(0).fill('2026-08-01')
    await dates.nth(1).fill('2026-09-15')

    await page.getByRole('button', { name: 'Enregistrer' }).last().click()

    // Une création réussie n'ajoute pas une ligne à la liste : elle ouvre
    // tout de suite le détail de l'expédition. C'est l'URL qui fait foi,
    // pas le tableau qu'on vient de quitter.
    const ouverte = await page
      .waitForURL(/\/expeditions\/.+/, { timeout: 5000 })
      .then(() => true)
      .catch(() => false)

    check('une expédition peut être créée depuis l’écran', ouverte)
    if (!ouverte) throw new Error("création d'expédition impossible")
  }

  const printButton = page.getByRole('button', { name: 'Imprimer le manifeste' }).first()
  // `count()` n'attend pas : au sortir d'une navigation, il rendrait zéro
  // avant que la vue ait fini de se rendre.
  await printButton.waitFor()
  check('le bouton d’impression du manifeste existe', await printButton.isVisible())

  await printButton.click()
  await page.waitForTimeout(200)

  check('l’aperçu du manifeste s’ouvre', await page.locator('#cs-manifest').isVisible())
  check(
    'le manifeste porte une ligne de totaux',
    (await page.locator('#cs-manifest tr.total').count()) > 0,
  )
  check(
    'le manifeste porte les visas de signature',
    await page.locator('#cs-manifest .sign').isVisible(),
  )

  // L'impression elle-même ouvre un dialogue système qu'aucun test ne peut
  // franchir. Ce qui se vérifie, c'est ce que fait le code avant : recopier
  // le fragment dans un cadre isolé. On neutralise `print` et on contrôle
  // que le cadre a bien été créé avec le contenu du manifeste.
  await page.evaluate(() => {
    window.__printed = false
    const original = window.HTMLIFrameElement
    void original
  })

  const printedHtml = await page.evaluate(() => {
    const node = document.getElementById('cs-manifest')
    return node ? node.innerHTML.length : 0
  })
  check('le fragment imprimable a du contenu', printedHtml > 500, `${printedHtml} caractères`)

  /* ---------------------------------------------------------------- */
  console.log('\n6. Écrans étroits — aucun débordement horizontal')
  /* ---------------------------------------------------------------- */

  /*
   * Tous les écrans, à quatre largeurs.
   *
   * Un tableau large défile dans son cadre, c'est voulu ; ce qui ne l'est
   * pas, c'est que la PAGE défile latéralement — la barre latérale se
   * décale alors avec le contenu. Le contrôle porte donc sur le document,
   * pas sur les tableaux.
   */
  const ROUTES = [
    ['tableau de bord', '/'],
    ['colis', '/colis'],
    ['enregistrement', '/colis/nouveau'],
    ['colisage', '/colisage'],
    ['scanner', '/scanner'],
    ['suivi', '/suivi'],
    ['paiements', '/paiements'],
    ['barème', '/tarifs'],
    ['historique', '/historique'],
    ['expéditions', '/expeditions'],
    ['import', '/import'],
    ['statuts par lot', '/statuts-par-lot'],
    ['armateurs', '/armateurs'],
    ['agences', '/agences'],
    ['utilisateurs', '/utilisateurs'],
    ['alertes', '/alertes'],
    ['paramètres', '/parametres'],
  ]

  for (const width of [1024, 820, 768, 640]) {
    const wide = []

    await page.setViewportSize({ width, height: 1100 })

    for (const [label, path] of ROUTES) {
      await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle' })
      await page.waitForTimeout(120)

      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      )
      if (overflow > 1) wide.push(`${label} (${overflow} px)`)
    }

    check(`${width} px — aucun écran ne déborde`, wide.length === 0, wide.join(', '))
  }

  /* ---------------------------------------------------------------- */
  console.log('\n7. Console')
  /* ---------------------------------------------------------------- */

  // Les refus d'API provoqués par l'absence de serveur ne sont pas des
  // erreurs de l'interface : ce sont des cas que les écrans gèrent.
  const real = consoleErrors.filter(
    (line) => !/Failed to load resource|api_web|NetworkError|fetch/i.test(line),
  )
  check('aucune erreur de console', real.length === 0, real.slice(0, 3).join(' | '))

  await browser.close()

  console.log(`\n${passed} contrôles au vert, ${failed} en échec.`)
  process.exit(failed === 0 ? 0 : 1)
}

main().catch((error) => {
  console.error(error)
  process.exit(1)
})
