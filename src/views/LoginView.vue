<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import logoUrl from '@/assets/cargo-star-logo.png'
import BaseButton from '@/components/ui/BaseButton.vue'
import { LANGUAGES, setLocale } from '@/i18n'
import { useAuthStore } from '@/stores/auth'

/**
 * Écran de connexion.
 *
 * Un seul bloc, centré, posé sur le bleu marine de la charte : c'est le
 * premier écran de la journée pour une équipe d'agence, et souvent le seul
 * qu'un nouvel arrivant voit avant qu'on lui explique le reste. Il ne
 * cherche pas à vendre le produit — il montre à qui on parle, et où saisir
 * ses identifiants.
 *
 * Les champs sont volontairement grands : on s'y connecte au comptoir,
 * parfois debout, parfois sur la tablette de l'entrepôt.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

/**
 * « identifiant » et non « e-mail » : l'API accepte indifféremment l'adresse,
 * le numéro de téléphone ou l'identifiant court créé avec le compte.
 */
const identifier = ref('')
const password = ref('')
const revealed = ref(false)
const error = ref('')
const offline = ref(false)
const loading = ref(false)

async function submit() {
  error.value = ''
  offline.value = false
  loading.value = true

  const result = await auth.signIn(identifier.value.trim(), password.value)
  loading.value = false

  if (!result.ok) {
    offline.value = result.reason === 'offline'

    // Le message du serveur est plus précis que le nôtre — compte bloqué
    // après cinq essais, compte suspendu — on le préfère quand il existe.
    error.value =
      result.message ||
      t(result.reason === 'inactive' ? 'auth.inactive' : 'auth.wrongCredentials')
    return
  }

  router.replace(route.query.suite ?? { name: 'dashboard' })
}

/** Les trois chiffres qui disent l'étendue du réseau, sans phrase de vente. */
const FACTS = [
  { value: '6', key: 'auth.statAgencies' },
  { value: '3', key: 'auth.statModes' },
  { value: '5', key: 'auth.statSteps' },
]
</script>

