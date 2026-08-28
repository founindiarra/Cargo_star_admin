<script setup>
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ModeBadge from '@/components/ui/ModeBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { agencyById } from '@/data/agencies'
import { downloadCsv, stampedName } from '@/lib/export'
import { formatCbm, formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { STATUSES, UNITS, isLate, nextStatus, statusColorVar } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useShipmentsStore } from '@/stores/shipments'
import { useUiStore } from '@/stores/ui'

const props = defineProps({ id: { type: String, required: true } })

const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const store = useShipmentsStore()
const ui = useUiStore()

const shipment = computed(() => store.byId(props.id))
const lines = computed(() => store.linesOf(props.id))

const upcoming = computed(() => (shipment.value ? nextStatus(shipment.value.status) : null))

/** Étapes du suivi : franchies, en cours, à venir. */
const timeline = computed(() => {
  if (!shipment.value) return []

  return STATUSES.map((status) => {
    const event = shipment.value.events.find((entry) => entry.status === status)
    return {
      status,
      label: t(`status.${status}`),
      color: statusColorVar(status),
      done: Boolean(event),
      current: shipment.value.status === status,
      date: event?.date ?? null,
      agent: event?.agent ?? null,
    }
  })
})

/* ---------------------------------------------------------------- */
/*  Changement de statut                                             */
/* ---------------------------------------------------------------- */

const statusModal = ref(false)
const chosenStatus = ref('')

const statusOptions = computed(() =>
  STATUSES.map((status) => ({ value: status, label: t(`status.${status}`) })),
)

function openStatusModal() {
  chosenStatus.value = upcoming.value ?? shipment.value.status
  statusModal.value = true
}

function applyStatus(status) {
  const result = store.setStatus(props.id, status)

  if (!result.ok) {
    ui.notify(
      result.reason === 'regression' ? t('batch.regression', { count: 1 }) : t('detail.alreadyDelivered'),
      'error',
    )
    return
  }

  ui.notify(t('detail.statusChanged', { count: result.recipients }))
  statusModal.value = false
}

function advance() {
  if (!upcoming.value) {
    ui.notify(t('detail.alreadyDelivered'), 'info')
    return
  }
  applyStatus(upcoming.value)
}

/* ---------------------------------------------------------------- */
/*  Lignes de colisage                                               */
/* ---------------------------------------------------------------- */

const lineModal = ref(false)
const editingLine = ref(null)

const blankLine = () => ({
  baleNumber: '',
  natureFr: '',
  natureZh: '',
  quantity: 1,
  unit: 'CTN',
  cbm: 0,
  amount: 0,
  clientName: '',
  clientPhone: '',
})

const lineForm = reactive(blankLine())

function openLine(line = null) {
  editingLine.value = line?.id ?? null
  Object.assign(lineForm, line ? { ...line } : blankLine())
  lineModal.value = true
}

function saveLine() {
  if (!lineForm.natureFr.trim() && !lineForm.natureZh.trim()) {
    ui.notify(t('import.required'), 'error')
    return
  }

  if (editingLine.value) {
    store.updateLine(editingLine.value, { ...lineForm })
  } else {
    store.addLines(props.id, [{ ...lineForm }])
  }

  lineModal.value = false
}

function removeLine(line) {
  store.removeLine(line.id)
}

const unitOptions = UNITS.map((unit) => ({ value: unit, label: unit }))

/* ---------------------------------------------------------------- */
/*  Export du manifeste                                              */
/* ---------------------------------------------------------------- */

function exportManifest() {
  downloadCsv(
    stampedName(`manifeste-${shipment.value.blNumber}`),
    [
      { key: 'baleNumber', label: t('detail.bale') },
      { key: 'natureFr', label: t('detail.nature') },
      { key: 'natureZh', label: t('detail.natureZh') },
      { key: 'quantity', label: t('detail.quantity') },
      { key: 'unit', label: t('detail.unit') },
      { key: 'cbm', label: t('detail.cbm') },
      { key: 'amount', label: t('detail.lineAmount') },
      { key: 'clientName', label: t('detail.client') },
      { key: 'clientPhone', label: t('detail.phone') },
    ],
    lines.value,
  )
}
</script>

