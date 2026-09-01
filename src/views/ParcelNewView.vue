<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import ClientPicker from '@/components/ui/ClientPicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PhotoField from '@/components/ui/PhotoField.vue'
import { AGENCIES, DESTINATION_AGENCIES, ORIGIN_AGENCIES } from '@/data/agencies'
import { DESTINATION_CITIES, DESTINATION_COUNTRY, cityById, needsTransfer } from '@/data/destinations'
import { tariffsUnset } from '@/data/parcels'
import { clientsApi } from '@/lib/api'
import { formatMoney, formatNumber, formatRate } from '@/lib/format'
import { computePricing } from '@/lib/parcels'
import { MODES, unitForMode } from '@/lib/status'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useCarriersStore } from '@/stores/carriers'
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
const carriers = useCarriersStore()
const ui = useUiStore()

const allowed = computed(() => auth.allowed('parcel.create'))

/* ---------------------------------------------------------------- */
/*  Formulaire                                                       */
/* ---------------------------------------------------------------- */

/*
 * Le trajet est celui de la ligne exploitée : Chine → Côte d'Ivoire.
 *
 * L'agent ne le choisit pas, parce qu'il n'y a rien à choisir. Un menu à six
 * agences de départ quand un seul conteneur part de Chine, ce sont cinq
 * occasions de se tromper par jour — et un colis parti avec la mauvaise
 * origine ne se rattrape qu'au débarquement.
 *
 * Le départ reste présélectionné sur l'agence de la session quand elle est
 * chinoise : l'agent de Guangzhou enregistre des départs de Guangzhou, et ça
 * restera vrai le jour où une deuxième ligne ouvrira.
 */
const CHINE = ORIGIN_AGENCIES.filter((agency) => agency.countryCode === 'CN')

const defaultOrigin =
  CHINE.find((agency) => agency.id === auth.user?.agencyId)?.id ??
  CHINE[0]?.id ??
  ORIGIN_AGENCIES[0].id

/**
 * L'arrivée est Abidjan pour tout le monde : c'est là que le conteneur est
 * dédouané, y compris pour un colis qui repartira ensuite vers Bouaké.
 */
const defaultDestination =
  DESTINATION_AGENCIES.find((agency) => agency.countryCode === 'CI')?.id ??
  DESTINATION_AGENCIES[0].id

