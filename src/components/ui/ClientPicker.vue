<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import { clientsApi } from '@/lib/api'

/**
 * Choix d'un destinataire par son numéro de téléphone.
 *
 * L'agent au comptoir n'a jamais un nom correctement orthographié : il a un
 * numéro, dicté à voix haute, parfois avec l'indicatif, parfois sans. On
 * cherche donc sur le numéro, et le serveur compare les chiffres seuls —
 * « +225 07 01 03 40 » et « 07010340 » désignent le même abonné.
 *
 * Les résultats arrivent classés : correspondance exacte d'abord, puis les
 * numéros qui COMMENCENT par ce qui a été tapé. C'est ce que fait quelqu'un
 * qui compose un numéro de gauche à droite, et c'est la ligne qu'il
 * choisira.
 *
 * Ce composant ne crée rien : il signale par `create` qu'aucun client ne
 * correspond, et laisse le formulaire ouvrir sa saisie manuelle. Créer une
 * fiche depuis un menu déroulant, sur un numéro tapé à moitié, remplirait
 * l'annuaire de doublons.
 */
const props = defineProps({
  modelValue: { type: Object, default: null },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'create'])

const { t } = useI18n()

const query = ref('')
const results = ref([])
const searching = ref(false)
const failed = ref(false)
const open = ref(false)
const highlighted = ref(0)

/** Le client retenu, si le formulaire en a déjà un. */
const selected = computed(() => props.modelValue)

/*
 * Un appel par frappe saturerait le serveur et ferait clignoter la liste :
 * les résultats d'une recherche partielle arriveraient après ceux d'une
 * recherche plus complète. On attend donc une courte pause dans la frappe,
 * et chaque recherche annule la précédente.
 */
let timer = null
let sequence = 0

onBeforeUnmount(() => clearTimeout(timer))

watch(query, (value) => {
  clearTimeout(timer)
  failed.value = false

  const terme = value.trim()

  // Deux caractères ne discriminent rien : la réponse serait l'annuaire
  // entier, et l'agent devrait le lire pour trouver sa ligne.
  if (terme.length < 3) {
    results.value = []
    searching.value = false
    open.value = false
    return
  }

  searching.value = true
  open.value = true

  timer = setTimeout(async () => {
    const appel = ++sequence

    try {
      const trouves = await clientsApi.search(terme)

      // Une réponse arrivée après une frappe plus récente est périmée :
      // l'afficher ferait reculer la liste sous les doigts de l'agent.
      if (appel !== sequence) return

      results.value = trouves
      highlighted.value = 0
    } catch {
      if (appel !== sequence) return
      results.value = []
      failed.value = true
    } finally {
      if (appel === sequence) searching.value = false
    }
  }, 250)
})

function choose(client) {
  emit('update:modelValue', client)
  query.value = ''
  results.value = []
  open.value = false
}

function clear() {
  emit('update:modelValue', null)
  query.value = ''
  results.value = []
}

function startManual() {
  open.value = false
  emit('create', query.value)
}

/* ---------------------------------------------------------------- */
/*  Clavier                                                          */
/* ---------------------------------------------------------------- */

/**
 * La liste se parcourt au clavier.
 *
 * Un agent qui saisit vingt colis d'affilée ne lâche pas le clavier pour
 * viser une ligne à la souris : flèches pour descendre, Entrée pour
 * choisir, Échap pour refermer.
 */
function onKey(event) {
  if (!open.value || results.value.length === 0) return

  if (event.key === 'ArrowDown') {
    event.preventDefault()
    highlighted.value = (highlighted.value + 1) % results.value.length
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    highlighted.value = (highlighted.value - 1 + results.value.length) % results.value.length
  } else if (event.key === 'Enter') {
    event.preventDefault()
    choose(results.value[highlighted.value])
  } else if (event.key === 'Escape') {
    open.value = false
  }
}
</script>

