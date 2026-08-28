<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { useAuthStore } from '@/stores/auth'
import { useCarriersStore } from '@/stores/carriers'
import { useUiStore } from '@/stores/ui'

/**
 * Armateurs — les compagnies maritimes du réseau.
 *
 * C'est la même liste que celle de l'application Mobile : elle vit dans
 * `cargo_carriers`, servie par l'API commune. Un armateur enregistré ici
 * apparaît immédiatement dans le sélecteur de l'agent sur son téléphone et
 * dans la liste que le client déroule pour suivre son bateau.
 *
 * L'agent y a droit autant que l'administrateur : c'est lui qui découvre une
 * compagnie au moment de charger un conteneur, et lui refuser
 * l'enregistrement ferait attendre le colis que le siège réponde.
 */
const { t } = useI18n()
const auth = useAuthStore()
const store = useCarriersStore()
const ui = useUiStore()

const editable = computed(() => auth.allowed('carrier.manage'))

onMounted(() => store.load())

/* ------------------------------------------------------------------ */
/*  Enregistrement                                                     */
/* ------------------------------------------------------------------ */

const open = ref(false)
const fieldErrors = ref({})

const form = reactive({ name: '', code: '', trackingUrl: '', priority: false })

function reset() {
  form.name = ''
  form.code = ''
  form.trackingUrl = ''
  form.priority = false
  fieldErrors.value = {}
}

function openForm() {
  reset()
  open.value = true
}

/**
 * `{conteneur}` est obligatoire dans l'adresse de suivi.
 *
 * Le serveur le vérifie aussi — il fait foi — mais le dire avant l'envoi
 * évite un aller-retour pour une faute qui se voit à l'œil. Sans ce repère,
 * le bouton du client ouvrirait la page d'accueil de l'armateur au lieu de
 * la fiche de SON conteneur, et l'erreur ne se verrait qu'au premier clic.
 */
const urlValid = computed(() => {
  const value = form.trackingUrl.trim()
  return /^https?:\/\//i.test(value) && value.includes('{conteneur}')
})

const valid = computed(() => form.name.trim().length > 1 && urlValid.value)

async function submit() {
  if (!valid.value || !editable.value) return

  const result = await store.create({
    name: form.name.trim(),
    code: form.code.trim().toUpperCase(),
    trackingUrl: form.trackingUrl.trim(),
    priority: form.priority,
  })

  if (!result.ok) {
    // Le serveur nomme la colonne `tracking_url` ; le formulaire nomme son
    // champ `trackingUrl`. La traduction tient en une ligne, ici.
    fieldErrors.value = {
      name: result.errors?.nom ?? '',
      code: result.errors?.code ?? '',
      trackingUrl: result.errors?.tracking_url ?? '',
    }
    ui.notify(result.message, 'error')
    return
  }

  open.value = false
  ui.notify(t('carriers.saved'))
}

/* ------------------------------------------------------------------ */
/*  Retrait du menu                                                    */
/* ------------------------------------------------------------------ */

const retiring = ref(null)

async function retire(carrier) {
  retiring.value = carrier.id

  const result = await store.retire(carrier.id)
  retiring.value = null

  if (!result.ok) {
    ui.notify(result.message, 'error')
    return
  }

  ui.notify(t('carriers.retired', { name: carrier.name }))
}

/** Priorité basculée depuis la liste — un aller-retour, pas de formulaire. */
async function togglePriority(carrier) {
  if (!editable.value) return

  const result = await store.update(carrier.id, { priority: !carrier.priority })
  if (!result.ok) ui.notify(result.message, 'error')
}
</script>

