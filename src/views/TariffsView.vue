<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { DEFAULT_CURRENCY, formatDateTime, formatMoney, formatRate } from '@/lib/format'
import { computePricing } from '@/lib/parcels'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useUiStore } from '@/stores/ui'

/**
 * Barème par défaut.
 *
 * Modifiable sans toucher au code, et versionné : chaque enregistrement
 * incrémente la révision, qui se retrouve inscrite dans la tarification de
 * chaque colis créé ensuite. Les colis déjà enregistrés gardent leur prix —
 * il a été annoncé au client, il ne bouge pas rétroactivement.
 */
const { t, locale } = useI18n()
const auth = useAuthStore()
const store = useParcelsStore()
const ui = useUiStore()

const editable = computed(() => auth.allowed('tariffs.edit'))

const form = reactive({
  seaPerCbm: '',
  groupagePerCbm: '',
  airPerKg: '',
  globalDiscountPercent: '',
  currency: DEFAULT_CURRENCY,
})

/**
 * Devises acceptées.
 *
 * CARGO STAR encaisse en francs CFA — c'est le défaut, et c'est ce que le
 * client paie au comptoir. Le dollar et l'euro restent offerts parce qu'un
 * tarif se négocie parfois en devise côté Chine, le yuan pour la même
 * raison. La liste s'arrête là : une devise inconnue ferait échouer le
 * formatage des montants sur TOUS les écrans, pas seulement celui-ci.
 */
const CURRENCIES = ['XOF', 'USD', 'EUR', 'CNY']

const currencyOptions = computed(() =>
  CURRENCIES.map((code) => ({ value: code, label: t(`tariffs.currency.${code}`) })),
)

// Resynchroniser sur le store couvre le premier rendu et le retour après
// une réinitialisation des données de démonstration.
watch(
  () => store.tariffs,
  (tariffs) => {
    form.seaPerCbm = String(tariffs.seaPerCbm)
    form.groupagePerCbm = String(tariffs.groupagePerCbm)
    form.airPerKg = String(tariffs.airPerKg)
    form.globalDiscountPercent = String(tariffs.globalDiscountPercent)
    form.currency = tariffs.currency || DEFAULT_CURRENCY
  },
  { immediate: true, deep: true },
)

/*
 * Le barème, champ par champ.
 *
 * Pas de frais de dossier : CARGO STAR facture le transport, et rien
 * d'autre. Le champ existait, il a été retiré — un poste de coût qu'on
 * n'applique pas mais qui reste saisissable finit par être rempli par
 * accident, et par se retrouver sur une facture.
 */
const FIELDS = [
  { key: 'seaPerCbm', unit: '/ CBM' },
  { key: 'groupagePerCbm', unit: '/ CBM' },
  { key: 'airPerKg', unit: '/ kg' },
  { key: 'globalDiscountPercent', unit: '%' },
]

const valid = computed(() =>
  FIELDS.every(({ key }) => {
    const value = Number(form[key])
    return Number.isFinite(value) && value >= 0
  }),
)

/**
 * Trois exemples chiffrés avec le barème saisi, avant enregistrement.
 * Un tarif au CBM ne dit rien tout seul : ce qu'on veut vérifier, c'est le
 * prix que le client paiera.
 */
const examples = computed(() => {
  if (!valid.value) return []

  const draft = {
    seaPerCbm: Number(form.seaPerCbm),
    groupagePerCbm: Number(form.groupagePerCbm),
    airPerKg: Number(form.airPerKg),
    globalDiscountPercent: Number(form.globalDiscountPercent),
    currency: form.currency,
    revision: store.tariffs.revision,
  }

  return [
    { mode: 'mer', cbm: 2 },
    { mode: 'groupage', cbm: 1 },
    { mode: 'air', weightKg: 25 },
  ].map((sample) => ({
    ...sample,
    pricing: computePricing({ ...sample, tariffs: draft }),
  }))
})

const saving = ref(false)

