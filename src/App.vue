<script setup>
import { computed, watch } from 'vue'
import { useRoute } from 'vue-router'

import AppSidebar from '@/components/layout/AppSidebar.vue'
import AppTopbar from '@/components/layout/AppTopbar.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import { useAuthStore } from '@/stores/auth'
import { useParcelsStore } from '@/stores/parcels'
import { useUsersStore } from '@/stores/users'

const route = useRoute()
const auth = useAuthStore()
const users = useUsersStore()
const parcels = useParcelsStore()

/** L'écran de connexion s'affiche sans coquille. */
const bare = computed(() => route.meta.layout === 'blank' || !auth.isAuthenticated)

/**
 * À l'ouverture d'une session : on revalide le jeton auprès de l'API, puis
 * on charge les comptes.
 *
 * Le chargement se fait ici et non dans la page « Utilisateurs » parce que
 * trois écrans en dépendent — le tableau de bord compte les comptes, les
 * agences affichent leur personnel — et qu'aucun d'eux ne devrait avoir à
 * savoir qui doit déclencher l'appel.
 */
watch(
  () => auth.isAuthenticated,
  async (connecte) => {
    if (!connecte) return

    const valide = await auth.refresh()
    if (!valide) return

    users.load()

    // Les colis vivent en base, pas dans l'onglet : sans ce chargement, le
    // Dashboard s'ouvrirait vide à chaque connexion, et deux agents au même
    // comptoir ne verraient pas la même chose. Le barème vient avec eux.
    parcels.load()
  },
  { immediate: true },
)
</script>

<template>
  <div v-if="bare" class="min-h-dvh">
    <RouterView />
    <ToastHost />
  </div>

  <div v-else class="min-h-dvh">
    <AppSidebar />

    <div class="lg:pl-64">
      <AppTopbar />

      <main class="p-4 lg:p-6">
        <RouterView v-slot="{ Component }">
          <!-- La transition est courte : au-delà, changer de page donne
               l'impression que l'application rame. -->
          <Transition name="page" mode="out-in">
            <component :is="Component" />
          </Transition>
        </RouterView>
      </main>
    </div>

    <ToastHost />
  </div>
</template>

<style>
.page-enter-active,
.page-leave-active {
  transition:
    opacity 0.16s ease,
    transform 0.16s ease;
}
.page-enter-from {
  opacity: 0;
  transform: translateY(4px);
}
.page-leave-to {
  opacity: 0;
}
</style>
