<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import { LANGUAGES, setLocale } from '@/i18n'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const ui = useUiStore()

const menuOpen = ref(false)
const langOpen = ref(false)
const wrapper = ref(null)

const title = computed(() => (route.meta.titleKey ? t(route.meta.titleKey) : ''))

const initials = computed(() =>
  (auth.user?.name ?? '?')
    .split(' ')
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join(''),
)

const currentLang = computed(() => LANGUAGES.find((l) => l.code === locale.value) ?? LANGUAGES[0])

function choose(code) {
  setLocale(code)
  langOpen.value = false
}

function signOut() {
  auth.signOut()
  menuOpen.value = false
  router.push({ name: 'login' })
}

/** Un clic ailleurs referme les menus déroulants. */
function onClickOutside(event) {
  if (wrapper.value && !wrapper.value.contains(event.target)) {
    menuOpen.value = false
    langOpen.value = false
  }
}

onMounted(() => document.addEventListener('click', onClickOutside))
onBeforeUnmount(() => document.removeEventListener('click', onClickOutside))
</script>

<template>
  <header
    ref="wrapper"
    class="sticky top-0 z-20 flex h-[70px] items-center gap-3 border-b px-4 lg:px-6"
    :style="{
      background: 'var(--surface-1)',
      borderColor: 'var(--border-subtle)',
      boxShadow: '0 1px 2px rgb(13 22 56 / 0.04)',
    }">
    <button
      type="button"
      class="grid size-10 place-items-center rounded-xl border lg:hidden"
      :style="{ borderColor: 'var(--border-strong)' }"
      @click="ui.toggleSidebar()">
      <span class="sr-only">Menu</span>
      <svg class="size-5" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
      </svg>
    </button>

    <div class="min-w-0 flex-1">
      <h1 class="truncate text-lg font-extrabold tracking-tight text-[var(--text-primary)]">{{ title }}</h1>
      <p v-if="auth.agency" class="truncate text-[11px] text-[var(--text-muted)]">
        {{ auth.seesWholeNetwork ? t('agency.all') : `${auth.agency.city} · ${auth.agency.country}` }}
      </p>
    </div>

    <!-- Langue : l'application sert des équipes chinoises, turques et
         ouest-africaines, le sélecteur reste toujours à portée. -->
    <div class="relative">
      <button
        type="button"
        class="flex h-10 items-center gap-1.5 rounded-xl border px-3 text-sm font-medium transition-colors hover:bg-[var(--surface-3)]"
        :style="{ borderColor: 'var(--border-strong)' }"
        @click="langOpen = !langOpen; menuOpen = false">
        <span aria-hidden="true">{{ currentLang.flag }}</span>
        <span class="hidden sm:inline">{{ currentLang.label }}</span>
      </button>

      <ul
        v-if="langOpen"
        class="animate-in absolute right-0 top-12 w-48 overflow-hidden rounded-xl border py-1"
        :style="{
          background: 'var(--surface-1)',
          borderColor: 'var(--border-subtle)',
          boxShadow: '0 14px 36px rgb(13 22 56 / 0.16)',
        }">
        <li v-for="language in LANGUAGES" :key="language.code">
          <button
            type="button"
            class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm transition-colors hover:bg-[var(--surface-3)]"
            :style="{ fontWeight: language.code === locale ? 700 : 400 }"
            @click="choose(language.code)">
            <span aria-hidden="true">{{ language.flag }}</span>
            {{ language.label }}
          </button>
        </li>
      </ul>
    </div>

    <!-- Compte -->
    <div class="relative">
      <button
        type="button"
        class="flex h-10 items-center gap-2 rounded-xl border pl-1.5 pr-3 transition-colors hover:bg-[var(--surface-3)]"
        :style="{ borderColor: 'var(--border-strong)' }"
        @click="menuOpen = !menuOpen; langOpen = false">
        <span
          class="grid size-7 place-items-center rounded-lg text-[11px] font-bold text-white"
          :style="{ background: 'var(--color-navy-800)' }"
          aria-hidden="true">
          {{ initials }}
        </span>
        <span class="hidden max-w-[10rem] truncate text-sm sm:inline">{{ auth.user?.name }}</span>
      </button>

      <div
        v-if="menuOpen"
        class="animate-in absolute right-0 top-12 w-64 overflow-hidden rounded-xl border"
        :style="{
          background: 'var(--surface-1)',
          borderColor: 'var(--border-subtle)',
          boxShadow: '0 14px 36px rgb(13 22 56 / 0.16)',
        }">
        <div class="border-b px-3 py-3" :style="{ borderColor: 'var(--border-subtle)' }">
          <p class="truncate text-sm font-bold text-[var(--text-primary)]">{{ auth.user?.name }}</p>
          <p class="truncate text-[11px] text-[var(--text-muted)]">{{ auth.user?.email }}</p>
          <p class="mt-1.5 inline-flex rounded px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide"
             :style="{ background: 'var(--surface-3)', color: 'var(--text-secondary)' }">
            {{ t(`role.${auth.role}`) }}
          </p>
        </div>

        <button
          type="button"
          class="flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm font-medium transition-colors hover:bg-[var(--surface-3)]"
          :style="{ color: 'var(--state-critical)' }"
          @click="signOut">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
              d="M15 17v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7a2 2 0 0 1 2 2v2m3 5H9m9 0-3-3m3 3-3 3"
              stroke="currentColor"
              stroke-width="1.7"
              stroke-linecap="round"
              stroke-linejoin="round" />
          </svg>
          {{ t('auth.signOut') }}
        </button>
      </div>
    </div>
  </header>
</template>
