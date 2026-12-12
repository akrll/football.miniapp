<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { api } from './api'

const props = defineProps({ currentUser: { type: Object, required: true } })
const emit = defineEmits(['updated'])
const isAdmin = computed(() => props.currentUser.roles.some(role => role.name === 'admin'))
const canEdit = account => isAdmin.value || account.roles.some(role => role.name === 'player')
const roles = [
  { value: 'player', name: 'Игрок', description: 'Просмотр команд и матчей.' },
  { value: 'organizer', name: 'Организатор', description: 'Создание команд и матчей, управление всеми играми.' },
  { value: 'admin', name: 'Администратор', description: 'Управление пользователями, ролями и всеми матчами.' },
]
const users = ref([]), page = ref(1), lastPage = ref(1), total = ref(0)
const loading = ref(false), saving = ref(false), deleting = ref(false)
const error = ref(''), notice = ref(''), editingId = ref(null), formOpen = ref(false), deleteTarget = ref(null)
const form = reactive({ name: '', email: '', password: '', confirmation: '', role: 'player' })
const roleName = account => account.roles.map(role => roles.find(item => item.value === role.name)?.name || role.name).join(', ')

async function load(targetPage = page.value) {
  loading.value = true; error.value = ''
  try {
    const result = await api(`/api/users?page=${targetPage}`)
    users.value = result.data; page.value = result.current_page; lastPage.value = result.last_page; total.value = result.total
  } catch (e) { error.value = e.message } finally { loading.value = false }
}
function openForm(account = null) {
  editingId.value = account?.id ?? null
  Object.assign(form, { name: account?.name ?? '', email: account?.email ?? '', password: '', confirmation: '', role: account?.roles[0]?.name ?? 'player' })
  error.value = ''; notice.value = ''; deleteTarget.value = null; formOpen.value = true
}
function closeForm() { formOpen.value = false; form.password = ''; form.confirmation = '' }
async function save() {
  error.value = ''; notice.value = ''
  if (form.password !== form.confirmation) { error.value = 'Пароли не совпадают.'; return }
  saving.value = true
  try {
    const body = { name: form.name, email: form.email, role: form.role }
    if (form.password) body.password = form.password
    const account = await api(editingId.value ? `/api/users/${editingId.value}` : '/api/users', { method: editingId.value ? 'PATCH' : 'POST', body })
    if (account.id === props.currentUser.id) emit('updated', account)
    notice.value = editingId.value ? 'Данные пользователя сохранены.' : 'Пользователь создан. Для входа используйте указанные email и пароль.'
    closeForm(); await load(editingId.value ? page.value : 1)
  } catch (e) { error.value = e.message } finally { saving.value = false }
}
async function removeUser() {
  deleting.value = true; error.value = ''; notice.value = ''
  try {
    await api(`/api/users/${deleteTarget.value.id}`, { method: 'DELETE' })
    deleteTarget.value = null; notice.value = 'Пользователь удален. Доступ к приложению закрыт.'
    await load(users.value.length === 1 && page.value > 1 ? page.value - 1 : page.value)
  } catch (e) { error.value = e.message } finally { deleting.value = false }
}
onMounted(() => load())
</script>

<template>
  <section aria-labelledby="users-title">
    <div class="section-heading"><div><h2 id="users-title">Пользователи</h2><p class="muted">Учетные записи и права доступа · {{ total }}</p></div><button class="accent" :disabled="saving || deleting" @click="openForm()">Добавить пользователя</button></div>
    <p v-if="error" role="alert" class="error">{{ error }}</p>
    <p v-if="notice" role="status" class="success">{{ notice }}</p>
    <form v-if="formOpen" class="panel user-form" @submit.prevent="save">
      <h3>{{ editingId ? 'Редактирование пользователя' : 'Новый пользователь' }}</h3>
      <fieldset :disabled="saving"><div class="form-grid">
        <label>Имя<input v-model.trim="form.name" required maxlength="255" autocomplete="name"></label>
        <label>Email для входа<input v-model.trim="form.email" required type="email" maxlength="255" autocomplete="off" autocapitalize="none"></label>
        <label>{{ editingId ? 'Новый пароль' : 'Пароль' }}<input v-model="form.password" type="password" :required="!editingId" minlength="12" autocomplete="new-password"><small class="muted">{{ editingId ? 'Оставьте пустым, чтобы сохранить текущий.' : 'Не менее 12 символов (максимум 72 байта).' }}</small></label>
        <label>Повторите пароль<input v-model="form.confirmation" type="password" :required="Boolean(form.password)" autocomplete="new-password"></label>
      </div>
      <label>Права доступа<select v-model="form.role" :disabled="editingId === currentUser.id"><option v-for="role in (isAdmin ? roles : roles.filter(role => role.value === 'player'))" :key="role.value" :value="role.value">{{ role.name }}</option></select></label>
      <p class="muted">{{ roles.find(role => role.value === form.role)?.description }}</p>
      <p v-if="editingId === currentUser.id" class="muted">Собственную роль администратора изменить нельзя.</p>
      <div class="actions"><button class="accent" type="submit">{{ saving ? 'Сохраняем…' : 'Сохранить' }}</button><button type="button" @click="closeForm">Отмена</button></div></fieldset>
    </form>
    <div v-if="deleteTarget" class="panel delete-confirmation" role="alertdialog" aria-labelledby="delete-title" aria-describedby="delete-description" :aria-busy="deleting">
      <h3 id="delete-title">Удалить пользователя «{{ deleteTarget.name }}»?</h3><p id="delete-description">{{ deleteTarget.email }} потеряет доступ. История команд и матчей сохранится.</p>
      <div class="actions"><button class="danger" :disabled="deleting" @click="removeUser">{{ deleting ? 'Удаляем…' : 'Удалить пользователя' }}</button><button :disabled="deleting" @click="deleteTarget = null">Отмена</button></div>
    </div>
    <p v-if="loading" role="status">Загрузка пользователей…</p>
    <div v-else-if="!users.length" class="panel muted">Пользователей пока нет.</div>
    <div v-else class="panel table-container"><table><thead><tr><th scope="col">Имя</th><th scope="col">Email для входа</th><th scope="col">Права</th><th scope="col">Действия</th></tr></thead>
      <tbody><tr v-for="account in users" :key="account.id"><td>{{ account.name }} <small v-if="account.id === currentUser.id" class="muted">(вы)</small></td><td>{{ account.email }}</td><td>{{ roleName(account) }}</td>
        <td><div class="actions"><button :disabled="!canEdit(account) || saving || deleting" :aria-label="`Редактировать ${account.name}`" @click="openForm(account)">Изменить</button><button class="danger" :disabled="!canEdit(account) || account.id === currentUser.id || saving || deleting" :title="account.id === currentUser.id ? 'Нельзя удалить собственный аккаунт' : ''" :aria-label="`Удалить ${account.name}`" @click="closeForm(); error = ''; notice = ''; deleteTarget = account">Удалить</button></div></td>
      </tr></tbody></table></div>
    <nav v-if="lastPage > 1" class="pagination" aria-label="Страницы пользователей"><button :disabled="page === 1 || loading || saving || deleting" @click="load(page - 1)">Назад</button><span>Страница {{ page }} из {{ lastPage }}</span><button :disabled="page === lastPage || loading || saving || deleting" @click="load(page + 1)">Далее</button></nav>
  </section>
</template>
