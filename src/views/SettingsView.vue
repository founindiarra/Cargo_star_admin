<script setup>
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import { agencyById } from '@/data/agencies'
import { LANGUAGES, setLocale } from '@/i18n'
import { ROLE_PERMISSIONS } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useAgenciesStore } from '@/stores/agencies'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'
import { useUsersStore } from '@/stores/users'

const { t, locale } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const shipments = useShipmentsStore()
const parcels = useParcelsStore()
const agencies = useAgenciesStore()
const users = useUsersStore()

const THEMES = [
  { value: 'light', labelKey: 'settings.themeLight' },
  { value: 'dark', labelKey: 'settings.themeDark' },
  { value: 'system', labelKey: 'settings.themeSystem' },
]

function resetData() {
  shipments.resetData()
  parcels.resetData()
  agencies.resetData()

  // Les comptes ne sont pas des données de démonstration : ils vivent en
  // base. On les relit depuis l'API plutôt que de les réinitialiser.
  users.load()
  ui.notify(t('settings.resetDone'))
}
</script>

<template>
  <div class="grid gap-4 lg:grid-cols-2">
    <!-- Compte -->
    <section class="card p-4">
      <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('settings.account') }}</h3>

      <div class="mt-3 flex items-center gap-3">
        <span
          class="grid size-12 shrink-0 place-items-center rounded-xl text-sm font-bold text-white"
          :style="{ background: 'var(--color-navy-800)' }"
          aria-hidden="true">
          {{ auth.user?.name.split(' ').slice(0, 2).map((part) => part[0]).join('') }}
        </span>
        <div class="min-w-0">
          <p class="truncate text-sm font-bold text-[var(--text-primary)]">{{ auth.user?.name }}</p>
          <p class="truncate text-xs text-[var(--text-muted)]">{{ auth.user?.email }}</p>
          <p class="mt-1 text-[11px] text-[var(--text-secondary)]">
            {{ t(`role.${auth.role}`) }} · {{ agencyById(auth.user?.agencyId)?.city }}
          </p>
        </div>
      </div>

      <p class="mt-4 mb-2 text-xs font-semibold text-[var(--text-secondary)]">
        {{ t('users.permissions') }}
      </p>
      <ul class="flex flex-wrap gap-1.5">
        <li
          v-for="permission in ROLE_PERMISSIONS[auth.role] ?? []"
          :key="permission"
          class="rounded-full border px-2 py-0.5 text-[11px]"
          :style="{
            borderColor: 'var(--border-subtle)',
            background: 'var(--surface-2)',
            color: 'var(--text-secondary)',
          }">
          {{ t(`permission.${permission}`) }}
        </li>
      </ul>
    </section>

    <!-- Apparence -->
    <section class="card p-4">
      <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('settings.subtitle') }}</h3>

      <p class="mt-4 mb-2 text-xs font-semibold text-[var(--text-secondary)]">
        {{ t('settings.language') }}
      </p>
      <div class="flex flex-wrap gap-2">
        <button
          v-for="language in LANGUAGES"
          :key="language.code"
          type="button"
          class="flex h-10 items-center gap-2 rounded-lg border px-3 text-sm transition-colors"
          :style="{
            borderColor: language.code === locale ? 'var(--color-navy-800)' : 'var(--border-strong)',
            background: language.code === locale ? 'var(--surface-3)' : 'transparent',
            fontWeight: language.code === locale ? 700 : 400,
          }"
          @click="setLocale(language.code)">
          <span aria-hidden="true">{{ language.flag }}</span>
          {{ language.label }}
        </button>
      </div>

      <p class="mt-5 mb-2 text-xs font-semibold text-[var(--text-secondary)]">
        {{ t('settings.theme') }}
      </p>
      <div class="flex flex-wrap gap-2">
        <button
          v-for="theme in THEMES"
          :key="theme.value"
          type="button"
          class="h-10 rounded-lg border px-3 text-sm transition-colors"
          :style="{
            borderColor: ui.theme === theme.value ? 'var(--color-navy-800)' : 'var(--border-strong)',
            background: ui.theme === theme.value ? 'var(--surface-3)' : 'transparent',
            fontWeight: ui.theme === theme.value ? 700 : 400,
          }"
          @click="ui.setTheme(theme.value)">
          {{ t(theme.labelKey) }}
        </button>
      </div>
    </section>

    <!-- Données de démonstration -->
    <section class="card p-4 lg:col-span-2">
      <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('settings.dangerZone') }}</h3>
      <p class="mt-1 max-w-2xl text-xs text-[var(--text-muted)]">{{ t('settings.resetDataHint') }}</p>

      <BaseButton variant="outline" size="sm" class="mt-3" @click="resetData">
        {{ t('settings.resetData') }}
      </BaseButton>
    </section>
  </div>
</template>
