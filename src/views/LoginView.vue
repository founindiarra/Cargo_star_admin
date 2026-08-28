<script setup>
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import BrandMark from '@/components/layout/BrandMark.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseField from '@/components/ui/BaseField.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import { LANGUAGES, setLocale } from '@/i18n'
import { useAuthStore } from '@/stores/auth'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

/**
 * « identifiant » et non « e-mail » : l'API accepte indifféremment l'adresse,
 * le numéro de téléphone ou l'identifiant court créé avec le compte.
 */
const email = ref('')
const password = ref('')
const error = ref('')
const offline = ref(false)
const loading = ref(false)

async function submit() {
  error.value = ''
  offline.value = false
  loading.value = true

  const result = await auth.signIn(email.value.trim(), password.value)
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
</script>

<template>
  <div class="grid min-h-dvh lg:grid-cols-[1.1fr_1fr]">
    <!-- Panneau de marque : bleu marine plein, comme la charte le demande
         pour la structure. -->
    <section
      class="relative hidden flex-col justify-between overflow-hidden p-10 lg:flex"
      :style="{ background: 'var(--color-navy-800)' }">
      <div
        class="pointer-events-none absolute -right-24 -top-24 size-96 rounded-full opacity-40"
        :style="{ background: 'var(--color-navy-900)' }"
        aria-hidden="true" />
      <div
        class="pointer-events-none absolute -bottom-32 -left-20 size-80 rounded-full opacity-30"
        :style="{ background: 'var(--color-navy-950)' }"
        aria-hidden="true" />

      <div class="relative flex items-center gap-3">
        <BrandMark :size="44" inverse />
        <div>
          <p class="text-lg font-extrabold tracking-wide text-white">CARGO STAR</p>
          <p class="text-xs text-navy-200">{{ t('app.tagline') }}</p>
        </div>
      </div>

      <div class="relative max-w-md">
        <h2 class="text-3xl font-extrabold leading-tight text-white">
          {{ t('auth.subtitle') }}
        </h2>
        <p class="mt-4 text-sm leading-relaxed text-navy-200">{{ t('auth.pitch') }}</p>

        <div class="mt-8 flex flex-wrap gap-x-8 gap-y-4">
          <div v-for="stat in [
            { value: '6', label: t('auth.statAgencies') },
            { value: '3', label: t('auth.statModes') },
            { value: '5', label: t('auth.statSteps') },
          ]" :key="stat.label">
            <p class="text-2xl font-extrabold text-white">{{ stat.value }}</p>
            <p class="text-xs text-navy-200">{{ stat.label }}</p>
          </div>
        </div>
      </div>

      <p class="relative text-[11px] text-navy-300">
        © 2026 CARGO STAR — Import • Export • Global Solutions
      </p>
    </section>

    <!-- Formulaire -->
    <section class="flex items-center justify-center p-6 sm:p-10">
      <div class="w-full max-w-sm">
        <div class="mb-8 flex items-center gap-3 lg:hidden">
          <BrandMark :size="40" />
          <div>
            <p class="text-base font-extrabold text-[var(--text-primary)]">CARGO STAR</p>
            <p class="text-[11px] text-[var(--text-muted)]">{{ t('app.backoffice') }}</p>
          </div>
        </div>

        <h1 class="text-xl font-extrabold text-[var(--text-primary)]">{{ t('auth.title') }}</h1>
        <p class="mt-1 text-sm text-[var(--text-muted)]">{{ t('auth.subtitle') }}</p>

        <form class="mt-7 space-y-4" @submit.prevent="submit">
          <BaseField :label="t('auth.identifier')" :hint="t('auth.identifierHint')" id="email" required>
            <BaseInput
              id="email"
              v-model="email"
              type="text"
              placeholder="prenom.nom@cargostar.com"
              :invalid="Boolean(error)" />
          </BaseField>

          <BaseField :label="t('auth.password')" id="password" required>
            <BaseInput
              id="password"
              v-model="password"
              type="password"
              placeholder="••••••••"
              :invalid="Boolean(error)" />
          </BaseField>

          <p
            v-if="error"
            class="flex items-start gap-2 rounded-lg px-3 py-2 text-xs font-medium"
            :style="{
              background: offline ? 'var(--surface-3)' : 'var(--color-brand-red-50)',
              color: offline ? 'var(--text-secondary)' : 'var(--color-brand-red-700)',
            }"
            role="alert">
            <svg class="mt-px size-4 shrink-0" viewBox="0 0 20 20" fill="none" aria-hidden="true">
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
            type="submit"
            variant="accent"
            size="lg"
            block
            :loading="loading"
            :disabled="!email || !password">
            {{ t('auth.submit') }}
          </BaseButton>
        </form>

        <p class="mt-6 text-center text-[11px] text-[var(--text-muted)]">
          {{ t('auth.realData') }}
        </p>

        <div class="mt-6 flex items-center justify-center gap-1">
          <button
            v-for="language in LANGUAGES"
            :key="language.code"
            type="button"
            class="rounded-lg px-2.5 py-1 text-xs transition-colors hover:bg-[var(--surface-3)]"
            :style="{
              fontWeight: language.code === locale ? 700 : 400,
              color: language.code === locale ? 'var(--text-primary)' : 'var(--text-muted)',
            }"
            @click="setLocale(language.code)">
            {{ language.flag }} {{ language.label }}
          </button>
        </div>
      </div>
    </section>
  </div>
</template>
