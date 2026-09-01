<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'

import logoUrl from '@/assets/cargo-star-logo.png'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

/**
 * Navigation principale.
 *
 * Même langage visuel que l'écran de connexion : dégradé bleu marine
 * constant dans les deux thèmes, logo réel, accent doré. La barre latérale
 * est la seule surface de l'application qui reste bleue quel que soit le
 * thème — c'est ce qui ancre la marque pendant qu'on travaille.
 *
 * Les entrées qu'un rôle n'a pas le droit d'ouvrir ne sont pas affichées
 * grisées : elles disparaissent. Un menu qui montre des portes fermées
 * fait perdre du temps.
 */
const { t } = useI18n()
const route = useRoute()
const auth = useAuthStore()
const ui = useUiStore()

const SECTIONS = [
  {
    titleKey: 'nav.sectionOperations',
    items: [
      {
        name: 'dashboard',
        labelKey: 'nav.dashboard',
        icon: 'M4 13h6V4H4v9Zm0 7h6v-5H4v5Zm10 0h6v-9h-6v9Zm0-16v5h6V4h-6Z',
      },
      {
        name: 'parcels',
        labelKey: 'nav.parcels',
        icon: 'M4 8h16v12H4V8Zm0 0 2-4h12l2 4M9 12h6',
      },
      {
        name: 'shipments',
        labelKey: 'nav.shipments',
        icon: 'M3 8h13v9H3V8Zm13 3h3.5l1.5 3v3h-5v-6ZM6.5 20a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Zm11 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z',
      },
      {
        name: 'batch',
        labelKey: 'nav.batch',
        permission: 'batch.apply',
        icon: 'M4 6h16M4 12h16M4 18h9m4 2 2 2 4-4',
      },
      {
        name: 'import',
        labelKey: 'nav.import',
        permission: 'import.run',
        icon: 'M12 3v11m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2',
      },
    ],
  },
  {
    titleKey: 'nav.sectionFinance',
    items: [
      {
        name: 'payments',
        labelKey: 'nav.payments',
        permission: 'payment.record',
        icon: 'M3 7h18v10H3V7Zm0 4h18M7 15h3',
      },
      {
        name: 'tariffs',
        labelKey: 'nav.tariffs',
        icon: 'M4 9h16M9 4v16M6 15h1.5M14 15h4',
      },
    ],
  },
  {
    titleKey: 'nav.sectionNetwork',
    items: [
      {
        // Les armateurs voisinent les agences : ce sont les deux
        // référentiels du réseau, l'un à terre, l'autre en mer.
        name: 'carriers',
        labelKey: 'nav.carriers',
        icon: 'M3 17h18l-2 4H5l-2-4Zm2-2V9h14v6M9 9V6h6v3M12 3v3',
      },
      {
        name: 'agencies',
        labelKey: 'nav.agencies',
        icon: 'M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z',
      },
      {
        // Les clients avant le personnel : ce sont eux qu'on regarde le
        // matin, et le personnel qu'on administre une fois par mois.
        name: 'clients',
        labelKey: 'nav.clients',
        permission: 'user.view',
        icon: 'M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9.5 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.87',
      },
      {
        name: 'claims',
        labelKey: 'nav.claims',
        permission: 'claim.view',
        icon: 'M12 9v4m0 4h.01M10.3 3.9 2.5 17a2 2 0 0 0 1.7 3h15.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z',
      },
      {
        name: 'users',
        labelKey: 'nav.users',
        permission: 'user.view',
        icon: 'M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM21 19v-1.5a4 4 0 0 0-3-3.87M16 4.13a4 4 0 0 1 0 7.75',
      },
      {
        /**
         * Même page que « Utilisateurs », filtrée sur le rôle. Il n'existe
         * pas d'écran « agents » séparé : un agent est un utilisateur, et
         * lui en fabriquer un second effacerait ce principe.
         */
        name: 'users',
        key: 'agents',
        query: { role: 'agent' },
        labelKey: 'nav.agents',
        permission: 'user.view',
        icon: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8a7 7 0 0 1 14 0',
      },
      {
        name: 'notifications',
        labelKey: 'nav.notifications',
        icon: 'M6 8a6 6 0 1 1 12 0c0 5 2 6 2 6H4s2-1 2-6Zm4 10a2 2 0 0 0 4 0',
      },
      {
        name: 'history',
        labelKey: 'nav.history',
        icon: 'M12 8v4l3 2M3.5 12a8.5 8.5 0 1 0 2.6-6.1M6 4v3.5h3.5',
      },
      {
        name: 'settings',
        labelKey: 'nav.settings',
        icon: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm8-3a8 8 0 0 0-.14-1.5l2-1.5-2-3.46-2.36 1a8 8 0 0 0-2.6-1.5L14.5 2h-5l-.4 2.54a8 8 0 0 0-2.6 1.5l-2.36-1L2.14 8.5l2 1.5A8 8 0 0 0 4 12c0 .51.05 1.01.14 1.5l-2 1.5 2.5 3.46 2.36-1a8 8 0 0 0 2.6 1.5l.4 2.54h5l.4-2.54a8 8 0 0 0 2.6-1.5l2.36 1 2.5-3.46-2-1.5c.09-.49.14-.99.14-1.5Z',
      },
    ],
  },
]

