<script setup>
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { formatCbm, formatMoney, formatNumber } from '@/lib/format'
import { useAgenciesStore } from '@/stores/agencies'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'
import { useUsersStore } from '@/stores/users'

/**
 * Réseau d'agences.
 *
 * Chaque carte porte ce que l'agence traite réellement — colis, expéditions
 * ouvertes, volume, comptes rattachés — calculé sur le périmètre visible
 * par la session, pas sur le réseau entier.
 */
const { t, locale } = useI18n()
const auth = useAuthStore()
const store = useAgenciesStore()
const shipments = useShipmentsStore()
const parcels = useParcelsStore()
const users = useUsersStore()
const ui = useUiStore()

const canManage = computed(() => auth.allowed('agency.manage'))

const query = ref('')

/** Ce qui rattache une agence : sert aux compteurs et au refus de suppression. */
function usageOf(agencyId) {
  const involvedShipments = shipments.visible.filter(
    (shipment) => shipment.originAgencyId === agencyId || shipment.destAgencyId === agencyId,
  )
  const involvedParcels = parcels.visible.filter(
    (parcel) => parcel.originAgencyId === agencyId || parcel.destinationAgencyId === agencyId,
  )

  return {
    shipments: involvedShipments.length,
    openShipments: involvedShipments.filter((shipment) => shipment.status !== 'collected').length,
    volume: involvedShipments.reduce((sum, shipment) => sum + shipment.totalCbm, 0),
    parcels: involvedParcels.length,
    revenue: involvedParcels.reduce((sum, parcel) => sum + parcel.pricing.total, 0),
    users: users.byAgency(agencyId).length,
  }
}

const cards = computed(() =>
  store.search(query.value).map((agency) => ({ ...agency, usage: usageOf(agency.id) })),
)

/* ---------------------------------------------------------------- */
/*  Création et modification                                         */
/* ---------------------------------------------------------------- */

const modalOpen = ref(false)
const editingId = ref(null)
const errors = reactive({})

const blank = () => ({
  name: '',
  city: '',
  country: '',
  countryCode: '',
  role: 'origine',
  address: '',
  phone: '',
  email: '',
  manager: '',
  timezone: 'UTC+0',
})

const form = reactive(blank())

const roleOptions = computed(() => [
  { value: 'origine', label: t('agency.roleOrigine') },
  { value: 'destination', label: t('agency.roleDestination') },
])

function openCreate() {
  editingId.value = null
  Object.assign(form, blank())
  Object.keys(errors).forEach((key) => delete errors[key])
  modalOpen.value = true
}

function openEdit(agency) {
  editingId.value = agency.id
  Object.assign(form, {
    name: agency.name,
    city: agency.city,
    country: agency.country,
    countryCode: agency.countryCode,
    role: agency.role,
    address: agency.address,
    phone: agency.phone,
    email: agency.email,
    manager: agency.manager,
    timezone: agency.timezone,
  })
  Object.keys(errors).forEach((key) => delete errors[key])
  modalOpen.value = true
}

function validate() {
  Object.keys(errors).forEach((key) => delete errors[key])

  if (!form.city.trim()) errors.city = t('common.required')
  if (!form.country.trim()) errors.country = t('common.required')
  if (form.email && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(form.email.trim())) {
    errors.email = t('users.errEmail')
  }

  return Object.keys(errors).length === 0
}

function submit() {
  if (!validate()) return

  const result = editingId.value ? store.update(editingId.value, { ...form }) : store.create({ ...form })

  if (!result.ok) {
    ui.notify(t(`agencies.err.${result.reason}`), 'error')
    return
  }

  ui.notify(editingId.value ? t('agencies.updated') : t('agencies.created'))
  modalOpen.value = false
}

/* ---------------------------------------------------------------- */
/*  Activation et suppression                                        */
/* ---------------------------------------------------------------- */

function toggle(agency) {
  const result = store.toggleActive(agency.id)
  if (!result.ok) {
    ui.notify(t(`agencies.err.${result.reason}`), 'error')
    return
  }

  ui.notify(result.agency.active ? t('agencies.activated') : t('agencies.deactivated'))
}

const toDelete = ref(null)

function confirmDelete() {
  if (!toDelete.value) return

  const usage = toDelete.value.usage
  const result = store.remove(toDelete.value.id, usage)

  if (!result.ok) {
    ui.notify(t(`agencies.err.${result.reason}`), 'error')
    toDelete.value = null
    return
  }

  ui.notify(t('agencies.deleted'))
  toDelete.value = null
}

