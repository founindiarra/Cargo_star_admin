<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { agencyById } from '@/data/agencies'
import { downloadCsv } from '@/lib/export'
import {
  buildLines,
  guessMapping,
  readSpreadsheet,
  TARGET_FIELDS,
  TEMPLATE_COLUMNS,
  TEMPLATE_ROWS,
} from '@/lib/import'
import { formatNumber } from '@/lib/format'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const store = useShipmentsStore()
const ui = useUiStore()

/* ---------------------------------------------------------------- */
/*  État de l'assistant                                              */
/* ---------------------------------------------------------------- */

const step = ref(1)
const fileName = ref('')
const headers = ref([])
const rows = ref([])
const mapping = ref({})
const targetShipmentId = ref(route.query.expedition ?? '')
const busy = ref(false)
const fileError = ref('')
const dragging = ref(false)

/** Expéditions candidates — les livrées ne reçoivent plus de colisage. */
const shipmentOptions = computed(() =>
  store.visible
    .filter((shipment) => shipment.status !== 'collected')
    .map((shipment) => ({
      value: shipment.id,
      label: `${shipment.blNumber} · ${agencyById(shipment.originAgencyId)?.city} → ${agencyById(shipment.destAgencyId)?.city}`,
    })),
)

/** Options de correspondance : les champs connus, plus « ignorer ». */
const fieldOptions = computed(() => [
  { value: '', label: `— ${t('import.ignore')} —` },
  ...TARGET_FIELDS.map((field) => ({
    value: field.key,
    label: t(field.labelKey) + (field.required ? ' *' : ''),
  })),
])

const parsed = computed(() => {
  if (!rows.value.length) return { valid: [], invalid: [] }
  return buildLines(rows.value, mapping.value)
})

const previewRows = computed(() => parsed.value.valid.slice(0, 8))

/** Les deux champs sans lesquels une ligne n'a pas de sens. */
const missingRequired = computed(() => {
  const mapped = new Set(Object.values(mapping.value).filter(Boolean))
  return TARGET_FIELDS.filter((field) => field.required && !mapped.has(field.key))
})

const canImport = computed(
  () => targetShipmentId.value && parsed.value.valid.length > 0 && missingRequired.value.length === 0,
)

/* ---------------------------------------------------------------- */
/*  Lecture du fichier                                               */
/* ---------------------------------------------------------------- */

async function handleFile(file) {
  if (!file) return

  fileError.value = ''
  busy.value = true

  try {
    const result = await readSpreadsheet(file)

    fileName.value = file.name
    headers.value = result.headers
    rows.value = result.rows
    // La correspondance est proposée, jamais imposée : l'écran suivant
    // montre ce qui a été deviné et laisse corriger.
    mapping.value = guessMapping(result.headers)
    step.value = 2
  } catch (error) {
    const code = error.message
    fileError.value =
      code === 'TOO_BIG'
        ? t('import.errorTooBig')
        : code === 'EMPTY'
          ? t('import.errorEmpty')
          : code === 'OLD_XLS'
            ? t('import.errorOldXls')
            : t('import.errorRead', { message: code })
  } finally {
    busy.value = false
  }
}

function onDrop(event) {
  dragging.value = false
  handleFile(event.dataTransfer?.files?.[0])
}

function onPick(event) {
  handleFile(event.target.files?.[0])
  event.target.value = ''
}

function runImport() {
  if (!canImport.value) return

  const count = store.addLines(targetShipmentId.value, parsed.value.valid)
  const shipment = store.byId(targetShipmentId.value)

  ui.notify(t('import.imported', { count, bl: shipment.blNumber }))
  router.push({ name: 'shipment-detail', params: { id: targetShipmentId.value } })
}

/** Modèle de colisage, au format CSV — ouvert directement par Excel. */
function downloadTemplate() {
  downloadCsv('cargo-star-modele-colisage', TEMPLATE_COLUMNS, TEMPLATE_ROWS)
}

function restart() {
  step.value = 1
  fileName.value = ''
  headers.value = []
  rows.value = []
  mapping.value = {}
  fileError.value = ''
}
</script>