async function submit() {
  if (!valid.value || !editable.value) return

  saving.value = true

  const result = await store.updateTariffs({
    seaPerCbm: Number(form.seaPerCbm),
    groupagePerCbm: Number(form.groupagePerCbm),
    airPerKg: Number(form.airPerKg),
    globalDiscountPercent: Number(form.globalDiscountPercent),
    currency: form.currency,
  })

  saving.value = false

  if (!result.ok) {
    // Un refus du serveur porte sa cause ; « non autorisé » la masquerait,
    // et l'agent chercherait un problème de droits qui n'existe pas.
    ui.notify(
      result.reason === 'forbidden'
        ? t('common.unauthorized')
        : result.error?.message || t('tariffs.saveFailed'),
      'error',
    )
    return
  }

  ui.notify(t('tariffs.saved', { n: result.tariffs.revision }))
}
</script>

<template>
  <div class="grid gap-4 lg:grid-cols-3">
    <!-- Formulaire -->
    <form class="space-y-4 lg:col-span-2" @submit.prevent="submit">
      <section class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('tariffs.title') }}</h2>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('tariffs.subtitle') }}</p>

        <div
          v-if="!editable"
          class="mt-3 flex items-start gap-2 rounded-lg border px-3 py-2.5"
          :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
          <svg class="mt-0.5 size-4 shrink-0 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="M6 9V6.5a4 4 0 1 1 8 0V9M5 9h10v7H5V9Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
          </svg>
          <p class="text-xs text-[var(--text-secondary)]">{{ t('common.unauthorized') }}</p>
        </div>

        <div class="mt-4 grid gap-3 sm:grid-cols-2">
          <BaseField
            v-for="field in FIELDS"
            :key="field.key"
            :label="t(`tariffs.${field.key}`)"
            :hint="field.unit"
            required>
            <BaseInput
              v-model="form[field.key]"
              type="number"
              step="0.01"
              min="0"
              :disabled="!editable"
              :invalid="!(Number(form[field.key]) >= 0)" />
          </BaseField>

          <!-- La devise est un champ du barème, pas un réglage d'affichage :
               c'est elle qui décide dans quelle monnaie les colis créés
               ensuite seront facturés, et elle est recopiée sur chacun. -->
          <BaseField :label="t('tariffs.currencyLabel')" :hint="t('tariffs.currencyHint')">
            <BaseSelect
              v-model="form.currency"
              :options="currencyOptions"
              :disabled="!editable" />
          </BaseField>
        </div>

        <BaseButton
          v-if="editable"
          class="mt-4"
          variant="accent"
          type="submit"
          :disabled="!valid"
          :loading="saving">
          {{ t('tariffs.save') }}
        </BaseButton>
      </section>

      <!-- Exemples chiffrés -->
      <section v-if="examples.length" class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('tariffs.examples') }}</h2>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('tariffs.examplesHint') }}</p>

        <ul class="mt-3 grid gap-2 sm:grid-cols-3">
          <li
            v-for="example in examples"
            :key="example.mode"
            class="rounded-lg border p-3"
            :style="{ borderColor: 'var(--border-subtle)' }">
            <p class="text-xs font-semibold text-[var(--text-primary)]">
              {{ t(`mode.${example.mode}`) }}
            </p>
            <p class="text-[11px] text-[var(--text-muted)]">
              {{ example.pricing.measure }} {{ example.pricing.unit === 'kg' ? 'kg' : 'CBM' }} ×
              {{ formatRate(example.pricing.unitRate, locale, form.currency) }}
            </p>
            <p class="mt-1.5 text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
              {{ formatMoney(example.pricing.total, locale, form.currency) }}
            </p>
          </li>
        </ul>
      </section>
    </form>

    <!-- Dernière modification -->
    <aside class="space-y-4">
      <section class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('tariffs.lastChange') }}</h2>

        <dl class="mt-3 space-y-3 text-sm">
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('tariffs.revisionLabel') }}
            </dt>
            <dd class="text-base font-bold tabular-nums text-[var(--text-primary)]">
              {{ t('tariffs.revision', { n: store.tariffs.revision }) }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('tariffs.updatedAt') }}
            </dt>
            <dd class="text-[var(--text-primary)]">
              {{ formatDateTime(store.tariffs.updatedAt, locale) }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('tariffs.updatedBy') }}
            </dt>
            <dd class="text-[var(--text-primary)]">{{ store.tariffs.updatedBy ?? '—' }}</dd>
          </div>
        </dl>

        <p
          class="mt-4 border-t pt-3 text-xs text-[var(--text-muted)]"
          :style="{ borderColor: 'var(--border-subtle)' }">
          {{ t('tariffs.notice') }}
        </p>
      </section>
    </aside>
  </div>
</template>
