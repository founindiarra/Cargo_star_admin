<script setup>
/**
 * Logo CARGO STAR : l'étoile de la charte, dans un carré bleu marine.
 * Dessinée en SVG plutôt qu'importée — elle reste nette à toute taille
 * et suit la couleur du contexte.
 */
defineProps({
  size: { type: Number, default: 36 },
  inverse: { type: Boolean, default: false },
})
</script>

<template>
  <span
    class="grid shrink-0 place-items-center rounded-lg"
    :style="{
      width: `${size}px`,
      height: `${size}px`,
      background: inverse ? 'rgb(255 255 255 / 0.14)' : 'var(--color-navy-800)',
    }">
    <svg :width="size * 0.58" :height="size * 0.58" viewBox="0 0 24 24" aria-hidden="true">
      <path
        d="M12 2.6l2.55 6.3 6.75.42-5.2 4.32 1.72 6.56L12 16.5l-5.82 3.7 1.72-6.56-5.2-4.32 6.75-.42L12 2.6Z"
        fill="#DC2626" />
    </svg>
  </span>
</template>
