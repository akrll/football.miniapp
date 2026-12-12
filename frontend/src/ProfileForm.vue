<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { api } from './api'

const props = defineProps({ currentUser: { type: Object, required: true } })
const emit = defineEmits(['updated'])
const busy = ref(false), error = ref(''), notice = ref('')
const form = reactive({ name: '', email: '', password: '', confirmation: '', currentPassword: '' })
const roleNames = { admin: 'Администратор', organizer: 'Организатор', player: 'Игрок' }
const needsPassword = computed(() => Boolean(form.password) || form.email.trim().toLowerCase() !== props.currentUser.email.toLowerCase())
watch(() => props.currentUser, user => {
  Object.assign(form, { name: user.name, email: user.email, password: '', confirmation: '', currentPassword: '' })
}, { immediate: true })
async function save() {
  if (busy.value) return
  error.value = ''; notice.value = ''
  if (form.password !== form.confirmation) { error.value = 'Пароли не совпадают.'; return }
  busy.value = true
  try {
    const body = { name: form.name, email: form.email }
    if (form.password) body.password = form.password
    if (needsPassword.value) body.current_password = form.currentPassword
    const account = await api('/api/me', { method: 'PATCH', body })
    form.password = ''; form.confirmation = ''; form.currentPassword = ''
    emit('updated', account)
    notice.value = 'Профиль сохранён.'
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
</script>

<template>
  <form class="panel user-form" @submit.prevent="save">
    <p v-if="error" role="alert" class="error">{{ error }}</p>
    <p v-if="notice" role="status" class="success">{{ notice }}</p>
    <fieldset :disabled="busy">
      <div class="form-grid">
        <label>Имя<input v-model.trim="form.name" required maxlength="255" autocomplete="name"></label>
        <label>Email для входа<input v-model.trim="form.email" required type="email" maxlength="255" autocomplete="username" autocapitalize="none"></label>
        <label>Новый пароль<input v-model="form.password" type="password" minlength="12" autocomplete="new-password"><small class="muted">Оставьте пустым, чтобы сохранить текущий. Минимум 12 символов, максимум 72 байта.</small></label>
        <label>Повторите новый пароль<input v-model="form.confirmation" type="password" :required="Boolean(form.password)" autocomplete="new-password"></label>
      </div>
      <label v-if="needsPassword">Текущий пароль<input v-model="form.currentPassword" type="password" required autocomplete="current-password"><small class="muted">Для подтверждения смены email или пароля.</small></label>
      <p class="muted">Права доступа: {{ currentUser.roles.map(role => roleNames[role.name] || role.name).join(', ') }}</p>
      <button class="accent" type="submit">{{ busy ? 'Сохраняем…' : 'Сохранить профиль' }}</button>
    </fieldset>
  </form>
</template>