const form = reactive({
  photos: [],
  productName: '',
  description: '',
  quantity: '1',
  declaredCost: '',
  // CARGO STAR est l'expéditeur par défaut : c'est elle qui charge le
  // conteneur. L'agent ne le retape pas cinquante fois par jour, mais le
  // champ reste modifiable — un envoi pour compte de tiers existe.
  senderName: 'CARGO STAR',
  recipientName: '',
  recipientPhone: '',
  recipientEmail: '',
  destinationCityId: DESTINATION_CITIES[0].id,
  transferFee: '',
  transferNote: '',
  /*
   * Le conteneur est CHOISI parmi les expéditions ouvertes, pas tapé.
   *
   * L'armateur, le numéro et la date de départ en découlent : c'est le
   * serveur qui les recopie sur le colis. Les faire ressaisir colis par
   * colis garantissait qu'un chiffre finirait par sauter, et qu'un carton
   * partirait avec un numéro qui n'est celui d'aucun conteneur réel.
   */
  // Prix au m³ ou au kg consenti à ce client. Vide = tarif du barème.
  unitRate: '',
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

/**
 * Le destinataire est un client de l'annuaire, choisi par son numéro.
 *
 * Le ressaisir à chaque colis produirait autant d'orthographes que d'agents
 * pour la même personne — et, au retrait, un client qui ne retrouve pas son
 * colis parce qu'il est enregistré sous « Kone A. » et non « Awa Koné ».
 *
 * Un client inconnu de l'annuaire n'empêche rien : ses coordonnées se
 * saisissent à la main, et il rejoint l'annuaire à l'enregistrement.
 */
const client = ref(null)
const manual = ref(false)

watch(client, (value) => {
  if (!value) return
  manual.value = false
  form.recipientName = value.name
  form.recipientPhone = value.phone
  form.recipientEmail = value.email ?? ''
})

/** Ouvre la saisie manuelle, pré-remplie du numéro déjà tapé. */
function startManual(query) {
  manual.value = true
  client.value = null
  if (query && !form.recipientPhone) form.recipientPhone = query.trim()
}

/**
 * Enregistre le destinataire dans l'annuaire au moment de l'enregistrement.
 *
 * Fait au fil de l'eau plutôt que dans un écran séparé : un client créé ici
 * est retrouvable au colis suivant par son seul numéro, alors qu'un
 * destinataire libre devrait être ressaisi à chaque fois.
 */
async function rememberClient() {
  const [prenom, ...reste] = form.recipientName.trim().split(/\s+/)

  try {
    return await clientsApi.create({
      firstName: prenom,
      lastName: reste.join(' '),
      phone: form.recipientPhone.trim(),
      email: form.recipientEmail.trim(),
      city: cityLabel.value,
      country: DESTINATION_COUNTRY,
    })
  } catch {
    // L'annuaire n'est pas une condition de l'enregistrement : le colis part
    // quand même, avec un destinataire libre.
    return null
  }
}

/* ---------------------------------------------------------------- */
/*  Options                                                          */
/* ---------------------------------------------------------------- */

const modeOptions = computed(() => MODES.map((mode) => ({ value: mode, label: t(`mode.${mode}`) })))
/** Le libellé du départ, figé : « Chine · Guangzhou » plutôt qu'un menu. */
const originLabel = computed(() => {
  const agence = AGENCIES.find((item) => item.id === form.originAgencyId)
  return agence ? `${agence.country} · ${agence.city}` : 'Chine'
})

const cityOptions = computed(() =>
  DESTINATION_CITIES.map((city) => ({ value: city.id, label: city.name })),
)

const cityLabel = computed(() => cityById(form.destinationCityId).name)

/** Vrai pour Bouaké : le colis repart d'Abidjan par la route. */
const transferable = computed(() => needsTransfer(form.destinationCityId))

/**
 * Vrai tant qu'aucun tarif n'est saisi.
 *
 * Sans cette garde, le formulaire annoncerait « 0 F CFA » au client — un
 * montant qui a l'air d'un prix. Mieux vaut dire que le barème est vide et
 * renvoyer vers l'écran qui le remplit.
 */
const noTariffs = computed(() => tariffsUnset(store.tariffs))

/** Le tarif du barème pour le mode choisi, montré en repère sous le champ. */
const rateForMode = computed(() =>
  form.mode === 'groupage' ? store.tariffs.groupagePerCbm : store.tariffs.seaPerCbm,
)

/**
 * Les armateurs, chargés depuis la base.
 *
 * Maersk et MSC remontent en tête — ce sont ceux qu'on rattache le plus
 * souvent, et dérouler toute la liste vingt fois par jour pour les
 * atteindre est exactement le genre de frottement qui fait qu'on ne
 * renseigne plus le conteneur.
 */
onMounted(() => {
  carriers.ensureLoaded()
  // Les conteneurs ouverts alimentent le menu : sans ce chargement, un
  // agent ne pourrait rattacher son colis à rien.
  shipments.load()
})

/**
 * Les conteneurs encore chargeables.
 *
 * Seuls ceux qui ne sont PAS partis sont proposés : dérouler l'historique
 * complet pour atteindre celui qu'on charge aujourd'hui serait une corvée
 * qui grandit chaque mois, et le risque de rattacher un colis à un
 * conteneur déjà en mer grandirait avec.
 */
const openShipmentOptions = computed(() =>
  shipments.openShipments.map((shipment) => ({
    value: shipment.id,
    label: [shipment.containerNumber || shipment.blNumber, shipment.carrierName]
      .filter(Boolean)
      .join(' · '),
  })),
)

const pickedShipment = computed(
  () => shipments.openShipments.find((shipment) => shipment.id === form.shipmentId) ?? null,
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
    // Le supplément de transfert compte dans le prix annoncé au comptoir :
    // l'omettre de l'aperçu ferait dire à l'agent un montant que la facture
    // démentira.
    transferFee: transferable.value ? Number(form.transferFee) || 0 : 0,
    // Le tarif négocié entre dans l'aperçu : c'est le montant que l'agent
    // annonce au client, il doit être celui de la facture.
    unitRate: form.unitRate === '' ? undefined : Number(form.unitRate),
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

  /*
   * Le nom identifie le destinataire au retrait, le numéro permet de le
   * joindre à l'arrivée. Aucun des deux n'est facultatif : un colis sans
   * l'un ou l'autre finit au fond de l'entrepôt.
   */
  if (!client.value) {
    if (form.recipientName.trim().length < 2) errors.recipientName = t('common.required')
    if (form.recipientPhone.replace(/\D/g, '').length < 6) {
      errors.recipientPhone = t('parcels.err.phone')
    }
  }

  // Zéro est refusé : un transport gratuit se décide par un prix imposé et
  // un motif, pas par un tarif nul qu'on aurait pu taper par accident.
  if (form.unitRate !== '' && !(Number(form.unitRate) > 0)) {
    errors.unitRate = t('parcels.err.unitRate')
  }

  if (transferable.value && form.transferFee !== '' && !(Number(form.transferFee) >= 0)) {
    errors.transferFee = t('parcels.err.transferFee')
  }

  return Object.keys(errors).length === 0
}

const submitting = ref(false)

async function submit() {
  if (!validate()) {
    ui.notify(t('parcels.err.incomplete'), 'error')
    return
  }

  submitting.value = true

  const measure = Number(form.measure)

  /*
   * Un destinataire saisi à la main rejoint l'annuaire au passage.
   *
   * Sans cela, le même client serait ressaisi à chaque colis, avec une
   * orthographe différente à chaque fois — et introuvable par téléphone la
   * fois d'après, ce qui est précisément ce que l'annuaire évite.
   */
  const compte = client.value ?? (await rememberClient())

  const recipient = {
    kind: compte ? 'account' : 'guest',
    accountId: compte?.accountId ?? null,
    name: (compte?.name ?? form.recipientName).trim(),
    phone: (compte?.phone ?? form.recipientPhone).trim(),
    email: (compte?.email ?? form.recipientEmail) || null,
    city: cityLabel.value,
    country: DESTINATION_COUNTRY,
  }

  const result = await store.createParcel({
    photos: form.photos,
    productName: form.productName.trim(),
    description: form.description.trim(),
    quantity: Number(form.quantity),
    declaredCost: Number(form.declaredCost) || 0,
    senderName: form.senderName.trim(),
    recipient,
    unitRate: form.unitRate === '' ? null : Number(form.unitRate),
    mode: form.mode,
    cbm: unit.value === 'cbm' ? measure : null,
    weightKg: unit.value === 'kg' ? measure : null,
    originAgencyId: form.originAgencyId,
    destinationAgencyId: form.destinationAgencyId,
    destinationCity: cityLabel.value,
    transferFee: transferable.value ? Number(form.transferFee) || 0 : 0,
    transferNote: transferable.value ? form.transferNote.trim() : '',
    shipmentId: form.shipmentId || null,
    preparationSkipped: form.preparationSkipped,
  })

  submitting.value = false

  if (!result.ok) {
    // Un refus du serveur porte sa propre cause — champ manquant, agence
    // hors périmètre. La remplacer par un libellé générique ferait perdre
    // la seule information qui permet de corriger.
    ui.notify(result.error?.message || t(`parcels.err.${result.reason}`), 'error')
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

        <BaseField :label="t('clients.phone')" :hint="t('clients.phoneHint')" required>
          <ClientPicker v-model="client" @create="startManual" />
        </BaseField>

        <!-- Saisie libre : le client n'est pas encore à l'annuaire -->
        <div v-if="!client && manual" class="mt-3 grid gap-3 sm:grid-cols-2">
          <BaseField :label="t('parcels.recipientName')" required :error="errors.recipientName">
            <BaseInput v-model="form.recipientName" :invalid="Boolean(errors.recipientName)" />
          </BaseField>

          <BaseField :label="t('parcels.phone')" required :error="errors.recipientPhone">
            <BaseInput
              v-model="form.recipientPhone"
              type="tel"
              placeholder="+225 07 01 03 40"
              :invalid="Boolean(errors.recipientPhone)" />
          </BaseField>

          <BaseField :label="t('parcels.email')" :hint="t('common.optional')" class="sm:col-span-2">
            <BaseInput v-model="form.recipientEmail" type="email" />
          </BaseField>

          <p class="text-xs text-[var(--text-muted)] sm:col-span-2">
            {{ t('clients.willRemember') }}
          </p>
        </div>
      </section>

      <!-- Arrivée -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.arrival') }}</h2>

        <div class="grid gap-3 sm:grid-cols-2">
          <BaseField :label="t('parcels.country')" :hint="t('parcels.countryFixed')">
            <!--
              Un seul pays desservi. Un menu déroulant à un seul choix ferait
              croire qu'il y en a d'autres, et pousserait à le dérouler pour
              vérifier — cinquante fois par jour.
            -->
            <p
              class="flex h-11 items-center rounded-xl border px-3.5 text-sm font-semibold text-[var(--text-primary)]"
              :style="{ borderColor: 'var(--border-subtle)', background: 'var(--surface-2)' }">
              {{ DESTINATION_COUNTRY }}
            </p>
          </BaseField>

          <BaseField :label="t('parcels.city')" required>
            <BaseSelect v-model="form.destinationCityId" :options="cityOptions" />
          </BaseField>
        </div>

        <!-- Bouaké : acheminement routier depuis Abidjan -->
        <div
          v-if="transferable"
          class="mt-3 rounded-xl border p-3"
          :style="{ borderColor: 'var(--border-strong)', background: 'var(--surface-2)' }">
          <p class="text-xs font-bold text-[var(--text-primary)]">{{ t('parcels.transfer') }}</p>
          <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('parcels.transferHint') }}</p>

          <div class="mt-2.5 grid gap-3 sm:grid-cols-2">
            <BaseField :label="t('parcels.transferFee')" :error="errors.transferFee">
              <BaseInput
                v-model="form.transferFee"
                type="number"
                min="0"
                step="500"
                :placeholder="t('parcels.transferLater')"
                :invalid="Boolean(errors.transferFee)" />
            </BaseField>

            <BaseField :label="t('parcels.transferNote')" :hint="t('common.optional')">
              <BaseInput
                v-model="form.transferNote"
                :placeholder="t('parcels.transferNotePlaceholder')" />
            </BaseField>
          </div>
        </div>
      </section>

      <!-- Conteneur : choisi parmi les expéditions encore ouvertes -->
      <section class="card p-4">
        <h2 class="text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.shippingBlock') }}</h2>
        <p class="mt-0.5 text-xs text-[var(--text-muted)]">{{ t('parcels.shippingBlockHint') }}</p>

        <BaseField
          class="mt-3"
          :label="t('parcels.container')"
          :hint="t('parcels.containerPickHint')"
          :error="errors.shipmentId">
          <BaseSelect
            v-model="form.shipmentId"
            :options="openShipmentOptions"
            :placeholder="t('parcels.carrierLater')" />
        </BaseField>

        <!-- Ce que le conteneur choisi apporte : armateur, numéro, départ.
             Affiché plutôt que ressaisi — l'agent vérifie d'un coup d'œil
             qu'il a pris le bon. -->
        <div
          v-if="pickedShipment"
          class="mt-3 grid gap-2 rounded-xl border p-3 text-xs sm:grid-cols-3"
          :style="{ borderColor: 'var(--border-subtle)', background: 'var(--surface-2)' }">
          <p>
            <span class="block text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('shipping.carrier') }}
            </span>
            <span class="font-semibold text-[var(--text-primary)]">
              {{ pickedShipment.carrierName || '—' }}
            </span>
          </p>
          <p>
            <span class="block text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('shipping.container') }}
            </span>
            <span class="font-mono font-semibold text-[var(--text-primary)]">
              {{ pickedShipment.containerNumber || '—' }}
            </span>
          </p>
          <p>
            <span class="block text-[11px] uppercase tracking-wide text-[var(--text-muted)]">
              {{ t('parcels.etd') }}
            </span>
            <span class="font-semibold text-[var(--text-primary)]">
              {{ pickedShipment.etd ? formatDate(pickedShipment.etd, locale) : '—' }}
            </span>
          </p>
        </div>

        <p v-else-if="!openShipmentOptions.length" class="mt-3 text-xs text-[var(--text-muted)]">
          {{ t('parcels.noOpenShipment') }}
        </p>
      </section>

      <!-- Transport -->
      <section class="card p-4">
        <h2 class="mb-3 text-sm font-bold text-[var(--text-primary)]">{{ t('parcels.transport') }}</h2>

        <div class="grid gap-3 sm:grid-cols-2">
          <BaseField :label="t('mode.label')" required>
            <BaseSelect v-model="form.mode" :options="modeOptions" />
          </BaseField>

          <!--
            Tarif négocié : le prix de l'unité pour CE client.

            Vide, le barème s'applique. C'est le chiffre qu'on annonce au
            comptoir à un habitué — « pour vous, 40 000 le cube » — et il
            entre dans l'aperçu du montant, juste au-dessus.
          -->
          <BaseField
            :label="unit === 'kg' ? t('parcels.unitRateKg') : t('parcels.unitRateCbm')"
            :hint="
              t('parcels.unitRateHint', {
                rate: formatRate(
                  unit === 'kg' ? store.tariffs.airPerKg : rateForMode,
                  locale,
                  store.tariffs.currency,
                ),
              })
            "
            :error="errors.unitRate"
            class="sm:col-span-2">
            <BaseInput
              v-model="form.unitRate"
              type="number"
              step="100"
              min="0"
              :placeholder="t('parcels.unitRatePlaceholder')"
              :invalid="Boolean(errors.unitRate)" />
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

          <BaseField :label="t('agency.origin')" :hint="t('parcels.originFixed')">
            <!--
              Une seule ligne exploitée : la Chine. Le champ reste affiché
              parce que l'agent doit voir d'où part son colis — mais il n'y
              a rien à choisir, donc rien à se tromper.
            -->
            <p
              class="flex h-11 items-center rounded-xl border px-3.5 text-sm font-semibold text-[var(--text-primary)]"
              :style="{ borderColor: 'var(--border-subtle)', background: 'var(--surface-2)' }">
              {{ originLabel }}
            </p>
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

        <!--
          Un barème vide donnerait « 0 F CFA », qui se lit comme une gratuité
          plutôt que comme un tarif manquant. Mieux vaut dire ce qui manque,
          et mener à l'écran qui le remplit.
        -->
        <RouterLink
          v-if="noTariffs"
          :to="{ name: 'tariffs' }"
          class="mt-2 block rounded-xl border p-3"
          :style="{ borderColor: 'var(--state-warning)', background: 'var(--surface-2)' }">
          <span class="block text-xs font-bold" :style="{ color: 'var(--state-warning)' }">
            {{ t('parcels.noTariffs') }}
          </span>
          <span class="mt-0.5 block text-xs text-[var(--text-secondary)]">
            {{ t('parcels.noTariffsHint') }}
          </span>
        </RouterLink>

        <template v-if="preview">
          <p class="mt-1 text-xs text-[var(--text-muted)]">
            {{ formatNumber(preview.measure, locale, 2) }}
            {{ preview.unit === 'kg' ? 'kg' : 'CBM' }} ×
            {{ formatRate(preview.unitRate, locale, preview.currency) }}
          </p>

          <dl class="mt-3 space-y-1.5 text-sm">
            <div class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.base') }}</dt>
              <dd class="tabular-nums">{{ formatMoney(preview.baseAmount, locale, preview.currency) }}</dd>
            </div>
            <div v-if="preview.handlingFee > 0" class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.handling') }}</dt>
              <dd class="tabular-nums">{{ formatMoney(preview.handlingFee, locale, preview.currency) }}</dd>
            </div>
            <div v-if="preview.discountAmount > 0" class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">{{ t('parcels.breakdown.discount') }}</dt>
              <dd class="tabular-nums" :style="{ color: 'var(--state-good)' }">
                −{{ formatMoney(preview.discountAmount, locale, preview.currency) }}
              </dd>
            </div>
            <!-- Le transfert routier a sa propre ligne : le client doit voir
                 ce qu'il paie pour Bouaké, à part du transport maritime. -->
            <div v-if="preview.transferFee > 0" class="flex justify-between gap-4">
              <dt class="text-[var(--text-secondary)]">
                {{ t('parcels.breakdown.transfer', { city: cityLabel }) }}
              </dt>
              <dd class="tabular-nums">
                {{ formatMoney(preview.transferFee, locale, preview.currency) }}
              </dd>
            </div>
            <div
              class="flex justify-between gap-4 border-t pt-2"
              :style="{ borderColor: 'var(--border-subtle)' }">
              <dt class="font-bold text-[var(--text-primary)]">{{ t('parcels.breakdown.total') }}</dt>
              <dd class="text-lg font-extrabold tabular-nums text-[var(--text-primary)]">
                {{ formatMoney(preview.total, locale, preview.currency) }}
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
