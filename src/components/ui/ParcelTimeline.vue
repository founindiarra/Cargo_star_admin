<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { agencyById } from '@/data/agencies'
import { formatDate, formatDateTime } from '@/lib/format'
import { STATUS_ICON, lifecycleFor, statusColorVar } from '@/lib/status'

/**
 * Historique d'un colis, étape par étape.
 *
 * Les étapes non encore franchies restent affichées, en gris : un client
 * qui appelle veut savoir ce qui reste à faire autant que ce qui est fait.
 * Une étape sautée — la préparation, quand l'agence ne prépare pas —
 * disparaît réellement du parcours plutôt que de rester en attente.
 *
 * ── Les deux dates d'arrivée ────────────────────────────────────────────
 *
 * Sous l'étape « Arrivée », et uniquement sous celle-là, la frise porte
 * deux dates au lieu d'une : celle que l'armateur annonce, et celle qu'on
 * constate. C'est là qu'on les cherche — dans le suivi, à l'étape
 * concernée — plutôt que dans une carte séparée plus bas dans l'écran.
 *
 * Elles ne sont jamais fondues en une seule : celle qui est annoncée bouge
 * au gré des retards, celle qui est constatée ne bouge plus. N'en garder
 * qu'une reviendrait à effacer le retard. C'est la même frise que celle de
 * l'application Mobile, aux mêmes dates.
 */
const props = defineProps({
  parcel: { type: Object, required: true },
  /** Volet maritime, quand il est connu : porte les deux dates d'arrivée */
  shipping: { type: Object, default: null },
})

const { t, locale } = useI18n()

const steps = computed(() =>
  lifecycleFor(props.parcel.preparationSkipped, props.parcel.declaredByClient).map((status) => {
    const event = props.parcel.events.find((entry) => entry.status === status)
    return {
      status,
      done: Boolean(event),
      date: event?.date ?? null,
      agencyId: event?.agencyId ?? null,
      agentName: event?.agentName ?? null,
      note: event?.note ?? null,
      viaBatch: Boolean(event?.viaBatch),
      viaScan: Boolean(event?.viaScan),
    }
  }),
)

/** Vrai dès qu'une des deux dates existe — donc avant l'arrivée. */
const hasArrivalDates = computed(() =>
  Boolean(props.shipping?.eta || props.shipping?.arrivedAt),
)

/**
 * L'écart entre la date annoncée et la date constatée.
 *
 * Tant que le bateau n'est pas arrivé, on ne calcule rien : un retard
 * supposé n'est pas un retard.
 */
const delay = computed(() => {
  const announced = props.shipping?.eta
  const actual = props.shipping?.arrivedAt
  if (!announced || !actual) return null

  const a = new Date(announced).getTime()
  const b = new Date(actual).getTime()
  if (Number.isNaN(a) || Number.isNaN(b)) return null

  return Math.round((b - a) / 86_400_000)
})
</script>

<template>
  <ol class="space-y-0">
    <li v-for="(step, index) in steps" :key="step.status" class="flex gap-3">
      <!-- Colonne du fil : pastille + trait vers l'étape suivante -->
      <div class="flex flex-col items-center">
        <span
          class="grid size-8 shrink-0 place-items-center rounded-full border-2"
          :style="{
            borderColor: step.done ? statusColorVar(step.status) : 'var(--border-strong)',
            background: step.done ? statusColorVar(step.status) : 'var(--surface-1)',
            color: step.done ? '#fff' : 'var(--text-muted)',
          }">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
              :d="STATUS_ICON[step.status]"
              stroke="currentColor"
              stroke-width="1.7"
              stroke-linecap="round"
              stroke-linejoin="round" />
          </svg>
        </span>

        <span
          v-if="index < steps.length - 1"
          class="w-0.5 flex-1"
          :style="{ background: step.done ? statusColorVar(step.status) : 'var(--border-subtle)' }"
          aria-hidden="true" />
      </div>

      <div class="min-w-0 flex-1 pb-5">
        <div class="flex flex-wrap items-baseline gap-x-2">
          <p
            class="text-sm font-semibold"
            :style="{ color: step.done ? 'var(--text-primary)' : 'var(--text-muted)' }">
            {{ t(`status.${step.status}`) }}
          </p>

          <span v-if="step.viaScan" class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('parcels.viaScan') }}
          </span>
          <span v-else-if="step.viaBatch" class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('parcels.viaBatch') }}
          </span>
        </div>

        <p v-if="step.done" class="mt-0.5 text-xs text-[var(--text-secondary)]">
          {{ formatDateTime(step.date, locale) }}
          <span v-if="step.agencyId" class="text-[var(--text-muted)]">
            · {{ agencyById(step.agencyId)?.city }}
          </span>
          <span v-if="step.agentName" class="text-[var(--text-muted)]"> · {{ step.agentName }}</span>
        </p>
        <p v-else class="mt-0.5 text-xs text-[var(--text-muted)]">
          {{ t(`statusHint.${step.status}`) }}
        </p>

        <p v-if="step.note" class="mt-1 text-xs italic text-[var(--text-muted)]">{{ step.note }}</p>

        <!-- Les deux dates du bateau, juste sous l'étape « Arrivée ». -->
        <div
          v-if="step.status === 'arrived' && hasArrivalDates"
          class="mt-2 rounded-lg border px-3 py-2"
          :style="{ borderColor: 'var(--border-subtle)', background: 'var(--surface-2)' }">
          <div class="flex flex-wrap gap-x-6 gap-y-2">
            <div>
              <p class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipping.eta') }}
              </p>
              <p class="text-sm font-bold text-[var(--text-primary)]">
                {{ shipping.eta ? formatDate(shipping.eta, locale) : '—' }}
              </p>
            </div>

            <div>
              <p class="text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('shipping.actualArrival') }}
              </p>
              <p
                class="text-sm font-bold"
                :style="{ color: shipping.arrivedAt ? 'var(--color-green)' : 'var(--text-muted)' }">
                {{ shipping.arrivedAt ? formatDate(shipping.arrivedAt, locale) : t('shipping.pending') }}
              </p>
            </div>
          </div>

          <p
            v-if="delay !== null"
            class="mt-1.5 text-xs font-semibold"
            :style="{ color: delay > 0 ? 'var(--color-red)' : 'var(--color-green)' }">
            {{ delay > 0 ? t('shipping.delayed', { days: delay }) : t('shipping.onTime') }}
          </p>
        </div>
      </div>
    </li>
  </ol>
</template>
