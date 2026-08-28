<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PhotoField from '@/components/ui/PhotoField.vue'
import { DESTINATION_AGENCIES, ORIGIN_AGENCIES } from '@/data/agencies'
import { formatMoney, formatNumber, formatRate } from '@/lib/format'
import { computePricing } from '@/lib/parcels'
import { MODES, unitForMode } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

/**
 * Enregistrement d'un colis.
 *
 * Le montant s'affiche pendant la saisie, avant validation : l'agent
 * annonce un prix au client au comptoir, il ne peut pas attendre d'avoir
 * enregistré le colis pour le connaître.
 */
const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const store = useParcelsStore()
const shipments = useShipmentsStore()
const ui = useUiStore()

const allowed = computed(() => auth.allowed('parcel.create'))

/* ---------------------------------------------------------------- */
/*  Formulaire                                                       */
/* ---------------------------------------------------------------- */

/**
 * L'agence de départ est présélectionnée sur celle de la session quand
 * elle en est une : l'agent de Foshan enregistre des départs de Foshan.
 */
const defaultOrigin =
  ORIGIN_AGENCIES.find((agency) => agency.id === auth.user?.agencyId)?.id ?? ORIGIN_AGENCIES[0].id
const defaultDestination =
  DESTINATION_AGENCIES.find((agency) => agency.id === auth.user?.agencyId)?.id ??
  DESTINATION_AGENCIES[0].id

const form = reactive({
  photos: [],
  productName: '',
  description: '',
  quantity: '1',
  declaredCost: '',
  senderName: '',
  recipientKey: '',
  recipientName: '',
  recipientPhone: '',
  recipientEmail: '',
  recipientCity: '',
  recipientCountry: '',
  mode: 'mer',
  measure: '',
  originAgencyId: defaultOrigin,
  destinationAgencyId: defaultDestination,
  shipmentId: '',
  preparationSkipped: false,
})

const errors = reactive({})

const unit = computed(() => unitForMode(form.mode))

/* ---------------------------------------------------------------- */
/*  Destinataire                                                     */
/* ---------------------------------------------------------------- */

const foundAccount = ref(null)

watch(
  () => form.recipientKey,
  (value) => {
    foundAccount.value = store.lookupRecipient(value)

    // Un compte trouvé remplit les coordonnées : elles ne se ressaisissent
    // pas, et une adresse divergente créerait deux vérités pour un client.
    if (foundAccount.value) {
      form.recipientName = foundAccount.value.name
      form.recipientPhone = foundAccount.value.phone
      form.recipientEmail = foundAccount.value.email ?? ''
      form.recipientCity = foundAccount.value.city
      form.recipientCountry = foundAccount.value.country
    }
  },
)

/* ---------------------------------------------------------------- */
/*  Options                                                          */
/* ---------------------------------------------------------------- */

const modeOptions = computed(() => MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })))
const originOptions = computed(() =>
  ORIGIN_AGENCIES.map((agency) => ({ value: agency.id, label: `${agency.city} · ${agency.country}` })),
)
const destinationOptions = computed(() =>
  DESTINATION_AGENCIES.map((agency) => ({
    value: agency.id,
    label: `${agency.city} · ${agency.country}`,
  })),
)

/** Expéditions encore ouvertes : on ne rattache pas un colis à un lot retiré. */
const shipmentOptions = computed(() =>
  shipments.visible
    .filter((shipment) => shipment.status !== 'collected')
    .slice(0, 40)
    .map((shipment) => ({
      value: shipment.id,
      label: `${shipment.blNumber} · ${t(`status.${shipment.status}`)}`,
    })),
)

/* ---------------------------------------------------------------- */
/*  Montant estimé                                                   */
/* ---------------------------------------------------------------- */

const preview = computed(() => {
  const measure = Number(form.measure)
  if (!Number.isFinite(measure) || measure <= 0) return null

  return computePricing({
    mode: form.mode,
    cbm: unit.value === 'cbm' ? measure : undefined,
    weightKg: unit.value === 'kg' ? measure : undefined,
    tariffs: store.tariffs,
  })
})

/* ---------------------------------------------------------------- */
/*  Validation et envoi                                              */
/* ---------------------------------------------------------------- */

function validate() {
  Object.keys(errors).forEach((key) => delete errors[key])

  if (form.description.trim().length < 3) errors.description = t('parcels.err.description')
  if (!(Number(form.quantity) > 0)) errors.quantity = t('parcels.err.quantity')
  if (!(Number(form.declaredCost) >= 0)) errors.declaredCost = t('parcels.err.declaredCost')
  if (!(Number(form.measure) > 0)) errors.measure = t('parcels.err.measure')
  if (!form.recipientKey.trim()) errors.recipientKey = t('common.required')

  // Sans compte trouvé, le nom devient obligatoire : c'est la seule chose
  // qui identifiera le destinataire au retrait.
  if (!foundAccount.value && form.recipientName.trim().length < 2) {
    errors.recipientName = t('common.required')
  }

  return Object.keys(errors).length === 0
}

