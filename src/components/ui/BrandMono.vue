<script setup>
/**
 * La marque CARGO STAR en noir et blanc, pour l'impression.
 *
 * Le logo du produit est une illustration : dégradés bleus, globe, navire,
 * camion, avion, reflets métalliques. Superbe à l'écran, illisible sur une
 * étiquette — une imprimante thermique ne connaît que deux valeurs, noir ou
 * blanc, et tout ce dégradé s'y écrase en une tache grise dont on ne
 * distingue plus rien. Sur une facture en noir et blanc, c'est le même
 * résultat en plus grand.
 *
 * Cette version ne garde donc que ce qui survit à un seul bit par point :
 * l'étoile, le nom, la signature. Ce sont les trois choses qu'on reconnaît
 * de loin, et elles restent nettes à 20 mm comme à 60.
 *
 * Aucune image bitmap : du trait pur, qui s'imprime à la résolution de
 * l'imprimante et non à celle du fichier.
 */
defineProps({
  /** Largeur CSS — en mm pour l'impression, en px à l'écran. */
  width: { type: String, default: '40mm' },
  /** Le noir peut devenir blanc sur fond sombre : `currentColor` suit. */
  inverted: { type: Boolean, default: false },
})
</script>

<template>
  <svg
    :style="{ width, color: inverted ? '#fff' : '#000' }"
    viewBox="0 0 300 96"
    role="img"
    aria-label="CARGO STAR"
    fill="currentColor">
    <!--
      L'étoile à cinq branches, seul élément figuratif conservé.

      Elle est pleine et non détourée : un contour fin disparaît au premier
      point d'encre manquant, alors qu'une forme pleine reste reconnaissable
      même mal imprimée.
    -->
    <path
      d="M46 4 L57.4 36.6 L91.9 37.4 L64.5 58.3 L74.4 91.4 L46 71.7 L17.6 91.4 L27.5 58.3 L0.1 37.4 L34.6 36.6 Z" />

    <!--
      La trajectoire qui traverse l'étoile dans le logo d'origine.

      Elle est reprise en réserve — un trait BLANC évidé dans l'étoile —
      plutôt qu'ajoutée par-dessus : c'est ce qui la rend visible sans
      dépendre d'une seconde couleur.
    -->
    <path d="M8 74 L84 22 L88 28 L12 80 Z" :fill="inverted ? '#000' : '#fff'" />

    <!-- CARGO -->
    <text
      x="104"
      y="46"
      font-family="Arial Black, Arial, Helvetica, sans-serif"
      font-size="40"
      font-weight="900"
      letter-spacing="1.5">
      CARGO
    </text>

    <!-- STAR, sur la ligne du dessous, comme dans la marque -->
    <text
      x="104"
      y="76"
      font-family="Arial Black, Arial, Helvetica, sans-serif"
      font-size="30"
      font-weight="900"
      letter-spacing="8">
      STAR
    </text>

    <!--
      La signature.

      Elle tient à 6 unités parce qu'elle n'a pas à être lue de loin : elle
      dit à qui trouve le colis de quelle maison il vient, une fois le carton
      en main.
    -->
    <text
      x="106"
      y="90"
      font-family="Arial, Helvetica, sans-serif"
      font-size="7.6"
      font-weight="700"
      letter-spacing="0.75">
      IMPORT • EXPORT • GLOBAL SOLUTIONS
    </text>
  </svg>
</template>
