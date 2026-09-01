<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { formatDate } from '@/lib/format'
import { carrierTrackingUrl, shippingApi } from '@/lib/api'
import { useAuthStore } from '@/stores/auth'
import { useCarriersStore } from '@/stores/carriers'
import { useUiStore } from '@/stores/ui'

/**
 * Volet maritime d'un colis — armateur, conteneur, les deux dates.
 *
 * Ces informations ne vivent pas dans le jeu local du Dashboard : elles
 * sont dans `cargo_parcels`, servies par l'API commune, et ce sont les
 * MÊMES lignes que celles de l'application Mobile. Un conteneur saisi ici
 * apparaît sur le téléphone de l'agent et dans l'espace du client.
 *
 * ── Les deux dates ──────────────────────────────────────────────────────
 *
 * `eta` est ce que l'armateur ANNONCE et qui bouge au gré des retards ;
 * `arrivedAt` est ce qui S'EST PRODUIT et ne bouge plus. Les deux se
 * saisissent ici, au même endroit que le conteneur — c'est le geste réel de
 * l'agent — et ne se confondent jamais en base.
 *
 * Elles s'affichent aussi dans la frise, sous l'étape « Arrivée ». Cette
 * carte-ci porte le conteneur et l'accès au suivi du navire ; la frise
 * porte les dates. Les répéter aux deux endroits donnerait deux sources
 * pour une seule information, et l'une des deux finirait par diverger.
 */
const props = defineProps({
  parcel: { type: Object, required: true },
})

const emit = defineEmits(['loaded'])

const { t, locale } = useI18n()
const auth = useAuthStore()
const carriers = useCarriersStore()
const ui = useUiStore()

/** Le rattachement à un conteneur est une modification du colis. */
const editable = computed(() => auth.allowed('parcel.edit'))

const shipping = ref(null)
const loading = ref(false)
/**
 * Vrai quand ce colis n'existe pas dans la base commune.
 *
 * Le Dashboard affiche encore un jeu de démonstration local à côté des
 * colis réels ; un colis de démonstration n'a pas de volet maritime, et ce
 * n'est pas une erreur à signaler à l'utilisateur.
 */
const unknownToApi = ref(false)

async function load() {
  loading.value = true

  try {
    shipping.value = await shippingApi.tracking(props.parcel.id)
    unknownToApi.value = false
    emit('loaded', shipping.value)
  } catch {
    shipping.value = null
    unknownToApi.value = true
    emit('loaded', null)
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  load()
  carriers.ensureLoaded()
})

watch(() => props.parcel.id, load)

/* ------------------------------------------------------------------ */
/*  Saisie                                                             */
/* ------------------------------------------------------------------ */

const open = ref(false)
const saving = ref(false)
const fieldErrors = ref({})

const form = reactive({ carrier: '', containerNumber: '', eta: '', arrivedAt: '' })

/** Une date ISO de la base → la valeur d'un `<input type="date">`. */
function toDateInput(value) {
  return value ? String(value).slice(0, 10) : ''
}

function openForm() {
  form.carrier = shipping.value?.carrier?.id ?? ''
  form.containerNumber = shipping.value?.containerNumber ?? ''
  form.eta = toDateInput(shipping.value?.eta)
  form.arrivedAt = toDateInput(shipping.value?.arrivedAt)
  fieldErrors.value = {}
  open.value = true
}

const carrierOptions = computed(() => [
  { value: '', label: t('shipping.noCarrier') },
  ...carriers.visible.map((carrier) => ({ value: carrier.id, label: carrier.name })),
])

async function submit() {
  if (!editable.value) return

  saving.value = true
  fieldErrors.value = {}

  try {
    await shippingApi.setTransport(props.parcel.id, {
      carrier: form.carrier,
      containerNumber: form.containerNumber.trim(),
      eta: form.eta,
      arrivedAt: form.arrivedAt,
    })

    await load()
    open.value = false
    ui.notify(t('shipping.saved'))
  } catch (cause) {
    // Le serveur nomme les colonnes ; le formulaire nomme ses champs.
    const errors = cause?.errors ?? {}
    fieldErrors.value = {
      carrier: errors.armateur ?? '',
      containerNumber: errors.conteneur ?? '',
      eta: errors.eta ?? '',
      arrivedAt: errors.arrivee_reelle ?? '',
    }
    ui.notify(cause?.message ?? t('common.error'), 'error')
  } finally {
    saving.value = false
  }
}

/* ------------------------------------------------------------------ */
/*  Suivi du navire                                                    */
/* ------------------------------------------------------------------ */

/**
 * L'armateur retenu pour le suivi.
 *
 * Celui du colis par défaut. Le sélecteur permet d'en consulter un autre —
 * utile quand un conteneur voyage sous un autre pavillon que prévu — sans
 * rien modifier : c'est une destination de consultation, pas un constat.
 */
const followed = ref('')

watch(shipping, (value) => {
  followed.value = value?.carrier?.id ?? ''
})

const followedCarrier = computed(
  () => carriers.visible.find((carrier) => carrier.id === followed.value) ?? null,
)

const trackingUrl = computed(() => {
  if (!shipping.value?.containerNumber) return null

  // Le gabarit du serveur d'abord : il fait autorité pour l'armateur
  // enregistré. Sinon on compose avec celui que l'utilisateur a choisi.
  if (followedCarrier.value) {
    return carrierTrackingUrl(followedCarrier.value, shipping.value.containerNumber)
  }

  return shipping.value.trackingUrl
})