<template>
  <div v-if="!shipment" class="card">
    <EmptyState :title="t('common.noResults')">
      <BaseButton variant="outline" size="sm" @click="router.push({ name: 'shipments' })">
        {{ t('common.back') }}
      </BaseButton>
    </EmptyState>
  </div>

  <div v-else class="space-y-4">
    <!-- En-tête -->
    <div class="card p-4">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
          <RouterLink
            :to="{ name: 'shipments' }"
            class="mb-2 inline-flex items-center gap-1 text-xs font-semibold text-[var(--text-muted)] hover:text-[var(--text-primary)]">
            <svg class="size-3.5" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path d="M12 5 7 10l5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
            </svg>
            {{ t('nav.shipments') }}
          </RouterLink>

          <div class="flex flex-wrap items-center gap-3">
            <h2 class="font-mono text-lg font-extrabold text-[var(--text-primary)]">
              {{ shipment.blNumber }}
            </h2>
            <StatusBadge :status="shipment.status" :late="isLate(shipment)" />
            <ModeBadge :mode="shipment.mode" />
          </div>

          <p class="mt-1 text-xs text-[var(--text-muted)]">
            {{ agencyById(shipment.originAgencyId)?.city }} →
            {{ agencyById(shipment.destAgencyId)?.city }} ·
            {{ shipment.carrier }} · {{ shipment.vessel }}
          </p>
        </div>

        <div class="flex flex-wrap gap-2">
          <BaseButton variant="outline" size="sm" @click="exportManifest">
            {{ t('common.export') }}
          </BaseButton>

          <template v-if="auth.allowed('status.update')">
            <BaseButton variant="outline" size="sm" @click="openStatusModal">
              {{ t('detail.changeStatus') }}
            </BaseButton>
            <BaseButton variant="accent" size="sm" :disabled="!upcoming" @click="advance">
              {{ t('detail.advance') }}
            </BaseButton>
          </template>
        </div>
      </div>

      <!-- Caractéristiques -->
      <dl class="mt-4 grid gap-x-6 gap-y-3 border-t pt-4 sm:grid-cols-3 lg:grid-cols-6"
          :style="{ borderColor: 'var(--border-subtle)' }">
        <div v-for="item in [
          { label: t('shipments.container'), value: shipment.containerNumber, mono: true },
          { label: t('shipments.seal'), value: shipment.sealNumber, mono: true },
          { label: t('shipments.etd'), value: formatDate(shipment.etd, locale) },
          { label: t('shipments.eta'), value: formatDate(shipment.eta, locale) },
          { label: t('shipments.volume'), value: formatCbm(shipment.totalCbm, locale) },
          { label: t('shipments.amount'), value: formatMoney(shipment.totalAmount, locale) },
        ]" :key="item.label">
          <dt class="text-[11px] text-[var(--text-muted)]">{{ item.label }}</dt>
          <dd
            class="mt-0.5 text-sm font-semibold text-[var(--text-primary)]"
            :class="item.mono ? 'font-mono text-xs' : ''">
            {{ item.value || '—' }}
          </dd>
        </div>
      </dl>
    </div>

    <!-- Suivi -->
    <section class="card p-4">
      <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('detail.timeline') }}</h3>

      <ol class="mt-4 grid gap-4 sm:grid-cols-5">
        <li v-for="(step, index) in timeline" :key="step.status" class="relative">
          <!-- Trait de liaison, masqué sur la dernière étape -->
          <span
            v-if="index < timeline.length - 1"
            class="absolute left-3 top-3 hidden h-0.5 w-full sm:block"
            :style="{ background: step.done ? step.color : 'var(--surface-3)' }"
            aria-hidden="true" />

          <span
            class="relative z-10 grid size-6 place-items-center rounded-full border-2"
            :style="{
              background: step.done ? step.color : 'var(--surface-1)',
              borderColor: step.done ? step.color : 'var(--border-strong)',
            }">
            <svg
              v-if="step.done"
              class="size-3 text-white"
              viewBox="0 0 20 20"
              fill="none"
              aria-hidden="true">
              <path d="m5 10 3.5 3.5L15 7" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
          </span>

          <p
            class="mt-2 text-xs"
            :class="step.current ? 'font-extrabold text-[var(--text-primary)]' : 'font-semibold text-[var(--text-secondary)]'">
            {{ step.label }}
          </p>
          <p class="text-[11px] text-[var(--text-muted)]">
            {{ step.date ? formatDateTime(step.date, locale) : '—' }}
          </p>
          <p v-if="step.agent" class="truncate text-[10px] text-[var(--text-muted)]">
            {{ step.agent }}
          </p>
        </li>
      </ol>
    </section>

    <!-- Colisage -->
    <section class="card overflow-hidden">
      <header class="flex flex-wrap items-center justify-between gap-3 px-4 pt-4">
        <div>
          <h3 class="text-sm font-bold text-[var(--text-primary)]">{{ t('detail.manifest') }}</h3>
          <p class="mt-0.5 text-xs text-[var(--text-muted)]">
            {{ t('detail.manifestHint', { count: lines.length }) }}
          </p>
        </div>

        <div class="flex gap-2">
          <BaseButton
            v-if="auth.allowed('import.run')"
            variant="outline"
            size="sm"
            @click="router.push({ name: 'import', query: { expedition: shipment.id } })">
            {{ t('nav.import') }}
          </BaseButton>
          <BaseButton
            v-if="auth.allowed('shipment.edit')"
            variant="primary"
            size="sm"
            @click="openLine()">
            {{ t('detail.addLine') }}
          </BaseButton>
        </div>
      </header>

      <EmptyState
        v-if="!lines.length"
        :title="t('detail.noLines')"
        :hint="t('detail.noLinesHint')"
        class="mt-2" />

      <div v-else class="mt-3 overflow-x-auto">
        <!-- Le manifeste est large et bilingue : il défile horizontalement
             plutôt que de compresser les colonnes jusqu'à l'illisible. -->
        <table class="w-full min-w-[64rem] text-sm">
          <thead>
            <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              <th class="px-4 py-2.5 font-bold">{{ t('detail.bale') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('detail.nature') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('detail.natureZh') }}</th>
              <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.quantity') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('detail.unit') }}</th>
              <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.cbm') }}</th>
              <th class="px-3 py-2.5 text-right font-bold">{{ t('detail.lineAmount') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('detail.client') }}</th>
              <th v-if="auth.allowed('shipment.edit')" class="px-4 py-2.5 text-right font-bold">
                {{ t('common.actions') }}
              </th>
            </tr>
          </thead>

          <tbody>
            <tr
              v-for="line in lines"
              :key="line.id"
              class="border-t transition-colors hover:bg-[var(--surface-2)]"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <td class="px-4 py-2 font-mono text-xs font-semibold">{{ line.baleNumber }}</td>
              <td class="px-3 py-2 text-xs">{{ line.natureFr || '—' }}</td>
              <td class="px-3 py-2 text-xs text-[var(--text-secondary)]">{{ line.natureZh || '—' }}</td>
              <td class="px-3 py-2 text-right text-xs tabular-nums">
                {{ formatNumber(line.quantity, locale) }}
              </td>
              <td class="px-3 py-2">
                <span
                  class="rounded px-1.5 py-0.5 text-[10px] font-bold"
                  :style="{ background: 'var(--surface-3)', color: 'var(--text-secondary)' }">
                  {{ line.unit }}
                </span>
              </td>
              <td class="px-3 py-2 text-right text-xs tabular-nums">
                {{ formatNumber(line.cbm, locale, 2) }}
              </td>
              <td class="px-3 py-2 text-right text-xs font-semibold tabular-nums">
                {{ formatMoney(line.amount, locale) }}
              </td>
              <td class="px-3 py-2 text-xs">
                <p class="truncate">{{ line.clientName || '—' }}</p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">{{ line.clientPhone }}</p>
              </td>

              <td v-if="auth.allowed('shipment.edit')" class="px-4 py-2">
                <div class="flex items-center justify-end gap-1">
                  <button
                    type="button"
                    class="rounded-lg p-1.5 text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-3)]"
                    :title="t('common.edit')"
                    @click="openLine(line)">
                    <span class="sr-only">{{ t('common.edit') }}</span>
                    <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                      <path d="M4 16h3l8-8-3-3-8 8v3Zm9-11 2-2 3 3-2 2" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
                    </svg>
                  </button>
                  <button
                    type="button"
                    class="rounded-lg p-1.5 transition-colors hover:bg-[var(--state-critical-soft)]"
                    :style="{ color: 'var(--state-critical)' }"
                    :title="t('common.delete')"
                    @click="removeLine(line)">
                    <span class="sr-only">{{ t('common.delete') }}</span>
                    <svg class="size-4" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                      <path d="M4 6h12M8 6V4h4v2m1 0v10H7V6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>

          <tfoot>
            <tr
              class="border-t-2 font-bold"
              :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
              <td class="px-4 py-2.5 text-xs" colspan="3">{{ t('common.total') }}</td>
              <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                {{ formatNumber(lines.reduce((sum, line) => sum + line.quantity, 0), locale) }}
              </td>
              <td />
              <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                {{ formatNumber(shipment.totalCbm, locale, 2) }}
              </td>
              <td class="px-3 py-2.5 text-right text-xs tabular-nums">
                {{ formatMoney(shipment.totalAmount, locale) }}
              </td>
              <td :colspan="auth.allowed('shipment.edit') ? 2 : 1" />
            </tr>
          </tfoot>
        </table>
      </div>
    </section>

    <!-- Modale : statut -->
    <BaseModal
      :open="statusModal"
      :title="t('detail.changeStatus')"
      size="sm"
      @close="statusModal = false">
      <BaseField :label="t('status.label')">
        <BaseSelect v-model="chosenStatus" :options="statusOptions" />
      </BaseField>

      <p class="mt-3 text-xs text-[var(--text-muted)]">
        {{ t('batch.alertsPreviewHint', { clients: shipment.clientCount }) }}
      </p>

      <template #footer>
        <BaseButton variant="ghost" @click="statusModal = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="applyStatus(chosenStatus)">
          {{ t('common.confirm') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- Modale : ligne de colisage -->
    <BaseModal
      :open="lineModal"
      :title="editingLine ? t('common.edit') : t('detail.addLine')"
      size="md"
      @close="lineModal = false">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="saveLine">
        <BaseField :label="t('detail.bale')">
          <BaseInput v-model="lineForm.baleNumber" placeholder="B001" />
        </BaseField>

        <BaseField :label="t('detail.client')">
          <BaseInput v-model="lineForm.clientName" />
        </BaseField>

        <BaseField :label="t('detail.nature')" required>
          <BaseInput v-model="lineForm.natureFr" placeholder="Textile — prêt-à-porter" />
        </BaseField>

        <BaseField :label="t('detail.natureZh')">
          <BaseInput v-model="lineForm.natureZh" placeholder="纺织品 — 成衣" />
        </BaseField>

        <BaseField :label="t('detail.quantity')" required>
          <BaseInput v-model="lineForm.quantity" type="number" min="0" />
        </BaseField>

        <BaseField :label="t('detail.unit')">
          <BaseSelect v-model="lineForm.unit" :options="unitOptions" />
        </BaseField>

        <BaseField :label="t('detail.cbm')">
          <BaseInput v-model="lineForm.cbm" type="number" step="0.01" min="0" />
        </BaseField>

        <BaseField :label="t('detail.lineAmount')">
          <BaseInput v-model="lineForm.amount" type="number" min="0" />
        </BaseField>

        <BaseField :label="t('detail.phone')" class="sm:col-span-2">
          <BaseInput v-model="lineForm.clientPhone" placeholder="+225 07 00 00 00 00" />
        </BaseField>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="lineModal = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" @click="saveLine">{{ t('common.save') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
