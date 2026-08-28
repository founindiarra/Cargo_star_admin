import { createPinia } from 'pinia'
import { createApp } from 'vue'

import App from './App.vue'
import { i18n } from './i18n'
import router from './router'
import './style.css'

const app = createApp(App)

// Pinia avant le routeur : la garde de navigation lit le store de session
// dès la première résolution de route.
app.use(createPinia())
app.use(router)
app.use(i18n)

app.mount('#app')