<template>
  <div class="cs-scene">
    <!-- Décor : le halo du globe et les routes du logo, en très discret -->
    <div class="cs-glow" aria-hidden="true" />
    <div class="cs-grid" aria-hidden="true" />

    <!-- Langues : à portée avant même de saisir quoi que ce soit — les
         équipes de Foshan et d'Abidjan n'ouvrent pas le même écran. -->
    <div class="cs-langs">
      <button
        v-for="language in LANGUAGES"
        :key="language.code"
        type="button"
        class="cs-lang"
        :class="{ 'cs-lang--on': language.code === locale }"
        :aria-pressed="language.code === locale"
        @click="setLocale(language.code)">
        <span aria-hidden="true">{{ language.flag }}</span>
        <span class="cs-lang-label">{{ language.label }}</span>
      </button>
    </div>

    <main class="cs-column">
      <!-- Marque -->
      <header class="cs-brand">
        <img
          :src="logoUrl"
          width="512"
          height="512"
          class="cs-logo"
          alt="CARGO STAR"
          fetchpriority="high" />

        <!--
          La signature figure déjà dans le logo, mais illisible à 150 px.
          La reprendre en toutes lettres est la seule façon qu'elle serve à
          quelque chose. « Administration », en revanche, ne serait qu'un
          doublon du titre de la carte, juste en dessous.
        -->
        <p class="cs-tagline">{{ t('app.tagline') }}</p>
      </header>

      <!-- Formulaire -->
      <section class="cs-card">
        <h1 class="cs-title">{{ t('auth.title') }}</h1>
        <p class="cs-subtitle">{{ t('auth.subtitle') }}</p>

        <form class="cs-form" @submit.prevent="submit">
          <div class="cs-field">
            <label class="cs-label" for="identifier">
              {{ t('auth.identifier') }}
              <span class="cs-hint">{{ t('auth.identifierHint') }}</span>
            </label>

            <div class="cs-control" :class="{ 'cs-control--bad': Boolean(error) }">
              <svg class="cs-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path
                  d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-8 8a8 8 0 0 1 16 0"
                  stroke="currentColor"
                  stroke-width="1.7"
                  stroke-linecap="round" />
              </svg>

              <input
                id="identifier"
                v-model="identifier"
                type="text"
                class="cs-input"
                autocomplete="username"
                autocapitalize="none"
                spellcheck="false"
                required
                placeholder="prenom.nom@cargostar.com"
                :aria-invalid="Boolean(error) || undefined" />
            </div>
          </div>

          <div class="cs-field">
            <label class="cs-label" for="password">{{ t('auth.password') }}</label>

            <div class="cs-control" :class="{ 'cs-control--bad': Boolean(error) }">
              <svg class="cs-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path
                  d="M8 10V7a4 4 0 1 1 8 0v3M6 10h12v10H6V10Z"
                  stroke="currentColor"
                  stroke-width="1.7"
                  stroke-linejoin="round" />
              </svg>

              <input
                id="password"
                v-model="password"
                :type="revealed ? 'text' : 'password'"
                class="cs-input"
                autocomplete="current-password"
                required
                placeholder="••••••••"
                :aria-invalid="Boolean(error) || undefined" />

              <!-- Un mot de passe saisi au comptoir sur un clavier de
                   tablette se tape de travers une fois sur trois : pouvoir
                   le relire évite un verrouillage de compte au bout de
                   cinq essais. -->
              <button
                type="button"
                class="cs-reveal"
                :aria-pressed="revealed"
                :aria-label="t(revealed ? 'auth.hidePassword' : 'auth.showPassword')"
                @click="revealed = !revealed">
                <svg v-if="!revealed" class="cs-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                  <path
                    d="M2 12s4-6.5 10-6.5S22 12 22 12s-4 6.5-10 6.5S2 12 2 12Zm10 2.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z"
                    stroke="currentColor"
                    stroke-width="1.7" />
                </svg>
                <svg v-else class="cs-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                  <path
                    d="M4 4l16 16M9.9 5.6A9.6 9.6 0 0 1 12 5.5c6 0 10 6.5 10 6.5a17 17 0 0 1-3.3 3.9M6.5 8.3A17 17 0 0 0 2 12s4 6.5 10 6.5c1 0 1.9-.1 2.8-.4"
                    stroke="currentColor"
                    stroke-width="1.7"
                    stroke-linecap="round" />
                </svg>
              </button>
            </div>
          </div>

          <p
            v-if="error"
            class="cs-error"
            :class="{ 'cs-error--offline': offline }"
            role="alert"
            aria-live="polite">
            <svg class="cs-error-icon" viewBox="0 0 20 20" fill="none" aria-hidden="true">
              <path
                d="M10 6.5v4m0 3h.01M10 2.5 18 17H2L10 2.5Z"
                stroke="currentColor"
                stroke-width="1.7"
                stroke-linecap="round"
                stroke-linejoin="round" />
            </svg>
            {{ error }}
          </p>

          <BaseButton
            class="cs-submit"
            type="submit"
            variant="accent"
            block
            :loading="loading"
            :disabled="!identifier || !password">
            {{ t('auth.submit') }}
            <svg v-if="!loading" class="cs-arrow" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M5 12h13m-5-5 5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
          </BaseButton>
        </form>

        <p class="cs-note">{{ t('auth.realData') }}</p>
      </section>

      <!-- L'étendue du réseau, en trois chiffres -->
      <ul class="cs-facts">
        <li v-for="fact in FACTS" :key="fact.key" class="cs-fact">
          <span class="cs-fact-value">{{ fact.value }}</span>
          <span class="cs-fact-label">{{ t(fact.key) }}</span>
        </li>
      </ul>

      <p class="cs-footer">© 2026 CARGO STAR — Import • Export • Global Solutions</p>
    </main>
  </div>
</template>

<style scoped>
/* ==========================================================================
   La scène

   Le fond reste bleu marine dans les deux thèmes : c'est un moment de
   marque, pas une surface de travail. Seule la carte suit le thème, pour
   que la saisie se lise dans les mêmes conditions que le reste de
   l'application.
   ========================================================================== */

/** Le doré du logo. Il ne sort pas de cet écran : la charte de travail est
    bleu marine + rouge, et le rouge n'a de force que s'il reste rare. */
