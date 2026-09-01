<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { claimsApi } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

/**
 * Page Réclamations.
 *
 * Une réclamation arrive de l'application du client, avec ses mots et ses
 * photos. Le Dashboard ne fait que deux choses : la lire et y répondre.
 *
 * On ne peut pas en créer une ici, et c'est délibéré. Un agent qui saisirait
 * la réclamation à la place du client écrirait ses propres mots dans la
 * bouche de quelqu'un d'autre — ce qui est précisément ce qu'une réclamation
 * écrite sert à éviter. Un client qui appelle est invité à déposer depuis
 * l'application, ou l'agent règle le problème sans passer par ici.
 *
 * L'ordre du tableau vient du serveur : ouvertes d'abord, la plus ancienne
 * en tête. C'est l'ordre dans lequel on veut les traiter en arrivant le
 * matin — une réclamation qui dort depuis huit jours doit être la première
 * ligne, pas la dernière.
 */
const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const ui = useUiStore()

const rows = ref([])
const meta = ref({})
const loading = ref(false)
const failed = ref(false)

const filters = reactive({ status: '', subject: '', query: '' })

const canReply = computed(() => auth.allowed('claim.reply'))

async function load() {
  loading.value = true
  failed.value = false

  try {
    const { rows: liste, meta: entete } = await claimsApi.list(filters)
    rows.value = liste
    meta.value = entete
  } catch (error) {
    failed.value = true
    ui.notify(error?.message ?? t('claims.loadFailed'), 'error')
  } finally {
    loading.value = false
  }
}

onMounted(load)

let debounce = null
function onSearch() {
  clearTimeout(debounce)
  debounce = setTimeout(load, 280)
}

/* ------------------------------------------------------------------ */
/*  Vocabulaire                                                        */
/* ------------------------------------------------------------------ */

const SUBJECTS = ['damaged', 'missing', 'delay', 'billing', 'wrong', 'other']
const STATUSES = ['open', 'in_progress', 'resolved', 'rejected', 'withdrawn']

/** Les états qu'un agent peut poser — « retiré » appartient au client seul. */
const ASSIGNABLE = ['open', 'in_progress', 'resolved', 'rejected']

const statusOptions = computed(() => [
  { value: '', label: t('claims.allStatuses') },
  ...STATUSES.map((id) => ({ value: id, label: t(`claims.status_${id}`) })),
])

const subjectOptions = computed(() => [
  { value: '', label: t('claims.allSubjects') },
  ...SUBJECTS.map((id) => ({ value: id, label: t(`claims.subject_${id}`) })),
])

/**
 * Une couleur par état, et une seule qui crie.
 *
 * Le rouge est réservé à « ouverte » : c'est le seul état qui demande une
 * action de notre part. Le mettre aussi sur « refusée » ferait deux rouges
 * dans le tableau, et plus aucun ne serait vu.
 */
const TONE = {
  open: { bg: 'var(--color-red-100)', fg: 'var(--color-red-700)' },
  in_progress: { bg: 'var(--color-amber-100)', fg: 'var(--color-amber-700)' },
  resolved: { bg: 'var(--color-green-100)', fg: 'var(--color-green-700)' },
  rejected: { bg: 'var(--surface-3)', fg: 'var(--text-secondary)' },
  withdrawn: { bg: 'var(--surface-2)', fg: 'var(--text-muted)' },
}

function toneOf(status) {
  return TONE[status] ?? TONE.withdrawn
}

/** Depuis combien de temps elle attend — l'information qui fait agir. */
function waitingDays(iso) {
  const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86_400_000)
  return Number.isNaN(days) ? 0 : Math.max(days, 0)
}

/* ------------------------------------------------------------------ */
/*  Traitement                                                         */
/* ------------------------------------------------------------------ */

const open = ref(null)
const draft = reactive({ response: '', status: '' })
const saving = ref(false)
const photoOpen = ref(null)