/**
 * Ouvre la page de suivi de l'armateur, conteneur pré-rempli.
 *
 * `noopener` : la page ouverte ne doit pas pouvoir manipuler celle du
 * Dashboard, qui porte une session.
 */
function openTracking() {
  if (!trackingUrl.value) return
  window.open(trackingUrl.value, '_blank', 'noopener,noreferrer')
}
</script>

<template>
  <section class="card p-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('shipping.title') }}</h2>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('shipping.subtitle') }}</p>
      </div>

      <BaseButton v-if="editable && !unknownToApi" variant="outline" size="sm" @click="openForm">
        {{ t('shipping.edit') }}
      </BaseButton>
    </div>

    <p v-if="loading" class="mt-3 text-xs text-[var(--text-muted)]">{{ t('common.loading') }}</p>

    <p v-else-if="unknownToApi" class="mt-3 text-xs text-[var(--text-muted)]">
      {{ t('shipping.notShared') }}
    </p>

    <template v-else>
      <dl class="mt-4 grid gap-3 sm:grid-cols-2">
        <div>
          <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('shipping.carrier') }}
          </dt>
          <dd class="text-sm font-semibold text-[var(--text-primary)]">
            {{ shipping?.carrier?.name ?? '—' }}
          </dd>
        </div>

        <div>
          <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('shipping.container') }}
          </dt>
          <dd class="font-mono text-sm font-bold tracking-wider text-[var(--text-primary)]">
            {{ shipping?.containerNumber ?? '—' }}
          </dd>
        </div>

        <!-- Départ prévu, avant l'arrivée prévue : c'est l'ordre du
             voyage, et l'ordre dans lequel le client pose ses questions. -->
        <div>
          <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('shipping.etd') }}
          </dt>
          <dd class="text-sm font-semibold text-[var(--text-primary)]">
            {{ shipping?.etd ? formatDate(shipping.etd, locale) : '—' }}
          </dd>
        </div>

        <div>
          <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('shipping.eta') }}
          </dt>
          <dd class="text-sm font-semibold text-[var(--text-primary)]">
            {{ shipping?.eta ? formatDate(shipping.eta, locale) : '—' }}
          </dd>
        </div>

        <div>
          <dt class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
            {{ t('shipping.actualArrival') }}
          </dt>
          <dd
            class="text-sm font-semibold"
            :style="{ color: shipping?.arrivedAt ? 'var(--color-green)' : 'var(--text-muted)' }">
            {{ shipping?.arrivedAt ? formatDate(shipping.arrivedAt, locale) : t('shipping.pending') }}
          </dd>
        </div>
      </dl>

      <!-- Suivi du navire : choix de l'armateur, puis sa page officielle -->
      <div
        v-if="shipping?.containerNumber"
        class="mt-4 border-t pt-3"
        :style="{ borderColor: 'var(--border-subtle)' }">
        <p class="text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
          {{ t('shipping.follow') }}
        </p>

        <div class="mt-2 flex flex-wrap items-end gap-2">
          <div class="min-w-48 flex-1">
            <BaseSelect v-model="followed" :options="carrierOptions" />
          </div>

          <BaseButton
            variant="primary"
            size="sm"
            :disabled="!trackingUrl"
            @click="openTracking">
            {{ t('shipping.openTracking') }}
          </BaseButton>
        </div>

        <!--
          Pas de carte : la position en temps réel demande un abonnement à
          l'API de l'armateur. Tant qu'il n'y en a pas, la seule donnée
          honnête est celle de la page officielle, que le bouton ouvre avec
          le conteneur pré-rempli. Le serveur le dit lui-même.
        -->
        <p v-if="shipping?.positionUnavailable" class="mt-2 text-xs text-[var(--text-muted)]">
          {{ shipping.positionUnavailable }}
        </p>
      </div>
    </template>

    <!-- Saisie du conteneur et des deux dates -->
    <BaseModal :open="open" :title="t('shipping.edit')" @close="open = false">
      <form class="space-y-3" @submit.prevent="submit">
        <BaseField :label="t('shipping.carrier')" :error="fieldErrors.carrier ?? ''">
          <BaseSelect v-model="form.carrier" :options="carrierOptions" />
        </BaseField>

        <BaseField
          :label="t('shipping.container')"
          :hint="t('shipping.containerHint')"
          :error="fieldErrors.containerNumber ?? ''">
          <BaseInput v-model="form.containerNumber" placeholder="CSQU3054383" />
        </BaseField>

        <div class="grid gap-3 sm:grid-cols-2">
          <BaseField
            :label="t('shipping.eta')"
            :hint="t('shipping.etaHint')"
            :error="fieldErrors.eta ?? ''">
            <BaseInput v-model="form.eta" type="date" />
          </BaseField>

          <BaseField
            :label="t('shipping.actualArrival')"
            :hint="t('shipping.actualArrivalHint')"
            :error="fieldErrors.arrivedAt ?? ''">
            <BaseInput v-model="form.arrivedAt" type="date" />
          </BaseField>
        </div>
      </form>

      <template #footer>
        <BaseButton variant="ghost" @click="open = false">{{ t('common.cancel') }}</BaseButton>
        <BaseButton variant="accent" :loading="saving" @click="submit">
          {{ t('common.save') }}
        </BaseButton>
      </template>
    </BaseModal>
  </section>
</template>