<template>
  <div class="relative">
    <!-- Client retenu : la recherche laisse place à sa fiche -->
    <div
      v-if="selected"
      class="flex items-start justify-between gap-3 rounded-xl border p-3"
      :style="{ borderColor: 'var(--state-good)', background: 'var(--surface-2)' }">
      <div class="min-w-0">
        <p class="text-sm font-bold text-[var(--text-primary)]">{{ selected.name }}</p>
        <p class="font-mono text-xs text-[var(--text-secondary)]">{{ selected.phone }}</p>
        <p class="mt-0.5 text-[11px] text-[var(--text-muted)]">
          <!-- « compte » signale un client qui recevra le colis dans son
               application ; « annuaire » une fiche du comptoir. La
               distinction compte : l'un est notifié, l'autre non. -->
          {{ selected.source === 'compte' ? t('clients.hasAccount') : t('clients.directory') }}
          <span v-if="selected.accountId" class="font-mono"> · {{ selected.accountId }}</span>
        </p>
      </div>

      <button
        v-if="!disabled"
        type="button"
        class="shrink-0 text-[11px] font-semibold text-[var(--text-muted)] underline underline-offset-2 hover:text-[var(--text-primary)]"
        @click="clear">
        {{ t('common.change') }}
      </button>
    </div>

    <template v-else>
      <input
        v-model="query"
        type="tel"
        inputmode="tel"
        autocomplete="off"
        :disabled="disabled"
        :placeholder="t('clients.searchPlaceholder')"
        class="h-11 w-full rounded-xl border bg-[var(--surface-1)] px-3.5 text-sm text-[var(--text-primary)] transition-colors placeholder:text-[var(--text-muted)] disabled:opacity-60"
        :style="{ borderColor: 'var(--border-strong)' }"
        @keydown="onKey"
        @focus="open = results.length > 0" />

      <p class="mt-1 text-[11px] text-[var(--text-muted)]">{{ t('clients.searchHint') }}</p>

      <!-- Résultats -->
      <div
        v-if="open"
        class="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border shadow-lg"
        :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-1)' }">
        <p v-if="searching" class="px-3.5 py-3 text-xs text-[var(--text-muted)]">
          {{ t('common.loading') }}
        </p>

        <p v-else-if="failed" class="px-3.5 py-3 text-xs text-brand-red-600">
          {{ t('clients.searchFailed') }}
        </p>

        <ul v-else-if="results.length" class="max-h-64 overflow-y-auto">
          <li v-for="(client, index) in results" :key="client.accountId ?? client.phone">
            <button
              type="button"
              class="flex w-full items-baseline justify-between gap-3 px-3.5 py-2.5 text-left transition-colors"
              :style="{ background: index === highlighted ? 'var(--surface-3)' : 'transparent' }"
              @mouseenter="highlighted = index"
              @click="choose(client)">
              <span class="min-w-0">
                <span class="block truncate text-sm font-semibold text-[var(--text-primary)]">
                  {{ client.name }}
                </span>
                <span class="block font-mono text-xs text-[var(--text-secondary)]">
                  {{ client.phone }}
                </span>
              </span>

              <span
                v-if="client.source === 'compte'"
                class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide"
                :style="{ background: 'var(--surface-3)', color: 'var(--state-good)' }">
                {{ t('clients.account') }}
              </span>
            </button>
          </li>
        </ul>

        <p v-else class="px-3.5 py-3 text-xs text-[var(--text-muted)]">
          {{ t('clients.none', { query: query.trim() }) }}
        </p>

        <button
          type="button"
          class="block w-full border-t px-3.5 py-2.5 text-left text-xs font-semibold text-[var(--text-primary)] transition-colors hover:bg-[var(--surface-3)]"
          :style="{ borderColor: 'var(--border-subtle)' }"
          @click="startManual">
          {{ t('clients.createWith') }}
        </button>
      </div>
    </template>
  </div>
</template>