<template>
  <div class="space-y-4">
    <!-- Fil des étapes -->
    <ol class="card flex flex-wrap items-center gap-x-6 gap-y-2 p-4">
      <li
        v-for="(label, index) in [t('import.step1'), t('import.step2'), t('import.step3')]"
        :key="label"
        class="flex items-center gap-2">
        <span
          class="grid size-6 place-items-center rounded-full text-xs font-bold transition-colors"
          :style="{
            background: step > index ? 'var(--color-navy-800)' : 'var(--surface-3)',
            color: step > index ? '#fff' : 'var(--text-muted)',
          }">
          {{ index + 1 }}
        </span>
        <span
          class="text-xs"
          :class="step === index + 1 ? 'font-extrabold text-[var(--text-primary)]' : 'text-[var(--text-muted)]'">
          {{ label }}
        </span>
      </li>
    </ol>

    <!-- Étape 1 : le fichier -->
    <section v-if="step === 1" class="card p-4">
      <div
        class="flex flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed px-6 py-12 text-center transition-colors"
        :style="{
          borderColor: dragging ? 'var(--color-navy-800)' : 'var(--border-strong)',
          background: dragging ? 'var(--surface-2)' : 'transparent',
        }"
        @dragover.prevent="dragging = true"
        @dragleave.prevent="dragging = false"
        @drop.prevent="onDrop">
        <svg class="size-10 text-[var(--text-muted)]" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path
            d="M12 16V4m0 0 4 4m-4-4L8 8M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"
            stroke="currentColor"
            stroke-width="1.6"
            stroke-linecap="round"
            stroke-linejoin="round" />
        </svg>

        <p class="text-sm font-bold text-[var(--text-primary)]">{{ t('import.drop') }}</p>
        <p class="text-xs text-[var(--text-muted)]">{{ t('import.dropHint') }}</p>

        <label class="mt-1">
          <input
            type="file"
            class="sr-only"
            accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            @change="onPick" />
          <span
            class="inline-flex h-10 cursor-pointer items-center rounded-lg px-4 text-sm font-semibold text-white"
            :style="{ background: 'var(--color-navy-800)' }">
            {{ t('import.browse') }}
          </span>
        </label>

        <p
          v-if="fileError"
          class="mt-2 rounded-lg px-3 py-2 text-xs font-medium"
          :style="{ background: 'var(--color-brand-red-50)', color: 'var(--color-brand-red-700)' }"
          role="alert">
          {{ fileError }}
        </p>
      </div>

      <div class="mt-4 flex items-center justify-between gap-3">
        <p class="text-xs text-[var(--text-muted)]">{{ t('import.subtitle') }}</p>
        <BaseButton variant="ghost" size="sm" @click="downloadTemplate">
          {{ t('import.template') }}
        </BaseButton>
      </div>
    </section>

    <!-- Étape 2 : la correspondance -->
    <section v-else-if="step === 2" class="space-y-4">
      <div class="card p-4">
        <p class="text-sm font-bold text-[var(--text-primary)]">
          {{ t('import.fileLoaded', { name: fileName, rows: formatNumber(rows.length, locale) }) }}
        </p>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('import.mappingHint') }}</p>

        <BaseField :label="t('import.targetShipment')" required class="mt-4 max-w-lg">
          <BaseSelect
            v-model="targetShipmentId"
            :options="shipmentOptions"
            :placeholder="t('import.targetShipment')" />
        </BaseField>
      </div>

      <div class="card overflow-hidden">
        <h3 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">{{ t('import.mapping') }}</h3>

        <div class="mt-3 overflow-x-auto">
          <table class="w-full min-w-[36rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('import.columnFile') }}</th>
                <th class="px-4 py-2.5 font-bold">{{ t('import.columnTarget') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="header in headers"
                :key="header"
                class="border-t"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <td class="px-4 py-2 text-xs font-semibold text-[var(--text-primary)]">{{ header }}</td>
                <td class="px-4 py-2">
                  <BaseSelect v-model="mapping[header]" :options="fieldOptions" class="max-w-xs" />
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p
          v-if="missingRequired.length"
          class="m-4 rounded-lg px-3 py-2 text-xs font-medium"
          :style="{ background: 'var(--color-brand-red-50)', color: 'var(--color-brand-red-700)' }"
          role="alert">
          {{ t('import.required') }}
        </p>
      </div>

      <div class="flex flex-wrap justify-between gap-2">
        <BaseButton variant="ghost" @click="restart">{{ t('import.reset') }}</BaseButton>
        <BaseButton
          variant="primary"
          :disabled="!targetShipmentId || missingRequired.length > 0"
          @click="step = 3">
          {{ t('common.next') }}
        </BaseButton>
      </div>
    </section>

    <!-- Étape 3 : vérification -->
    <section v-else class="space-y-4">
      <div class="grid gap-4 sm:grid-cols-2">
        <div class="card p-4">
          <p class="text-xs text-[var(--text-muted)]">{{ t('import.validRows', { count: '' }) }}</p>
          <p class="mt-1 text-2xl font-extrabold tabular-nums text-[var(--text-primary)]">
            {{ formatNumber(parsed.valid.length, locale) }}
          </p>
        </div>

        <div class="card p-4">
          <p class="text-xs text-[var(--text-muted)]">{{ t('import.invalidHint') }}</p>
          <p
            class="mt-1 text-2xl font-extrabold tabular-nums"
            :style="{ color: parsed.invalid.length ? 'var(--state-critical)' : 'var(--text-primary)' }">
            {{ formatNumber(parsed.invalid.length, locale) }}
          </p>
        </div>
      </div>

      <div v-if="previewRows.length" class="card overflow-hidden">
        <h3 class="px-4 pt-4 text-sm font-bold text-[var(--text-primary)]">{{ t('import.preview') }}</h3>

        <div class="mt-3 overflow-x-auto">
          <table class="w-full min-w-[52rem] text-sm">
            <thead>
              <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
                <th class="px-4 py-2.5 font-bold">{{ t('detail.bale') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('detail.nature') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('detail.natureZh') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.quantity') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('detail.unit') }}</th>
                <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.cbm') }}</th>
                <th class="px-3 py-2.5 font-bold">{{ t('detail.client') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(line, index) in previewRows"
                :key="index"
                class="border-t"
                :style="{ borderColor: 'var(--border-subtle)' }">
                <td class="px-4 py-2 font-mono text-xs">{{ line.baleNumber || '—' }}</td>
                <td class="px-3 py-2 text-xs">{{ line.natureFr || '—' }}</td>
                <td class="px-3 py-2 text-xs text-[var(--text-secondary)]">{{ line.natureZh || '—' }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums">{{ line.quantity }}</td>
                <td class="px-3 py-2 text-xs">{{ line.unit }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums">{{ line.cbm }}</td>
                <td class="px-3 py-2 text-xs">{{ line.clientName || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Lignes écartées : on montre lesquelles et pourquoi -->
      <div v-if="parsed.invalid.length" class="card p-4">
        <h3 class="text-sm font-bold" :style="{ color: 'var(--state-critical)' }">
          {{ t('import.invalidRows', { count: parsed.invalid.length }) }}
        </h3>
        <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto text-xs text-[var(--text-secondary)]">
          <li v-for="entry in parsed.invalid.slice(0, 25)" :key="entry.row">
            {{ t('common.page') }} {{ entry.row }} —
            {{ entry.reasons.map((reason) => (reason === 'nature' ? t('detail.nature') : t('detail.quantity'))).join(', ') }}
          </li>
        </ul>
      </div>

      <div class="flex flex-wrap justify-between gap-2">
        <BaseButton variant="ghost" @click="step = 2">{{ t('common.previous') }}</BaseButton>
        <BaseButton variant="accent" :disabled="!canImport" :loading="busy" @click="runImport">
          {{ t('import.runImport') }}
        </BaseButton>
      </div>
    </section>
  </div>
</template>