function openClaim(row) {
  open.value = row
  draft.response = ''
  // On ne pré-remplit pas l'état : le poser doit être un geste, sinon on
  // clôt par inadvertance en voulant seulement répondre.
  draft.status = ''
}

/**
 * Enregistre la réponse, l'état, ou les deux.
 *
 * Le serveur refuse une clôture sans réponse écrite. On le dit ici aussi,
 * avant l'aller-retour : un bouton qui échouera au clic fait perdre du
 * temps, et l'agent découvrirait la règle par une erreur rouge.
 */
const closing = computed(() => ['resolved', 'rejected'].includes(draft.status))
const needsWord = computed(
  () => closing.value && draft.response.trim() === '' && !(open.value?.response ?? '').trim(),
)

async function submit() {
  if (needsWord.value) return
  if (draft.response.trim() === '' && draft.status === '') return

  saving.value = true

  try {
    const updated = await claimsApi.update(open.value.id, {
      response: draft.response.trim(),
      status: draft.status,
    })

    // On remplace la ligne en place plutôt que de tout recharger : la file
    // est triée par ancienneté, et un rechargement ferait sauter la ligne
    // ailleurs sous les yeux de celui qui vient d'y répondre.
    const index = rows.value.findIndex((entry) => entry.id === updated.id)
    if (index !== -1) rows.value[index] = updated

    open.value = updated
    draft.response = ''
    draft.status = ''

    ui.notify(t('claims.saved'))
  } catch (error) {
    ui.notify(error?.message ?? t('common.error'), 'error')
  } finally {
    saving.value = false
  }
}

function openParcel(reference) {
  if (reference) router.push({ name: 'parcel-by-reference', params: { reference } })
}
</script>