const submitting = ref(false)

function submit() {
  if (!validate()) {
    ui.notify(t('parcels.err.incomplete'), 'error')
    return
  }

  submitting.value = true

  const measure = Number(form.measure)
  const recipient = foundAccount.value
    ? { ...foundAccount.value, kind: 'account' }
    : {
        kind: 'guest',
        accountId: null,
        name: form.recipientName.trim(),
        phone: form.recipientPhone.trim(),
        email: form.recipientEmail.trim() || null,
        city: form.recipientCity.trim(),
        country: form.recipientCountry.trim(),
      }

  const result = store.createParcel({
    photos: form.photos,
    productName: form.productName.trim(),
    description: form.description.trim(),
    quantity: Number(form.quantity),
    declaredCost: Number(form.declaredCost) || 0,
    senderName: form.senderName.trim(),
    recipient,
    mode: form.mode,
    cbm: unit.value === 'cbm' ? measure : null,
    weightKg: unit.value === 'kg' ? measure : null,
    originAgencyId: form.originAgencyId,
    destinationAgencyId: form.destinationAgencyId,
    shipmentId: form.shipmentId || null,
    preparationSkipped: form.preparationSkipped,
  })

  submitting.value = false

  if (!result.ok) {
    ui.notify(t(`parcels.err.${result.reason}`), 'error')
    return
  }

  ui.notify(
    recipient.kind === 'account'
      ? t('parcels.createdLinked', { account: recipient.accountId })
      : t('parcels.createdGuest', { reference: result.parcel.reference }),
  )

  router.push({ name: 'parcel-detail', params: { id: result.parcel.id } })
}
</script>

