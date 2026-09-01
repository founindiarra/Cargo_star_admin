/**
 * ÉTIQUETTE À COLLER SUR LE COLIS — FORMATS ET FEUILLE DE STYLE
 *
 * Sortie de la fiche du colis pour servir aussi depuis la LISTE : l'agent
 * qui imprime quarante étiquettes après un empotage ne va pas ouvrir
 * quarante fiches. Deux copies de cette feuille auraient divergé au premier
 * ajustement, et l'agent aurait imprimé depuis un écran autre chose que
 * depuis l'autre.
 */

/* ------------------------------------------------------------------ */
/*  Formats                                                            */
/* ------------------------------------------------------------------ */

/**
 * Formats d'étiquette proposés.
 *
 * Le dessin a été composé pour une demi-A5 (148 × 105). Les autres tailles
 * le reprennent à l'identique, réduit : `u` est le facteur d'échelle, le
 * plus petit rapport entre les deux dimensions et celles du dessin
 * d'origine — ce qui garantit que rien ne déborde, quel que soit le rapport
 * de forme du rouleau.
 *
 * La liste est courte et concrète : les tailles qu'on trouve réellement sur
 * les petites imprimantes à étiquettes autocollantes, plus la demi-A5 pour
 * qui imprime sur du papier ordinaire et découpe.
 */
export const LABEL_FORMATS = [
  { id: '150x100', w: 150, h: 100 },
  { id: '148x105', w: 148, h: 105 },
  { id: '100x70', w: 100, h: 70 },
  { id: '76x51', w: 76, h: 51 },
]

const LABEL_FORMAT_KEY = 'cargostar.label_format'

/**
 * Le format retenu, gardé d'une session à l'autre.
 *
 * Une agence a UNE imprimante : la choisir à chaque impression serait une
 * corvée quotidienne, et une occasion de se tromper. Le choix se fait une
 * fois et tient.
 */
export function readLabelFormat() {
  try {
    const garde = localStorage.getItem(LABEL_FORMAT_KEY)
    if (LABEL_FORMATS.some((format) => format.id === garde)) return garde
  } catch {
    // Navigation privée ou stockage bloqué : on prend le défaut.
  }

  return LABEL_FORMATS[0].id
}

export function writeLabelFormat(id) {
  try {
    localStorage.setItem(LABEL_FORMAT_KEY, id)
  } catch {
    /* sans stockage, le choix ne dure que l'onglet */
  }
}

export function labelSizeOf(id) {
  return LABEL_FORMATS.find((format) => format.id === id) ?? LABEL_FORMATS[0]
}

/**
 * Les dimensions réelles, à poser en style inline sur l'étiquette.
 *
 * `--u` porte l'échelle ; toute la feuille de style est écrite en multiples
 * de cette unité, si bien qu'un seul nombre suffit à passer d'un format à
 * l'autre sans retoucher une seule règle.
 */
export function labelStyleOf(id) {
  const { w, h } = labelSizeOf(id)
  const u = Math.min(w / 148, h / 105)

  return { '--u': `${u.toFixed(4)}mm`, width: `${w}mm`, height: `${h}mm` }
}

/* ------------------------------------------------------------------ */
/*  Feuille de style                                                   */
/* ------------------------------------------------------------------ */

