<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import BaseButton from '@/components/ui/BaseButton.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { normalizeQuery } from '@/lib/parcels'
import { useParcelsStore } from '@/stores/parcels'

/**
 * Ouverture d'un colis par sa RÉFÉRENCE.
 *
 * C'est la page où atterrit un téléphone qui scanne l'étiquette : le QR Code
 * porte `…/c/CS-2026-8F3K2Q`, et cette vue traduit la référence en
 * identifiant avant de renvoyer vers la fiche.
 *
 * Pourquoi une vue plutôt qu'une simple redirection dans le routeur : la
 * traduction demande la liste des colis, qui n'est pas encore chargée quand
 * on arrive de l'extérieur. Il faut donc attendre le chargement, et pouvoir
 * dire quelque chose d'utile si la référence ne correspond à rien — une
 * étiquette d'un colis supprimé, ou un chiffre mal lu par le lecteur.
 */
const props = defineProps({ reference: { type: String, required: true } })

const { t } = useI18n()
const router = useRouter()
const store = useParcelsStore()

const reference = computed(() => normalizeQuery(props.reference))
const searching = ref(true)

/**
 * Cherche le colis, et redirige dès qu'il apparaît.
 *
 * Le `watch` couvre le cas normal — on arrive avant que la liste soit
 * revenue du serveur, et la redirection part au moment où elle arrive.
 */
function tryResolve() {
  const parcel = store.byReference(reference.value)
  if (!parcel) return false

  router.replace({ name: 'parcel-detail', params: { id: parcel.id } })
  return true
}

watch(() => store.parcels, tryResolve, { deep: false })

onMounted(async () => {
  if (tryResolve()) return

  // Le colis n'est pas dans ce qui est chargé : on force une relecture
  // avant de conclure. Un colis enregistré il y a trente secondes sur un
  // autre poste ne doit pas passer pour introuvable.
  await store.load({ force: true })

  if (!tryResolve()) searching.value = false
})
</script>

<template>
  <div class="grid min-h-[60vh] place-items-center">
    <p v-if="searching" class="text-sm text-[var(--text-muted)]">
      {{ t('common.loading') }}
    </p>

    <EmptyState
      v-else
      :title="t('parcels.notFound')"
      :hint="t('parcels.scanNotFound', { reference })"
      icon="M4 8h16v12H4V8Zm0 0 2-4h12l2 4M9 12h6">
      <BaseButton variant="outline" size="sm" @click="router.push({ name: 'parcels' })">
        {{ t('nav.parcels') }}
      </BaseButton>
    </EmptyState>
  </div>
</template>