<template>
  <EmptyState
    v-if="!allowed"
    :title="t('common.unauthorized')"
    :hint="t('parcels.createForbiddenHint')"
    icon="M8 11V7.5a4 4 0 1 1 8 0V11M6 11h12v9H6v-9Z">
    <BaseButton variant="outline" size="sm" @click="router.push({ name: 'parcels' })">
      {{ t('common.back') }}
    </BaseButton>
  </EmptyState>

  <form v-else class="grid gap-4 xl:grid-cols-3" @submit.prevent="submit">
    <div class="space-y-4 xl:col-span-2">
      <!-- Photos -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.photos') }}</h2>
        <PhotoField v-model="form.photos" />
      </section>

      <!-- Marchandise -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.goods') }}</h2>

        <div class="grid gap-3 sm:grid-cols-2">
          <BaseField :label="t('parcels.product')" :hint="t('common.optional')">
            <BaseInput v-model="form.productName" :placeholder="t('parcels.productPlaceholder')" />
          </BaseField>

          <BaseField :label="t('parcels.sender')" :hint="t('common.optional')">
            <BaseInput v-model="form.senderName" />
          </BaseField>

          <BaseField
            :label="t('parcels.description')"
            required
            :error="errors.description"
            class="sm:col-span-2">
            <textarea
              v-model="form.description"
              rows="3"
              class="w-full rounded-lg border bg-[var(--surface-1)] p-3 text-sm text-[var(--text-primary)]"
              :style="{ borderColor: errors.description ? 'var(--state-critical)' : 'var(--border-strong)' }" />
          </BaseField>

          <BaseField :label="t('parcels.quantity')" required :error="errors.quantity">
            <BaseInput v-model="form.quantity" type="number" min="1" :invalid="Boolean(errors.quantity)" />
          </BaseField>

          <BaseField :label="t('parcels.declaredCost')" required :error="errors.declaredCost">
            <BaseInput
              v-model="form.declaredCost"
              type="number"
              step="0.01"
              min="0"
              :invalid="Boolean(errors.declaredCost)" />
          </BaseField>
        </div>
      </section>

      <!-- Destinataire -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.recipient') }}</h2>

        <BaseField
          :label="t('parcels.recipientKey')"
          :hint="t('parcels.recipientKeyHint')"
          required
          :error="errors.recipientKey">
          <BaseInput
            v-model="form.recipientKey"
            :placeholder="t('parcels.recipientKeyPlaceholder')"
            :invalid="Boolean(errors.recipientKey)" />
        </BaseField>

        <!-- Compte trouvé : le colis rejoindra automatiquement son espace -->
        <div
          v-if="foundAccount"
          class="mt-3 rounded-lg border p-3"
          :style="{ borderColor: 'var(--state-good)', background: 'var(--surface-2)' }">
          <p class="text-xs font-bold" :style="{ color: 'var(--state-good)' }">
            {{ t('parcels.accountFound') }}
          </p>
          <p class="mt-0.5 text-sm font-medium text-[var(--text-primary)]">
            {{ foundAccount.name }}
            <span class="font-mono text-xs text-[var(--text-muted)]"> · {{ foundAccount.accountId }}</span>
          </p>
          <p class="text-xs text-[var(--text-muted)]">
            {{ foundAccount.phone }} · {{ foundAccount.city }}, {{ foundAccount.country }}
          </p>
        </div>

        <template v-else>
          <p v-if="form.recipientKey" class="mt-3 text-xs text-[var(--text-muted)]">
            {{ t('parcels.accountNotFound') }}
          </p>

          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <BaseField :label="t('parcels.recipientName')" required :error="errors.recipientName">
              <BaseInput v-model="form.recipientName" :invalid="Boolean(errors.recipientName)" />
            </BaseField>

            <BaseField :label="t('parcels.phone')">
              <BaseInput v-model="form.recipientPhone" type="tel" placeholder="+225 07 08 44 21" />
            </BaseField>

            <BaseField :label="t('parcels.email')" :hint="t('common.optional')">
              <BaseInput v-model="form.recipientEmail" type="email" />
            </BaseField>

            <BaseField :label="t('parcels.city')">
              <BaseInput v-model="form.recipientCity" />
            </BaseField>

            <BaseField :label="t('parcels.country')">
              <BaseInput v-model="form.recipientCountry" />
            </BaseField>
          </div>
        </template>
      </section>

      <!-- Transport -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.transport') }}</h2>

        <div class="grid gap-3 sm:grid-cols-2">
          <BaseField :label="t('mode.label')" required>
            <BaseSelect v-model="form.mode" :options="modeOptions" />
          </BaseField>

          <BaseField
            :label="unit === 'kg' ? t('parcels.weight') : t('parcels.volume')"
            required
            :error="errors.measure">
            <BaseInput
              v-model="form.measure"
              type="number"
              step="0.01"
              min="0"
              :invalid="Boolean(errors.measure)" />
          </BaseField>

          <BaseField :label="t('agency.origin')" required>
            <BaseSelect v-model="form.originAgencyId" :options="originOptions" />
          </BaseField>

          <BaseField :label="t('agency.destination')" required>
            <BaseSelect v-model="form.destinationAgencyId" :options="destinationOptions" />
          </BaseField>

          <BaseField
            :label="t('parcels.shipment')"
            :hint="t('common.optional')"
            class="sm:col-span-2">
            <BaseSelect
              v-model="form.shipmentId"
              :options="shipmentOptions"
              :placeholder="t('parcels.noShipment')" />
          </BaseField>
        </div>

        <label
          class="mt-3 flex cursor-pointer items-start gap-3 rounded-lg border p-3"
          :style="{ borderColor: 'var(--border-subtle)' }">
          <input
            v-model="form.preparationSkipped"
            type="checkbox"
            class="mt-0.5 size-4 shrink-0 rounded" />
          <span>
            <span class="block text-sm font-medium text-[var(--text-primary)]">
              {{ t('parcels.skipPreparation') }}
            </span>
            <span class="block text-xs text-[var(--text-muted)]">
              {{ t('parcels.skipPreparationHint') }}
            </span>
          </span>
        </label>
      </section>
    </div>

    <!-- Montant estimé, collé pendant la saisie -->
    <aside class="xl:sticky xl:top-4 xl:self-start">
      <section class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.estimate') }}</h2>

        <template v-if="preview">
          <p class="mt-1 text-xs text-[var(--text-muted)]">
            {{ formatNumber(preview.measure, locale, 2) }}
            {{ preview.unit === 'kg' ? 'kg' : 'CBM' }} ×
            {{ formatRate(preview.unitRate, locale) }}
          </p>

          <dl class="mt-3 space-y-1.5 text-sm">
            <div class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.base') }}</dt>
              <dd class="tabular-nums">{{ formatMoney(preview.baseAmount, locale) }}</dd>
            </div>
            <div v-if="preview.handlingFee > 0" class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.handling') }}</dt>
              <dd class="tabular-nums">{{ formatMoney(preview.handlingFee, locale) }}</dd>
            </div>
            <div v-if="preview.discountAmount > 0" class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.discount') }}</dt>
              <dd class="tabular-nums" :style="{ color: 'var(--state-good)' }">
                −{{ formatMoney(preview.discountAmount, locale) }}
              </dd>
            </div>
            <div
              class="flex justify-between gap-4 border-t pt-2"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <dt class="font-bold text-[var(--text-primary)]">{{ t('parcels.breakdown.total') }}</dt>
              <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
                {{ formatMoney(preview.total, locale) }}
              </dd>
            </div>
          </dl>

          <p class="mt-2 text-[11px] text-[var(--text-muted)]">
            {{ t('tariffs.revision', { n: store.tariffs.revision }) }}
          </p>
        </template>

        <p v-else class="mt-2 text-xs text-[var(--text-muted)]">{{ t('parcels.estimateHint') }}</p>

        <BaseButton class="mt-4" variant="accent" type="submit" block :loading="submitting">
          {{ t('parcels.save') }}
        </BaseButton>

        <BaseButton
          class="mt-2"
          variant="ghost"
          size="sm"
          block
          @click="router.push({ name: 'parcels' })">
          {{ t('common.cancel') }}
        </BaseButton>
      </section>
    </aside>
  </form>
</template>