export const LABEL_CSS = `
  .cs-label {
    box-sizing: border-box;
    /* Les dimensions réelles arrivent en style inline, depuis le format
       choisi ; celles-ci ne servent qu'au cas où il manquerait. */
    width: calc(148 * var(--u, 1mm));
    height: calc(105 * var(--u, 1mm));
    display: flex;
    flex-direction: column;
    background: #fff;
    color: #000;
    font-family: Arial, Helvetica, sans-serif;
    /* Le noir doit rester noir : certains navigateurs allègent les aplats
       à l'impression pour économiser l'encre, ce qui grise un code-barres
       jusqu'à le rendre illisible. */
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
    /* Le cadre sert de repère de découpe quand deux étiquettes sortent
       d'une même A5 : sans lui, on coupe au jugé. */
    border: calc(0.6 * var(--u, 1mm)) solid #000;
    padding: calc(4 * var(--u, 1mm)) calc(5 * var(--u, 1mm));
  }
  .cs-label * { color: #000; box-sizing: border-box; }
  .cs-label-head {
    display: flex; align-items: center; justify-content: space-between;
    gap: calc(4 * var(--u, 1mm));
    padding-bottom: calc(2 * var(--u, 1mm));
    border-bottom: calc(0.5 * var(--u, 1mm)) solid #000;
  }
  .cs-label-head svg { width: calc(42 * var(--u, 1mm)); height: auto; }
  .cs-label-mode {
    font-size: calc(3.4 * var(--u, 1mm)); font-weight: 700;
    letter-spacing: calc(0.4 * var(--u, 1mm));
    text-transform: uppercase; border: calc(0.5 * var(--u, 1mm)) solid #000;
    padding: calc(1 * var(--u, 1mm)) calc(3 * var(--u, 1mm));
    white-space: nowrap; margin: 0;
  }
  /*
   * Le numéro du colis, en pleine largeur.
   *
   * C'est LA donnée de l'étiquette : celle qu'on lit de loin, qu'on dicte
   * au téléphone et qu'on recopie sur un bordereau. Elle est donc plus
   * grande que le nom de l'entreprise — ce qui se discuterait pour une
   * plaque d'entrée, jamais pour une étiquette d'expédition.
   */
  .cs-label-ref {
    font-family: "Courier New", ui-monospace, monospace;
    font-size: calc(12 * var(--u, 1mm)); font-weight: 700;
    letter-spacing: calc(0.8 * var(--u, 1mm));
    text-align: center; line-height: 1;
    margin: calc(2.5 * var(--u, 1mm)) 0 calc(2 * var(--u, 1mm));
  }
  /* Le corps occupe toute la hauteur restante, et les groupes du bloc
     destination s'y répartissent : sans cela, l'étiquette se tasse en haut
     et laisse un tiers de page blanc — de la place perdue sur un document
     dont toute la valeur est d'être lisible de loin. */
  .cs-label-body {
    display: flex; gap: calc(5 * var(--u, 1mm)); flex: 1; min-height: 0;
  }
  .cs-label-dest {
    flex: 1; min-width: 0;
    display: flex; flex-direction: column; justify-content: space-evenly;
  }
  .cs-label-lbl {
    font-size: calc(2.8 * var(--u, 1mm)); font-weight: 700;
    letter-spacing: calc(0.35 * var(--u, 1mm));
    text-transform: uppercase; margin: 0;
  }
  .cs-label-gap { margin-top: 0; }
  .cs-label-city {
    font-size: calc(11 * var(--u, 1mm)); font-weight: 900;
    line-height: 1.02; margin: 0;
  }
  .cs-label-country {
    font-size: calc(5.6 * var(--u, 1mm)); font-weight: 900;
    letter-spacing: calc(0.3 * var(--u, 1mm)); margin: 0;
  }
  .cs-label-name {
    font-size: calc(5.4 * var(--u, 1mm)); font-weight: 700;
    line-height: 1.2; margin: 0;
  }
  .cs-label-phone {
    font-family: "Courier New", ui-monospace, monospace;
    font-size: calc(5.6 * var(--u, 1mm)); font-weight: 700;
    letter-spacing: calc(0.2 * var(--u, 1mm)); margin: 0;
  }
  /* La réserve blanche autour du QR n'est pas décorative : sans elle, un
     lecteur de code n'accroche pas la mire. */
  .cs-label-qr {
    flex: none; margin: 0; padding: calc(2.5 * var(--u, 1mm)); background: #fff;
    border: calc(0.5 * var(--u, 1mm)) solid #000; align-self: center;
  }
  .cs-label-qr svg, .cs-label-qr img {
    display: block;
    width: calc(38 * var(--u, 1mm)); height: calc(38 * var(--u, 1mm));
  }
  .cs-label-foot {
    display: flex; flex-wrap: wrap; align-items: baseline;
    gap: calc(1 * var(--u, 1mm)) calc(5 * var(--u, 1mm));
    border-top: calc(0.5 * var(--u, 1mm)) solid #000;
    padding-top: calc(2 * var(--u, 1mm)); margin-top: calc(2 * var(--u, 1mm));
    font-size: calc(3.4 * var(--u, 1mm));
  }
  .cs-label-foot b { font-size: calc(4.2 * var(--u, 1mm)); }
  .cs-label-ctn { font-family: "Courier New", ui-monospace, monospace; font-weight: 700; }
`
