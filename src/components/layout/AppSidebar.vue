<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'

import BrandMark from './BrandMark.vue'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

/**
 * Navigation principale.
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
        name: 'packing',
        labelKey: 'nav.packing',
        icon: 'M4 5h16M4 10h16M4 15h16M4 20h10',
      },
      {
        name: 'scan',
        labelKey: 'nav.scan',
        icon: 'M4 9V6a2 2 0 0 1 2-2h3M15 4h3a2 2 0 0 1 2 2v3M20 15v3a2 2 0 0 1-2 2h-3M9 20H6a2 2 0 0 1-2-2v-3M7 12h10',
      },
      {
        name: 'tracking',
        labelKey: 'nav.tracking',
        icon: 'M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z',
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
    class="fixed inset-0 z-30 bg-navy-950/50 lg:hidden"
    @click="ui.closeSidebar()"
    aria-hidden="true" />

  <aside
    class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col transition-transform duration-200 lg:translate-x-0"
    :class="ui.sidebarOpen ? 'translate-x-0' : '-translate-x-full'"
    :style="{ background: 'var(--nav-bg)' }">
    <div class="flex items-center gap-3 px-4 py-5">
      <BrandMark :size="38" inverse />
      <div class="min-w-0">
        <p class="truncate text-sm font-extrabold tracking-wide text-white">CARGO STAR</p>
        <p class="truncate text-[11px]" :style="{ color: 'var(--nav-text)' }">
          {{ t('app.backoffice') }}
        </p>
      </div>
    </div>

    <nav class="flex-1 overflow-y-auto px-3 pb-4">
      <div v-for="section in sections" :key="section.titleKey" class="mb-5">
        <p
          class="px-2 pb-2 text-[10px] font-bold uppercase tracking-[0.12em]"
          :style="{ color: 'var(--nav-text)', opacity: 0.65 }">
          {{ t(section.titleKey) }}
        </p>

        <ul class="space-y-0.5">
          <li v-for="item in section.items" :key="item.key ?? item.name">
            <RouterLink
              :to="{ name: item.name, query: item.query }"
              class="flex items-center gap-3 rounded-lg px-2.5 py-2 text-sm font-medium transition-colors"
              :style="{
                background: isActive(item) ? 'var(--nav-active-bg)' : 'transparent',
                color: isActive(item) ? 'var(--nav-text-active)' : 'var(--nav-text)',
              }"
              @click="ui.closeSidebar()">
              <!-- Le trait rouge marque la page courante : la charte veut le
                   rouge sur les accents, pas sur les grandes surfaces. -->
              <span
                class="h-5 w-0.5 shrink-0 rounded-full transition-colors"
                :style="{ background: isActive(item) ? '#DC2626' : 'transparent' }"
                aria-hidden="true" />

              <svg class="size-[18px] shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true">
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

    <div class="px-4 pb-4 text-[10px]" :style="{ color: 'var(--nav-text)', opacity: 0.6 }">
      <p>{{ t('app.tagline') }}</p>
      <p class="mt-0.5">v1.0 · {{ t('auth.demoNotice') }}</p>
    </div>
  </aside>
</template>