/** Sections filtrées par les droits du rôle courant. */
const sections = computed(() =>
  SECTIONS.map((section) => ({
    ...section,
    items: section.items.filter((item) => !item.permission || auth.allowed(item.permission)),
  })).filter((section) => section.items.length > 0),
)

/** Une fiche reste rattachée à sa liste : le menu ne se désélectionne pas. */
const FAMILIES = {
  shipments: ['shipments', 'shipment-detail'],
  parcels: ['parcels', 'parcel-detail', 'parcel-new'],
}

/**
 * Deux entrées peuvent viser la même route : « Utilisateurs » et
 * « Agents ». C'est le filtre de rôle porté par l'URL qui les départage,
 * sinon les deux s'allumeraient ensemble.
 */
function isActive(item) {
  const family = FAMILIES[item.name]
  const onRoute = family ? family.includes(route.name) : route.name === item.name

  if (!onRoute) return false
  if (item.name !== 'users') return true

  return (route.query.role ?? '') === (item.query?.role ?? '')
}
</script>

<template>
  <!-- Voile d'arrière-plan sur mobile -->
  <div
    v-if="ui.sidebarOpen"
    class="fixed inset-0 z-30 bg-navy-950/60 lg:hidden"
    @click="ui.closeSidebar()"
    aria-hidden="true" />

  <aside
    class="cs-rail"
    :class="ui.sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'">
    <!-- Marque -->
    <RouterLink :to="{ name: 'dashboard' }" class="cs-brand" @click="ui.closeSidebar()">
      <img :src="logoUrl" width="512" height="512" class="cs-logo" alt="" />
      <span class="min-w-0">
        <span class="cs-name">CARGO STAR</span>
        <span class="cs-role">{{ t('app.backoffice') }}</span>
      </span>
    </RouterLink>

    <nav class="cs-nav">
      <div v-for="section in sections" :key="section.titleKey" class="cs-section">
        <p class="cs-section-title">{{ t(section.titleKey) }}</p>

        <ul>
          <li v-for="item in section.items" :key="item.key ?? item.name">
            <RouterLink
              :to="{ name: item.name, query: item.query }"
              class="cs-item"
              :class="{ 'cs-item--on': isActive(item) }"
              @click="ui.closeSidebar()">
              <!--
                Le repère de page courante est doré, pas rouge. Le rouge de
                la charte signale un retard, un impayé, une suppression :
                s'il sert aussi à dire « vous êtes ici », il ne veut plus
                rien dire. Le doré vient du logo et ne porte aucun état.
              -->
              <span class="cs-mark" aria-hidden="true" />

              <svg class="cs-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path
                  :d="item.icon"
                  stroke="currentColor"
                  stroke-width="1.7"
                  stroke-linecap="round"
                  stroke-linejoin="round" />
              </svg>

              <span class="truncate">{{ t(item.labelKey) }}</span>
            </RouterLink>
          </li>
        </ul>
      </div>
    </nav>

    <p class="cs-foot">{{ t('app.tagline') }}</p>
  </aside>