.cs-scene {
  --cs-gold: #f5b301;

  position: relative;
  isolation: isolate;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 100dvh;
  padding: 3rem 1.25rem;
  overflow: hidden;
  background:
    radial-gradient(120% 90% at 50% -10%, #2a53c4 0%, #1e3a8a 42%, #101d4d 78%, #0a1130 100%);
}

/** Halo derrière la carte — le globe du logo, prolongé dans la page. */
.cs-glow {
  position: absolute;
  inset: -20% -10% auto -10%;
  height: 70vh;
  background: radial-gradient(50% 50% at 50% 50%, rgb(93 156 255 / 0.35), transparent 70%);
  filter: blur(40px);
  z-index: -2;
}

/** Les lignes de route du logo, ramenées à une trame très basse. */
.cs-grid {
  position: absolute;
  inset: 0;
  background-image:
    linear-gradient(rgb(255 255 255 / 0.055) 1px, transparent 1px),
    linear-gradient(90deg, rgb(255 255 255 / 0.055) 1px, transparent 1px);
  background-size: 72px 72px;
  mask-image: radial-gradient(70% 60% at 50% 40%, #000 20%, transparent 100%);
  z-index: -1;
}

/* --------------------------------- Langues ------------------------------ */

.cs-langs {
  position: absolute;
  top: 1rem;
  right: 1rem;
  display: flex;
  gap: 0.25rem;
  padding: 0.25rem;
  border-radius: 999px;
  background: rgb(255 255 255 / 0.08);
  backdrop-filter: blur(6px);
}

.cs-lang {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  /* 40 px de haut : une cible tactile, pas un lien de bas de page. */
  min-height: 40px;
  padding: 0 0.75rem;
  border-radius: 999px;
  font-size: 0.8125rem;
  font-weight: 600;
  color: rgb(255 255 255 / 0.72);
  transition:
    background-color 0.15s ease,
    color 0.15s ease;
}

.cs-lang:hover {
  background: rgb(255 255 255 / 0.1);
  color: #fff;
}

.cs-lang--on {
  background: #fff;
  color: #172554;
}

/* Sur un téléphone, seul le drapeau tient : le nom de la langue sort. */
@media (max-width: 30rem) {
  .cs-lang-label {
    display: none;
  }

  .cs-lang {
    padding: 0 0.625rem;
  }

  /* Les langues restent en haut à droite ; la colonne descend pour ne pas
     venir buter dessus. */
  .cs-scene {
    padding-top: 5.5rem;
  }
}

/* --------------------------------- Colonne ------------------------------ */

.cs-column {
  width: 100%;
  max-width: 30rem;
}

/* --------------------------------- Marque ------------------------------- */

.cs-brand {
  text-align: center;
  margin-bottom: 1.75rem;
}

/**
 * Le logo est l'élément le plus grand de l'écran, et c'est voulu : c'est
 * lui qui répond à « où suis-je ? » avant toute lecture.
 */
.cs-logo {
  width: clamp(7rem, 22vw, 9.5rem);
  height: auto;
  margin: 0 auto;
  display: block;
  /* Le logo est une tuile carrée à angles arrondis. On reprend le même
     arrondi en CSS : sans lui, le liseré du fichier laisse voir un coin
     franc sur le dégradé, et la tuile a l'air posée de travers. */
  border-radius: 22%;
  box-shadow:
    0 0 0 1px rgb(255 255 255 / 0.12),
    0 18px 40px rgb(4 10 32 / 0.6);
}

.cs-tagline {
  margin-top: 1rem;
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  color: var(--cs-gold);
}

/* --------------------------------- Carte -------------------------------- */

.cs-card {
  padding: 2rem 1.75rem;
  border-radius: 20px;
  border: 1px solid var(--border-subtle);
  background: var(--surface-1);
  box-shadow:
    0 1px 0 rgb(255 255 255 / 0.06) inset,
    0 30px 70px rgb(4 10 32 / 0.45);
}

@media (min-width: 30rem) {
  .cs-card {
    padding: 2.5rem;
  }
}

.cs-title {
  font-size: 1.5rem;
  font-weight: 800;
  letter-spacing: -0.01em;
  color: var(--text-primary);
}

.cs-subtitle {
  margin-top: 0.375rem;
  font-size: 0.875rem;
  line-height: 1.5;
  color: var(--text-muted);
}

/* --------------------------------- Champs ------------------------------- */

.cs-form {
  margin-top: 1.75rem;
  display: flex;
  flex-direction: column;
  gap: 1.125rem;
}

.cs-label {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.5rem;
  margin-bottom: 0.5rem;
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--text-secondary);
}

.cs-hint {
  font-weight: 400;
  letter-spacing: 0;
  text-transform: none;
  color: var(--text-muted);
}

.cs-control {
  display: flex;
  align-items: center;
  gap: 0.625rem;
  /* 56 px : on se connecte debout, au comptoir ou sur la tablette de
     l'entrepôt, pas assis devant un clavier. */
  height: 56px;
  padding: 0 0.5rem 0 0.875rem;
  border: 1.5px solid var(--border-strong);
  border-radius: 14px;
  background: var(--surface-2);
  transition:
    border-color 0.15s ease,
    box-shadow 0.15s ease,
    background-color 0.15s ease;
}

.cs-control:focus-within {
  border-color: var(--color-navy-800);
  background: var(--surface-1);
  box-shadow: 0 0 0 4px rgb(30 58 138 / 0.14);
}

.cs-control--bad {
  border-color: var(--state-critical);
}

.cs-control--bad:focus-within {
  box-shadow: 0 0 0 4px rgb(220 38 38 / 0.14);
}

.cs-icon {
  width: 20px;
  height: 20px;
  flex-shrink: 0;
  color: var(--text-muted);
}

.cs-input {
  flex: 1;
  min-width: 0;
  height: 100%;
  border: 0;
  background: transparent;
  /* 16 px : en dessous, Safari sur iPad zoome à la mise au point et
     l'écran part de travers. */
  font-size: 1rem;
  color: var(--text-primary);
}

.cs-input::placeholder {
  color: var(--text-muted);
  opacity: 0.75;
}

.cs-input:focus {
  outline: none;
}

.cs-reveal {
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  flex-shrink: 0;
  border-radius: 10px;
  transition: background-color 0.15s ease;
}

.cs-reveal:hover {
  background: var(--surface-3);
}

/* --------------------------------- Erreur ------------------------------- */

.cs-error {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  padding: 0.75rem 0.875rem;
  border-radius: 12px;
  font-size: 0.8125rem;
  font-weight: 500;
  line-height: 1.45;
  background: var(--state-critical-soft);
  color: var(--state-critical);
}

/* Un serveur injoignable n'est pas une faute de l'utilisateur : il se
   réessaie, il ne se corrige pas. Le rouge est réservé au refus. */
.cs-error--offline {
  background: var(--surface-3);
  color: var(--text-secondary);
}

.cs-error-icon {
  width: 18px;
  height: 18px;
  flex-shrink: 0;
  margin-top: 1px;
}

/* --------------------------------- Action ------------------------------- */

.cs-submit {
  height: 56px;
  margin-top: 0.25rem;
  font-size: 0.9375rem;
  border-radius: 14px;
}

.cs-arrow {
  width: 18px;
  height: 18px;
}

.cs-note {
  margin-top: 1.25rem;
  text-align: center;
  font-size: 0.75rem;
  line-height: 1.5;
  color: var(--text-muted);
}

/* --------------------------------- Chiffres ----------------------------- */

.cs-facts {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 0.75rem;
  margin-top: 1.75rem;
}

.cs-fact {
  text-align: center;
  padding: 0.75rem 0.5rem;
  border-radius: 14px;
  background: rgb(255 255 255 / 0.06);
  border: 1px solid rgb(255 255 255 / 0.08);
}

.cs-fact-value {
  display: block;
  font-size: 1.5rem;
  font-weight: 800;
  line-height: 1.1;
  color: #fff;
}

.cs-fact-label {
  display: block;
  margin-top: 0.125rem;
  font-size: 0.6875rem;
  color: rgb(255 255 255 / 0.66);
}

/* --------------------------------- Pied --------------------------------- */

.cs-footer {
  margin-top: 1.75rem;
  text-align: center;
  font-size: 0.6875rem;
  /* 45 % de blanc tombait à 4,2:1 sur le bas du dégradé — sous le seuil.
     55 % le remonte à 6:1 sans que la ligne reprenne de l'importance. */
  color: rgb(255 255 255 / 0.55);
}

/* Le décor coûte cher en peinture pour rien lorsque l'animation est
   désactivée ou la machine modeste : on garde le fond, on retire le flou. */
@media (prefers-reduced-motion: reduce) {
  .cs-glow {
    filter: none;
  }
}
</style>
