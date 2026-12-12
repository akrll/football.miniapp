<script setup>
import { onMounted, ref } from 'vue'
import { api } from './api'

const user = ref(null), games = ref([]), error = ref(''), busy = ref(false), loading = ref(true)
const email = ref(''), password = ref('')
async function loadGames() { games.value = (await api('/api/games')).data }
async function login() {
  busy.value = true; error.value = ''
  try {
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
    user.value = await api('/api/login', { method: 'POST', body: { email: email.value, password: password.value } })
    password.value = ''; await loadGames()
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function logout() {
  try { await api('/api/logout', { method: 'POST' }); user.value = null; games.value = [] }
  catch (e) { error.value = e.message }
}
onMounted(async () => {
  try {
    const response = await fetch('/api/me', { headers: { Accept: 'application/json' } })
    if (response.ok) { user.value = await response.json(); await loadGames() }
    else if (response.status !== 401) throw new Error('Не удалось подключиться к API')
  } catch (e) { error.value = e.message } finally { loading.value = false }
})
</script>

<template>
  <main>
    <header><span class="brand">⚽ Футбол</span><button v-if="user" @click="logout">Выйти</button></header>
    <p class="eyebrow">УЧЕТ ФУТБОЛЬНЫХ ИГР</p>
    <h1>Все игры в одном месте</h1>
    <p class="muted">Расписание, команды и результаты ваших матчей.</p>
    <p v-if="error" role="alert" class="error">{{ error }}</p>
    <p v-if="loading">Загрузка…</p>
    <form v-else-if="!user" @submit.prevent="login" class="panel login">
      <h2>Вход в приложение</h2>
      <label>Email<input v-model="email" type="email" autocomplete="username" required></label>
      <label>Пароль<input v-model="password" type="password" autocomplete="current-password" required></label>
      <button class="primary" :disabled="busy">{{ busy ? 'Входим…' : 'Войти' }}</button>
    </form>
    <section v-else>
      <div class="panel"><h2>Привет, {{ user.name }}</h2><p class="muted">Роли: {{ user.roles.map(role => role.name).join(', ') }}</p></div>
      <h2>Матчи</h2>
      <div v-if="!games.length" class="panel muted">Пока нет игр. Основа готова — матчи можно добавлять через API.</div>
      <article v-for="game in games" :key="game.id" class="panel game">
        <h3>{{ game.home_team.name }} — {{ game.away_team.name }}</h3>
        <p>{{ new Date(game.starts_at).toLocaleString('ru-RU') }} · {{ game.venue || 'Место не указано' }}</p>
        <strong>{{ game.home_score ?? '—' }} : {{ game.away_score ?? '—' }}</strong>
      </article>
    </section>
  </main>
</template>