</template>

<style scoped>
.cs-rail {
  --cs-gold: #f5b301;

  position: fixed;
  inset: 0 auto 0 0;
  z-index: 40;
  display: flex;
  flex-direction: column;
  width: 16rem;
  transition: transform 0.2s ease;
  /* Le même dégradé que l'écran de connexion, redressé à la verticale.
     Il ne suit pas le thème : la barre latérale est le repère de marque,
     elle reste bleu marine que l'écran soit clair ou sombre. */
  background: linear-gradient(180deg, #1e3a8a 0%, #182c6f 45%, #101d4d 100%);
}

/* --------------------------------- Marque ------------------------------- */

.cs-brand {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 1.125rem 1rem;
  border-bottom: 1px solid rgb(255 255 255 / 0.08);
}

.cs-logo {
  width: 42px;
  height: 42px;
  flex-shrink: 0;
  /* Même arrondi qu'à la connexion : sans lui, le coin franc du fichier
     se voit sur le dégradé. */
  border-radius: 12px;
  box-shadow:
    0 0 0 1px rgb(255 255 255 / 0.12),
    0 6px 16px rgb(4 10 32 / 0.5);
}

.cs-name {
  display: block;
  font-size: 0.9375rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #fff;
}

.cs-role {
  display: block;
  margin-top: 1px;
  font-size: 0.625rem;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--cs-gold);
}

/* ------------------------------- Navigation ----------------------------- */

.cs-nav {
  flex: 1;
  overflow-y: auto;
  /* Une marge basse généreuse : sans elle, la dernière entrée du menu
     se coupe net contre le pied et donne l'impression d'un écran tronqué
     plutôt que d'une liste qui défile. */
  padding: 0.875rem 0.625rem 1.5rem;
}

.cs-section + .cs-section {
  margin-top: 1.25rem;
  padding-top: 1rem;
  border-top: 1px solid rgb(255 255 255 / 0.07);
}

.cs-section-title {
  padding: 0 0.625rem 0.5rem;
  font-size: 0.625rem;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: rgb(255 255 255 / 0.42);
}

.cs-item {
  display: flex;
  align-items: center;
  gap: 0.625rem;
  /* 42 px : une entrée de menu se clique aussi au doigt sur la tablette
     de l'entrepôt, pas seulement à la souris. */
  height: 42px;
  padding-right: 0.75rem;
  border-radius: 10px;
  font-size: 0.875rem;
  font-weight: 500;
  color: rgb(255 255 255 / 0.74);
  transition:
    background-color 0.15s ease,
    color 0.15s ease;
}

.cs-item:hover {
  background: rgb(255 255 255 / 0.07);
  color: #fff;
}

.cs-mark {
  width: 3px;
  height: 20px;
  flex-shrink: 0;
  margin-left: 4px;
  border-radius: 999px;
  background: transparent;
  transition: background-color 0.15s ease;
}

.cs-icon {
  width: 18px;
  height: 18px;
  flex-shrink: 0;
}

.cs-item--on {
  background: rgb(255 255 255 / 0.13);
  color: #fff;
  font-weight: 600;
}

.cs-item--on .cs-mark {
  background: var(--cs-gold);
}

/* ---------------------------------- Pied -------------------------------- */

.cs-foot {
  padding: 0.875rem 1rem 1.125rem;
  border-top: 1px solid rgb(255 255 255 / 0.07);
  font-size: 0.5625rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  white-space: nowrap;
  /* 55 % de blanc : en dessous, la ligne passe sous le seuil de contraste
     sur le bas du dégradé. */
  color: rgb(255 255 255 / 0.55);
}

/* La barre de défilement du menu ne doit pas trancher sur le bleu. */
.cs-nav::-webkit-scrollbar {
  width: 6px;
}
.cs-nav::-webkit-scrollbar-thumb {
  background: rgb(255 255 255 / 0.16);
  border-radius: 3px;
  border: 0;
}
.cs-nav::-webkit-scrollbar-track {
  background: transparent;
}
</style>