/** Une agence rattachée à quoi que ce soit se désactive, elle ne s'efface pas. */
function isRemovable(agency) {
  return !agency.usage.parcels && !agency.usage.shipments && !agency.usage.users
}
</script>

<template>
  <div class="space-y-4">
    <!-- Barre d'actions -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="relative min-w-0 flex-1 sm:max-w-sm">
        <svg
          class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[var(--text-muted)]"
          viewBox="0 0 20 20"
          fill="none"
          aria-hidden="true">
          <circle cx="9" cy="9" r="5.5" stroke="currentColor" stroke-width="1.7" />
          <path d="m13.5 13.5 3 3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
        </svg>
        <input
          v-model="query"
          type="search"
          :placeholder="t('agencies.searchPlaceholder')"
          class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
          :style="{ borderColor: 'var(--border-strong)' }" />
      </div>

      <BaseButton v-if="canManage" variant="accent" size="sm" @click="openCreate">
        <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
          <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
        </svg>
        {{ t('agencies.create') }}
      </BaseButton>
    </div>

    <EmptyState v-if="!cards.length" :title="t('common.noResults')" :hint="t('common.noResultsHint')" />

    <div v-else class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      <article
        v-for="agency in cards"
        :key="agency.id"
        class="card flex flex-col p-4"
        :class="agency.active === false ? 'opacity-70' : ''">
        <header class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <h3 class="truncate text-sm font-bold text-[var(--text-primary)]">{{ agency.name }}</h3>
            <p class="mt-0.5 text-xs text-[var(--text-muted)]">
              {{ agency.city }} · {{ agency.country }} · {{ agency.timezone }}
            </p>
          </div>

          <div class="flex shrink-0 flex-col items-end gap-1">
            <!-- Origine ou destination : un simple libellé, pas un code couleur
                 seul — la distinction structure tout le reste de l'application. -->
            <span
              class="rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide"
              :style="{
                borderColor: 'var(--border-subtle)',
                background: 'var(--surface-2)',
                color: 'var(--text-secondary)',
              }">
              {{ agency.role === 'origine' ? t('agency.roleOrigine') : t('agency.roleDestination') }}
            </span>

            <span
              v-if="agency.active === false"
              class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide"
              :style="{ background: 'var(--state-critical-soft)', color: 'var(--state-critical)' }">
              {{ t('agencies.inactive') }}
            </span>
          </div>
        </header>

        <dl
          class="mt-4 grid grid-cols-4 gap-2 border-y py-3"
          :style="{ borderColor: 'var(--border-subtle)' }">
          <div>
            <dt class="text-[10px] text-[var(--text-muted)]">{{ t('nav.parcels') }}</dt>
            <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatNumber(agency.usage.parcels, locale) }}
            </dd>
          </div>
          <div>
            <dt class="text-[10px] text-[var(--text-muted)]">{{ t('agencies.openShipments') }}</dt>
            <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatNumber(agency.usage.openShipments, locale) }}
            </dd>
          </div>
          <div>
            <dt class="text-[10px] text-[var(--text-muted)]">{{ t('agencies.volume') }}</dt>
            <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatCbm(agency.usage.volume, locale) }}
            </dd>
          </div>
          <div>
            <dt class="text-[10px] text-[var(--text-muted)]">{{ t('agencies.staff') }}</dt>
            <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatNumber(agency.usage.users, locale) }}
            </dd>
          </div>
        </dl>

        <p class="mt-2 text-xs text-[var(--text-secondary)]">
          {{ t('agencies.revenue') }} ·
          <span class="font-semibold tabular-nums">
            {{ formatMoney(agency.usage.revenue, locale) }}
          </span>
        </p>

        <div class="mt-3 space-y-1.5 text-xs text-[var(--text-secondary)]">
          <p v-if="agency.address" class="flex items-start gap-2">
            <svg class="mt-0.5 size-3.5 shrink-0 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path d="M10 18s6-5.3 6-9.5a6 6 0 1 0-12 0C4 12.7 10 18 10 18Zm0-7.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z" stroke="currentColor" stroke-width="1.4" />
            </svg>
            {{ agency.address }}
          </p>
          <p v-if="agency.phone" class="flex items-center gap-2">
            <svg class="size-3.5 shrink-0 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path d="M4 5c0 6.6 4.4 11 11 11l1-2.5-3-1.5-1.5 1.5A9.5 9.5 0 0 1 6.5 8.5L8 7 6.5 4 4 5Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" />
            </svg>
            {{ agency.phone }}
          </p>
          <p v-if="agency.email" class="flex items-center gap-2">
            <svg class="size-3.5 shrink-0 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path d="M3 6h14v9H3V6Zm0 0 7 5 7-5" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" />
            </svg>
            {{ agency.email }}
          </p>
        </div>

        <p class="mt-auto pt-3 text-[11px] text-[var(--text-muted)]">
          {{ t('agencies.contact') }} · <span class="font-semibold">{{ agency.manager || '—' }}</span>
        </p>

        <!-- Actions : réservées à qui gère le réseau -->
        <div
          v-if="canManage"
          class="mt-3 flex flex-wrap items-center gap-1.5 border-t pt-3"
          :style="{ borderColor: 'var(--border-subtle)' }">
          <BaseButton variant="outline" size="sm" @click="openEdit(agency)">
            {{ t('common.edit') }}
          </BaseButton>

          <BaseButton variant="ghost" size="sm" @click="toggle(agency)">
            {{ agency.active === false ? t('agencies.activate') : t('agencies.deactivate') }}
          </BaseButton>

          <button
            type="button"
            class="ml-auto rounded-lg p-1.5 transition-colors hover:bg-[var(--state-critical-soft)] disabled:cursor-not-allowed disabled:opacity-40"
            :style="{ color: 'var(--state-critical)' }"
            :disabled="!isRemovable(agency)"
            :title="isRemovable(agency) ? t('common.delete') : t('agencies.err.inUse')"
            @click="toDelete = agency">
            <span class="sr-only">{{ t('common.delete') }}</span>
            <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path
                d="M4 6h12M8 6V4h4v2m1 0v10H7V6"
                stroke="currentColor"
                stroke-width="1.6"
                stroke-linecap="round"
                stroke-linejoin="round" />
            </svg>
          </button>
        </div>
      </article>
    </div>

    <!-- Formulaire -->
    <BaseModal
      :open="modalOpen"
      :title="editingId ? t('agencies.edit') : t('agencies.create')"
      size="md"
      @close="modalOpen = false">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <BaseField :label="t('agencies.city')" required :error="errors.city">
          <BaseInput v-model="form.city" placeholder="Cotonou" :invalid="Boolean(errors.city)" />
        </BaseField>

        <BaseField :label="t('agencies.country')" required :error="errors.country">
          <BaseInput v-model="form.country" placeholder="Bénin" :invalid="Boolean(errors.country)" />
        </BaseField>

        <BaseField :label="t('agencies.name')" :hint="t('agencies.nameHint')">
          <BaseInput v-model="form.name" placeholder="CARGO STAR Cotonou" />
        </BaseField>

        <BaseField :label="t('agencies.role')" required>
          <BaseSelect v-model="form.role" :options="roleOptions" />
        </BaseField>

        <BaseField :label="t('agencies.address')" class="sm:col-span-2">
          <BaseInput v-model="form.address" />
        </BaseField>

        <BaseField :label="t('agencies.phone')">
          <BaseInput v-model="form.phone" type="tel" placeholder="+229 97 00 11 22" />
        </BaseField>

        <BaseField :label="t('agencies.email')" :error="errors.email">
          <BaseInput v-model="form.email" type="email" :invalid="Boolean(errors.email)" />
        </BaseField>

        <BaseField :label="t('agencies.manager')">
          <BaseInput v-model="form.manager" />
        </BaseField>

        <BaseField :label="t('agencies.timezone')" hint="UTC+1">
          <BaseInput v-model="form.timezone" placeholder="UTC+1" />
        </BaseField>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="modalOpen = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="submit">{{ t('common.save') }}</BaseButton>
      </template>
    </BaseModal>

    <!-- Confirmation de suppression -->
    <BaseModal
      :open="Boolean(toDelete)"
      :title="t('common.delete')"
      size="sm"
      @close="toDelete = null">
      <p class="text-sm text-[var(--text-primary)]">
        {{ t('agencies.deleteConfirm', { name: toDelete?.name }) }}
      </p>
      <p class="mt-2 text-xs font-medium" :style="{ color: 'var(--state-critical)' }">
        {{ t('agencies.deleteWarning') }}
      </p>

      <template #footer>
        <BaseButton variant="ghost" @click="toDelete = null">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="danger" @click="confirmDelete">{{ t('common.delete') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
