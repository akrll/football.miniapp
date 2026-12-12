<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import UsersPage from './UsersPage.vue'
import DisputesPage from './DisputesPage.vue'
import GamesPage from './GamesPage.vue'
import { api } from './api'

const user = ref(null), error = ref(''), busy = ref(false), loading = ref(true)
const email = ref(''), password = ref('')
const isAdmin = computed(() => user.value?.roles.some(role => role.name === 'admin'))
const canManageUsers = computed(() => user.value?.roles.some(role => ['admin', 'organizer'].includes(role.name)))
const roleNames = { admin: 'Администратор', organizer: 'Организатор', player: 'Игрок' }
const page = ref('games')
const gameId = ref(null)
function syncPage() {
  let path = location.pathname
  if (path === '/' || path === '/index.php') path = location.hash === '#users' ? '/users/' : '/games/'
  if (path === '/games' || path === '/users' || path === '/profile') path += '/'
  if (/^\/games\/[1-9]\d*$/.test(path)) path += '/'
  if (path === '/users/') path = '/profile/'
  if (path !== location.pathname || ['#games', '#users'].includes(location.hash)) {
    history.replaceState(null, '', path + location.search)
  }
  const detail = path.match(/^\/games\/([1-9]\d*)\/$/)
  gameId.value = detail && Number.isSafeInteger(Number(detail[1])) ? Number(detail[1]) : null
  page.value = path === '/profile/' ? 'profile' : path === '/games/' || gameId.value !== null ? 'games' : 'not-found'
}
function goTo(path) {
  if (location.pathname !== path) history.pushState(null, '', path)
  syncPage()
}
function navigate(event, path) {
  if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  goTo(path)
}
syncPage()
window.addEventListener('popstate', syncPage)
window.addEventListener('hashchange', syncPage)
onUnmounted(() => {
  window.removeEventListener('popstate', syncPage)
  window.removeEventListener('hashchange', syncPage)
})
async function login() {
  busy.value = true; error.value = ''
  try {
    await api('/api/csrf-cookie')
    user.value = await api('/api/login', { method: 'POST', body: { email: email.value, password: password.value } })
    password.value = ''
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function logout() {
  try { await api('/api/logout', { method: 'POST' }); user.value = null }
  catch (e) { error.value = e.message }
}
onMounted(async () => {
  try {
    const response = await fetch('/api/me', { headers: { Accept: 'application/json' } })
    if (response.ok) { user.value = await response.json() }
    else if (response.status !== 401) throw new Error('Не удалось подключиться к API')
  } catch (e) { error.value = e.message } finally { loading.value = false }
})
</script>

<template>
  <main>
    <header><a class="brand" href="/games/" @click="navigate($event, '/games/')">⚽ E-тетрадь v0.0.1</a><div v-if="user" class="account-actions"><a class="profile-link button-link" href="/profile/" @click="navigate($event, '/profile/')" :aria-current="page === 'profile' ? 'page' : undefined">{{ user.name }}</a><button @click="logout">Выйти</button></div></header>
    <p v-if="error" role="alert" class="error">{{ error }}</p>
    <p v-if="loading">Загрузка…</p>
    <form v-else-if="!user" @submit.prevent="login" class="panel login">
      <h2>Вход в приложение</h2>
      <label>Email<input v-model="email" type="email" autocomplete="username" required></label>
      <label>Пароль<input v-model="password" type="password" autocomplete="current-password" required></label>
      <button class="primary" :disabled="busy">{{ busy ? 'Входим…' : 'Войти' }}</button>
    </form>
    <section v-else>
      <section v-if="page === 'profile'" aria-labelledby="profile-title"><div class="section-heading"><h1 id="profile-title">Профиль</h1><a class="button-link" href="/games/" @click="navigate($event, '/games/')">К играм</a></div><div class="panel"><dl class="profile-details"><dt>Имя</dt><dd>{{ user.name }}</dd><dt>Email для входа</dt><dd>{{ user.email }}</dd><dt>Права доступа</dt><dd>{{ user.roles.map(role => roleNames[role.name] || role.name).join(', ') }}</dd></dl></div><DisputesPage v-if="isAdmin" /><UsersPage v-if="canManageUsers" :current-user="user" @updated="user = $event" /></section>
      <GamesPage v-else-if="page === 'games'" :current-user="user" :game-id="gameId" @navigate="goTo" />
      <p v-else role="alert" class="error">Страница не найдена. Выберите раздел в меню.</p>
    </section>
  </main>
</template>