<template>
  <div class="space-y-4">
    <section class="card p-4">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('carriers.title') }}</h2>
          <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('carriers.subtitle') }}</p>
        </div>

        <BaseButton v-if="editable" variant="accent" @click="openForm">
          {{ t('carriers.add') }}
        </BaseButton>
      </div>

      <!-- Permission refusée : l'écran reste consultable, l'action non. -->
      <div
        v-if="!editable"
        class="mt-3 flex items-start gap-2 rounded-lg border px-3 py-2.5"
        :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
        <svg class="mt-0.5 size-4 shrink-0 text-[var(--text-muted)]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
          <path d="M6 9V6.5a4 4 0 1 1 8 0V9M5 9h10v7H5V9Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
        </svg>
        <p class="text-xs text-[var(--text-secondary)]">{{ t('common.unauthorized') }}</p>
      </div>

      <div
        v-if="store.error"
        class="mt-3 flex items-start gap-2 rounded-lg border px-3 py-2.5"
        :style="{ borderColor: 'var(--color-red)', background: 'var(--surface-2)' }">
        <p class="text-xs text-[var(--text-secondary)]">{{ store.error.message }}</p>
      </div>
    </section>

    <section class="card overflow-hidden">
      <p v-if="store.loading" class="p-6 text-center text-xs text-[var(--text-muted)]">
        {{ t('common.loading') }}
      </p>

      <EmptyState v-else-if="!store.visible.length" :title="t('carriers.empty')" />

      <ul v-else class="divide-y" :style="{ borderColor: 'var(--border-subtle)' }">
        <li
          v-for="carrier in store.visible"
          :key="carrier.id"
          class="flex flex-wrap items-center gap-3 px-4 py-3">
          <span
            class="grid size-9 shrink-0 place-items-center rounded-lg"
            :style="{ background: 'var(--surface-2)', color: 'var(--text-secondary)' }">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path
                d="M3 17h18l-2 4H5l-2-4Zm2-2V9h14v6M9 9V6h6v3M12 3v3"
                stroke="currentColor"
                stroke-width="1.6"
                stroke-linecap="round"
                stroke-linejoin="round" />
            </svg>
          </span>

          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold text-[var(--text-primary)]">
              {{ carrier.name }}
              <span
                v-if="carrier.priority"
                class="ml-1 align-middle text-[10px] font-bold uppercase tracking-wide text-[var(--text-muted)]">
                {{ t('carriers.priority') }}
              </span>
            </p>
            <p class="truncate text-[11px] text-[var(--text-muted)]">
              <span v-if="carrier.code">{{ carrier.code }} · </span>{{ carrier.trackingUrl }}
            </p>
          </div>

          <div v-if="editable" class="flex shrink-0 items-center gap-2">
            <BaseButton variant="ghost" @click="togglePriority(carrier)">
              {{ carrier.priority ? t('carriers.unpin') : t('carriers.pin') }}
            </BaseButton>
            <BaseButton
              variant="ghost"
              :loading="retiring === carrier.id"
              @click="retire(carrier)">
              {{ t('carriers.retire') }}
            </BaseButton>
          </div>
        </li>
      </ul>

      <p class="border-t px-4 py-2.5 text-[11px] text-[var(--text-muted)]" :style="{ borderColor: 'var(--border-subtle)' }">
        {{ t('carriers.retireHint') }}
      </p>
    </section>

    <!-- Enregistrement -->
    <BaseModal :open="open" :title="t('carriers.add')" @close="open = false">
      <form class="space-y-3" @submit.prevent="submit">
        <BaseField :label="t('carriers.name')" :error="fieldErrors.name ?? ''" required>
          <BaseInput v-model="form.name" placeholder="Maersk" :invalid="Boolean(fieldErrors.name)" />
        </BaseField>

        <BaseField :label="t('carriers.code')" :hint="t('carriers.codeHint')" :error="fieldErrors.code ?? ''">
          <BaseInput v-model="form.code" placeholder="MAEU" :invalid="Boolean(fieldErrors.code)" />
        </BaseField>

        <BaseField
          :label="t('carriers.trackingUrl')"
          :hint="t('carriers.trackingUrlHint')"
          :error="fieldErrors.trackingUrl ?? ''"
          required>
          <BaseInput
            v-model="form.trackingUrl"
            placeholder="https://www.maersk.com/tracking/{conteneur}"
            :invalid="Boolean(fieldErrors.trackingUrl) || (form.trackingUrl.length > 0 && !urlValid)" />
        </BaseField>

        <label class="flex items-center gap-2 text-xs text-[var(--text-secondary)]">
          <input v-model="form.priority" type="checkbox" class="size-4" />
          {{ t('carriers.priorityHint') }}
        </label>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :disabled="!valid" :loading="store.saving" @click="submit">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