<template>
  <div class="space-y-5">
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div class="max-w-2xl">
        <h2 class="text-lg font-extrabold text-[var(--text-primary)]">{{ t('claims.title') }}</h2>
        <p class="mt-1 text-sm leading-relaxed text-[var(--text-muted)]">{{ t('claims.subtitle') }}</p>
      </div>

      <div class="flex items-center gap-2">
        <span
          v-if="(meta.ouvertes ?? 0) > 0"
          class="rounded-full px-3 py-1.5 text-xs font-bold"
          :style="{ background: 'var(--color-red-100)', color: 'var(--color-red-700)' }">
          {{ t('claims.pending', { count: meta.ouvertes }) }}
        </span>

        <BaseButton variant="ghost" size="sm" :disabled="loading" @click="load">
          {{ t('common.refresh') }}
        </BaseButton>
      </div>
    </header>

    <div class="card p-3">
      <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
        <div class="relative xl:col-span-2">
          <svg
            class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[var(--text-muted)]"
            viewBox="0 0 20 20"
            fill="none"
            aria-hidden="true">
            <circle cx="9" cy="9" r="5.5" stroke="currentColor" stroke-width="1.7" />
            <path d="m13.5 13.5 3 3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
          </svg>
          <input
            v-model="filters.query"
            type="search"
            :placeholder="t('claims.searchPlaceholder')"
            :aria-label="t('common.search')"
            class="h-11 w-full rounded-xl border bg-[var(--surface-1)] pl-9 pr-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }"
            @input="onSearch" />
        </div>

        <BaseSelect v-model="filters.status" :options="statusOptions" @update:model-value="load" />
        <BaseSelect v-model="filters.subject" :options="subjectOptions" @update:model-value="load" />
      </div>
    </div>

    <div class="card overflow-hidden">
      <p v-if="loading && rows.length === 0" class="p-8 text-center text-sm text-[var(--text-muted)]">
        {{ t('common.loading') }}
      </p>

      <EmptyState
        v-else-if="rows.length === 0"
        :title="failed ? t('claims.loadFailed') : t('claims.empty')"
        :hint="failed ? t('claims.loadFailedHint') : t('claims.emptyHint')"
        icon="M12 9v4m0 4h.01M10.3 3.9 2.5 17a2 2 0 0 0 1.7 3h15.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z">
        <BaseButton variant="outline" size="sm" @click="load">{{ t('common.retry') }}</BaseButton>
      </EmptyState>

      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[60rem] text-sm">
          <thead>
            <tr class="sticky-head text-left text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              <th class="px-4 py-2.5 font-bold">{{ t('claims.colRef') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('claims.colClient') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('claims.colSubject') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('claims.colMessage') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('claims.colWaiting') }}</th>
              <th class="px-3 py-2.5 font-bold">{{ t('users.colStatus') }}</th>
              <th class="px-4 py-2.5 text-right font-bold">{{ t('common.actions') }}</th>
            </tr>
          </thead>

          <tbody>
            <tr
              v-for="row in rows"
              :key="row.id"
              class="cursor-pointer border-t transition-colors hover:bg-[var(--surface-2)]"
              :style="{ borderColor: 'var(--border-subtle)' }"
              @click="openClaim(row)">
              <td class="px-4 py-2.5">
                <p class="font-mono text-xs font-bold text-[var(--text-primary)]">{{ row.reference }}</p>
                <button
                  v-if="row.parcelReference"
                  type="button"
                  class="font-mono text-[11px] underline decoration-dotted"
                  :style="{ color: 'var(--color-navy-600)' }"
                  @click.stop="openParcel(row.parcelReference)">
                  {{ row.parcelReference }}
                </button>
                <span v-else class="text-[11px] text-[var(--text-muted)]">{{ t('claims.noParcel') }}</span>
              </td>

              <td class="px-3 py-2.5">
                <p class="truncate text-xs font-semibold text-[var(--text-primary)]">
                  {{ row.client?.name || '—' }}
                </p>
                <p class="truncate text-[11px] text-[var(--text-muted)]">{{ row.client?.phone || '' }}</p>
              </td>

              <td class="px-3 py-2.5 text-xs text-[var(--text-secondary)]">
                {{ t(`claims.subject_${row.subject}`) }}
              </td>

              <td class="max-w-[18rem] px-3 py-2.5">
                <p class="truncate text-xs text-[var(--text-secondary)]">{{ row.message }}</p>
                <p v-if="row.photos.length" class="text-[11px] text-[var(--text-muted)]">
                  {{ t('claims.photoCount', { count: row.photos.length }) }}
                </p>
              </td>

              <!-- Le nombre de jours, pas la date : c'est lui qui fait agir -->
              <td class="px-3 py-2.5">
                <p
                  class="text-xs font-bold"
                  :style="{
                    color:
                      ['open', 'in_progress'].includes(row.status) && waitingDays(row.createdAt) >= 3
                        ? 'var(--color-red-600)'
                        : 'var(--text-secondary)',
                  }"
                  :title="formatDateTime(row.createdAt, locale)">
                  {{ t('claims.days', { count: waitingDays(row.createdAt) }) }}
                </p>
              </td>

              <td class="px-3 py-2.5">
                <span
                  class="rounded-full px-2 py-1 text-[11px] font-bold"
                  :style="{ background: toneOf(row.status).bg, color: toneOf(row.status).fg }">
                  {{ t(`claims.status_${row.status}`) }}
                </span>
              </td>

              <td class="px-4 py-2.5 text-right">
                <BaseButton variant="outline" size="sm" @click.stop="openClaim(row)">
                  {{ canReply ? t('claims.handle') : t('common.details') }}
                </BaseButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- La fiche : ce que le client a écrit, puis ce qu'on lui répond -->
    <BaseModal
      :open="open !== null"
      :title="open?.reference ?? ''"
      :subtitle="open ? t(`claims.subject_${open.subject}`) : ''"
      size="lg"
      @close="open = null">
      <div v-if="open" class="space-y-4">
        <div class="flex flex-wrap items-center gap-2">
          <span
            class="rounded-full px-2.5 py-1 text-[11px] font-bold"
            :style="{ background: toneOf(open.status).bg, color: toneOf(open.status).fg }">
            {{ t(`claims.status_${open.status}`) }}
          </span>
          <span class="text-xs text-[var(--text-muted)]">
            {{ formatDateTime(open.createdAt, locale) }}
          </span>
        </div>

        <div>
          <p class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('claims.colClient') }}
          </p>
          <p class="text-sm font-semibold text-[var(--text-primary)]">{{ open.client?.name }}</p>
          <p class="text-xs text-[var(--text-muted)]">
            {{ open.client?.phone }}
            <span v-if="open.client?.email"> · {{ open.client.email }}</span>
          </p>
        </div>

        <!-- Ses mots, tels quels -->
        <div
          class="rounded-xl p-3 text-sm leading-relaxed text-[var(--text-primary)]"
          :style="{ background: 'var(--surface-2)' }">
          {{ open.message }}
        </div>

        <div v-if="open.photos.length" class="flex flex-wrap gap-2">
          <button
            v-for="photo in open.photos"
            :key="photo"
            type="button"
            class="size-20 overflow-hidden rounded-lg border"
            :style="{ borderColor: 'var(--border-strong)' }"
            @click="photoOpen = photo">
            <img :src="photo" alt="" class="size-full object-cover" />
          </button>
        </div>

        <!-- Ce qui a déjà été répondu -->
        <div
          v-if="open.response"
          class="rounded-xl border-l-4 p-3 text-sm"
          :style="{ borderColor: 'var(--color-navy-600)', background: 'var(--surface-1)' }">
          <p class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('claims.answered') }} · {{ open.respondedBy }}
            <span v-if="open.respondedAt"> · {{ formatDateTime(open.respondedAt, locale) }}</span>
          </p>
          <p class="mt-1 whitespace-pre-line text-[var(--text-primary)]">{{ open.response }}</p>
        </div>

        <!-- La réponse -->
        <div v-if="canReply && open.status !== 'withdrawn'" class="space-y-2">
          <label class="block text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ open.response ? t('claims.addResponse') : t('claims.writeResponse') }}
          </label>
          <textarea
            v-model="draft.response"
            rows="4"
            :placeholder="t('claims.responsePlaceholder')"
            class="w-full rounded-xl border bg-[var(--surface-1)] p-3 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)]"
            :style="{ borderColor: 'var(--border-strong)' }"></textarea>

          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="id in ASSIGNABLE"
              :key="id"
              type="button"
              class="rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors"
              :style="
                draft.status === id
                  ? { background: toneOf(id).bg, color: toneOf(id).fg, borderColor: 'transparent' }
                  : { borderColor: 'var(--border-strong)', color: 'var(--text-secondary)' }
              "
              @click="draft.status = draft.status === id ? '' : id">
              {{ t(`claims.status_${id}`) }}
            </button>
          </div>

          <p v-if="needsWord" class="text-xs font-semibold text-brand-red-600">
            {{ t('claims.needResponse') }}
          </p>
        </div>

        <p v-else-if="open.status === 'withdrawn'" class="text-xs text-[var(--text-muted)]">
          {{ t('claims.withdrawnHint') }}
        </p>
      </div>

      <template #footer>
        <BaseButton variant="ghost" @click="open = null">{{ t('common.close') }}</BaseButton>

        <BaseButton
          v-if="canReply && open && open.status !== 'withdrawn'"
          variant="accent"
          :loading="saving"
          :disabled="needsWord || (draft.response.trim() === '' && draft.status === '')"
          @click="submit">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>

    <!-- La photo en grand : une preuve se regarde, elle ne se devine pas -->
    <BaseModal :open="photoOpen !== null" :title="t('claims.photo')" size="lg" @close="photoOpen = null">
      <img v-if="photoOpen" :src="photoOpen" alt="" class="max-h-[70vh] w-full object-contain" />

      <template #footer>
        <BaseButton variant="ghost" @click="photoOpen = null">{{ t('common.close') }}</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
