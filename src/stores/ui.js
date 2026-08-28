import { defineStore } from 'pinia'
import { ref, watch } from 'vue'

/**
 * État d'interface : thème, densité des tableaux, panneau latéral, toasts.
 * Tout ce qui relève du confort d'affichage et non du métier.
 */
export const useUiStore = defineStore('ui', () => {
  const theme = ref(read('cargostar.theme', 'system'))
  const density = ref(read('cargostar.density', 'comfortable'))
  const sidebarOpen = ref(false)
  const toasts = ref([])

  let toastId = 0

  function read(key, fallback) {
    try {
      return localStorage.getItem(key) ?? fallback
    } catch {
      return fallback
    }
  }

  function write(key, value) {
    try {
      localStorage.setItem(key, value)
    } catch {
      // Sans stockage, la préférence vaut pour la session en cours.
    }
  }

  /**
   * « system » retire l'attribut : la feuille de style retombe alors sur
   * `prefers-color-scheme`, ce qui est exactement le comportement voulu.
   */
  function applyTheme() {
    const root = document.documentElement
    if (theme.value === 'system') root.removeAttribute('data-theme')
    else root.setAttribute('data-theme', theme.value)
  }

  function setTheme(value) {
    theme.value = value
    write('cargostar.theme', value)
    applyTheme()
  }

  function setDensity(value) {
    density.value = value
    write('cargostar.density', value)
  }

  function toggleSidebar() {
    sidebarOpen.value = !sidebarOpen.value
  }

  function closeSidebar() {
    sidebarOpen.value = false
  }

  /**
   * Message éphémère. `kind` vaut 'success', 'error' ou 'info' — le rouge
   * de la charte est réservé aux erreurs, il ne sert jamais de décoration.
   */
  function notify(message, kind = 'success', timeout = 4200) {
    const id = ++toastId
    toasts.value.push({ id, message, kind })
    if (timeout > 0) setTimeout(() => dismiss(id), timeout)
    return id
  }

  function dismiss(id) {
    toasts.value = toasts.value.filter((toast) => toast.id !== id)
  }

  watch(theme, applyTheme, { immediate: true })

  return {
    theme,
    density,
    sidebarOpen,
    toasts,
    setTheme,
    setDensity,
    toggleSidebar,
    closeSidebar,
    notify,
    dismiss,
  }
})
