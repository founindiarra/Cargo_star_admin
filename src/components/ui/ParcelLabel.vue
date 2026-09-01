<script setup>
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'

import BrandMono from '@/components/ui/BrandMono.vue'
import QrCode from '@/components/ui/QrCode.vue'
import { agencyById } from '@/data/agencies'
import { DESTINATION_COUNTRY } from '@/data/destinations'
import { formatNumber } from '@/lib/format'
import { LABEL_CSS, labelStyleOf } from '@/lib/label'
import { qrPayload } from '@/lib/parcels'

/**
 * L'étiquette à coller sur le carton.
 *
 * Un composant, utilisé depuis la fiche du colis ET depuis la liste : après
 * un empotage, on imprime quarante étiquettes d'affilée, et personne
 * n'ouvrira quarante fiches pour cela.
 *
 * Ce qui commande la mise en page, c'est la DISTANCE DE LECTURE. Sur un
 * quai, un agent identifie un carton à deux ou trois mètres : le numéro et
 * la ville sont dimensionnés pour cette distance, tout le reste se lit une
 * fois le carton en main.
 *
 * L'`id` sert à l'impression : `printFragment` recopie le CONTENU du
 * fragment, pas le fragment lui-même, d'où l'enveloppe autour de
 * `.cs-label` — sans elle, la classe ne survivrait pas au voyage.
 */
const props = defineProps({
  parcel: { type: Object, required: true },
  format: { type: String, required: true },
  /** Le volet maritime, quand la vue appelante l'a déjà chargé. */
  shipping: { type: Object, default: null },
  domId: { type: String, default: 'cs-label' },
})

const { t, locale } = useI18n()

const style = computed(() => labelStyleOf(props.format))

/**
 * La ville imprimée, en capitales.
 *
 * Trois sources dans cet ordre : la ville de livraison saisie à
 * l'enregistrement, celle du destinataire, puis celle de l'agence
 * d'arrivée. Aucune ne manque jamais toutes les trois — et une étiquette
 * sans destination est un carton qu'on ne sait pas où mettre.
 */
const city = computed(() => {
  const ville =
    props.parcel?.destinationCity ||
    props.parcel?.recipient?.city ||
    agencyById(props.parcel?.destinationAgencyId)?.city ||
    ''

  return ville.toUpperCase() || '—'
})

const country = computed(() =>
  (props.parcel?.recipient?.country || DESTINATION_COUNTRY).toUpperCase(),
)

/** Conteneur : celui que la vue a chargé, sinon celui porté par le colis. */
const container = computed(
  () => props.shipping?.containerNumber ?? props.parcel?.shipping?.containerNumber ?? '',
)

/*
 * La feuille de style, posée une fois dans la page pour l'aperçu.
 *
 * L'aperçu et l'impression doivent montrer le même document : si l'agent
 * valide à l'écran une étiquette qui sort autrement de l'imprimante, il ne
 * s'en apercevra qu'après avoir collé cent cartons. Une seule définition,
 * utilisée aux deux endroits, rend la divergence impossible.
 */
onMounted(() => {
  if (document.getElementById('cs-label-style')) return

  const style = document.createElement('style')
  style.id = 'cs-label-style'
  style.textContent = LABEL_CSS
  document.head.append(style)
})
</script>

<template>
  <div :id="domId" class="overflow-x-auto">
    <div class="cs-label" :style="style">
      <header class="cs-label-head">
        <BrandMono width="42mm" />
        <p class="cs-label-mode">{{ t(`mode.${parcel.mode}`) }}</p>
      </header>

      <p class="cs-label-ref">{{ parcel.reference }}</p>

      <div class="cs-label-body">
        <div class="cs-label-dest">
          <p class="cs-label-lbl">{{ t('parcels.destination') }}</p>
          <!-- Ville et pays en gras et en capitales : c'est ce qui trie les
               cartons sur le quai, avant même le destinataire. -->
          <p class="cs-label-city">{{ city }}</p>
          <p class="cs-label-country">{{ country }}</p>

          <p class="cs-label-lbl cs-label-gap">{{ t('parcels.recipient') }}</p>
          <p class="cs-label-name">{{ parcel.recipient.name }}</p>
          <p class="cs-label-phone">{{ parcel.recipient.phone || '—' }}</p>
        </div>

        <!-- Le QR doit rester lisible après avoir pris la poussière d'un
             conteneur : d'où sa taille, et la réserve blanche autour. -->
        <figure class="cs-label-qr">
          <QrCode :value="qrPayload(parcel.reference)" :size="150" />
        </figure>
      </div>

      <footer class="cs-label-foot">
        <span>
          <b>{{ formatNumber(parcel.pricing.measure, locale, 3) }}</b>
          {{ parcel.pricing.unit === 'kg' ? 'kg' : 'm³' }}
        </span>
        <span>
          <b>{{ formatNumber(parcel.quantity, locale) }}</b> {{ t('parcels.pieces') }}
        </span>
        <span>{{ agencyById(parcel.originAgencyId)?.country }} → {{ country }}</span>
        <span v-if="container" class="cs-label-ctn">{{ container }}</span>
      </footer>
    </div>
  </div>
</template>
