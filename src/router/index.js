import { createRouter, createWebHistory } from 'vue-router'

import { useAuthStore } from '@/stores/auth'

/**
 * Routes du back-office.
 *
 * `meta.permission` porte le droit exigé : la garde s'en sert pour rediriger
 * un agent qui tenterait d'ouvrir la gestion des comptes en tapant l'URL.
 * Les vues sont chargées à la demande — l'écran de connexion n'a pas besoin
 * d'embarquer le lecteur de fichiers Excel.
 */
const routes = [
  {
    path: '/connexion',
    name: 'login',
    component: () => import('@/views/LoginView.vue'),
    meta: { public: true, layout: 'blank' },
  },
  {
    path: '/',
    name: 'dashboard',
    component: () => import('@/views/DashboardView.vue'),
    meta: { titleKey: 'nav.dashboard' },
  },
  /* ------------------------------------------------------------------ */
  /*  Colis — l'objet que le client suit, distinct du conteneur          */
  /* ------------------------------------------------------------------ */
  {
    path: '/colis',
    name: 'parcels',
    component: () => import('@/views/ParcelsView.vue'),
    meta: { titleKey: 'nav.parcels' },
  },
  {
    // Avant `/colis/:id`, sinon « nouveau » serait pris pour un identifiant.
    path: '/colis/nouveau',
    name: 'parcel-new',
    component: () => import('@/views/ParcelNewView.vue'),
    meta: { titleKey: 'parcels.createTitle', permission: 'parcel.create' },
  },
  {
    /*
     * Ouverture d'un colis par sa RÉFÉRENCE.
     *
     * C'est l'adresse encodée dans le QR Code de l'étiquette : un téléphone
     * qui scanne le carton arrive ici, et la vue redirige vers la fiche.
     * Le chemin est court exprès — il finit imprimé sur une étiquette de
     * cinq centimètres, où chaque caractère de plus densifie la mire.
     */
    path: '/c/:reference',
    name: 'parcel-by-reference',
    component: () => import('@/views/ParcelResolveView.vue'),
    meta: { titleKey: 'nav.parcels' },
    props: true,
  },
  {
    path: '/colis/:id',
    name: 'parcel-detail',
    component: () => import('@/views/ParcelDetailView.vue'),
    meta: { titleKey: 'nav.parcels' },
    props: true,
  },
  {
    // Journal en lecture seule : l'encaissement se fait sur la fiche du
    // colis, là où le solde et le destinataire sont sous les yeux.
    path: '/paiements',
    name: 'payments',
    component: () => import('@/views/PaymentsView.vue'),
    meta: { titleKey: 'nav.payments', permission: 'payment.record' },
  },
  {
    // Pas de garde : le barème se consulte pour annoncer un prix au
    // comptoir. Seule la modification exige `tariffs.edit`, et l'écran
    // s'en charge lui-même.
    path: '/tarifs',
    name: 'tariffs',
    component: () => import('@/views/TariffsView.vue'),
    meta: { titleKey: 'nav.tariffs' },
  },
  {
    path: '/historique',
    name: 'history',
    component: () => import('@/views/HistoryView.vue'),
    meta: { titleKey: 'nav.history' },
  },
  {
    path: '/expeditions',
    name: 'shipments',
    component: () => import('@/views/ShipmentsView.vue'),
    meta: { titleKey: 'nav.shipments' },
  },
  {
    path: '/expeditions/:id',
    name: 'shipment-detail',
    component: () => import('@/views/ShipmentDetailView.vue'),
    meta: { titleKey: 'nav.shipments' },
    props: true,
  },
  {
    path: '/import',
    name: 'import',
    component: () => import('@/views/ImportView.vue'),
    meta: { titleKey: 'nav.import', permission: 'import.run' },
  },
  {
    path: '/statuts-par-lot',
    name: 'batch',
    component: () => import('@/views/BatchView.vue'),
    meta: { titleKey: 'nav.batch', permission: 'batch.apply' },
  },
  {
    /*
     * Pas de garde de route : la liste des armateurs se consulte comme le
     * barème — pour savoir chez qui part un conteneur. Seuls
     * l'enregistrement et le retrait exigent `carrier.manage`, et l'écran
     * s'en charge lui-même.
     */
    path: '/armateurs',
    name: 'carriers',
    component: () => import('@/views/CarriersView.vue'),
    meta: { titleKey: 'nav.carriers' },
  },
  {
    path: '/agences',
    name: 'agencies',
    component: () => import('@/views/AgenciesView.vue'),
    meta: { titleKey: 'nav.agencies' },
  },
  {
    /*
     * Les CLIENTS, à ne pas confondre avec « Utilisateurs » juste en
     * dessous : celle-là administre le personnel, celle-ci répond à une
     * question commerciale — qui s'est inscrit, qui revient, qui doit.
     */
    path: '/clients',
    name: 'clients',
    component: () => import('@/views/ClientsView.vue'),
    meta: { titleKey: 'nav.clients', permission: 'user.view' },
  },
  {
    path: '/reclamations',
    name: 'claims',
    component: () => import('@/views/ClaimsView.vue'),
    meta: { titleKey: 'nav.claims', permission: 'claim.view' },
  },
  {
    path: '/utilisateurs',
    name: 'users',
    component: () => import('@/views/UsersView.vue'),
    meta: { titleKey: 'nav.users', permission: 'user.view' },
  },
  {
    path: '/alertes',
    name: 'notifications',
    component: () => import('@/views/NotificationsView.vue'),
    meta: { titleKey: 'nav.notifications' },
  },
  {
    path: '/parametres',
    name: 'settings',
    component: () => import('@/views/SettingsView.vue'),
    meta: { titleKey: 'nav.settings' },
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: { name: 'dashboard' },
  },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior(to, from, saved) {
    return saved ?? { top: 0 }
  },
})

router.beforeEach((to) => {
  const auth = useAuthStore()

  if (to.meta.public) {
    // Déjà connecté : inutile de repasser par le formulaire.
    return auth.isAuthenticated ? { name: 'dashboard' } : true
  }

  if (!auth.isAuthenticated) {
    return { name: 'login', query: { suite: to.fullPath } }
  }

  if (to.meta.permission && !auth.allowed(to.meta.permission)) {
    return { name: 'dashboard' }
  }

  return true
})

export default router
