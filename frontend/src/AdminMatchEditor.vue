<script setup>
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { api } from './api'
const props = defineProps({ eventId: { type: Number, required: true }, match: { type: Object, required: true } })
const emit = defineEmits(['updated', 'close'])
const dialog = ref(null)
let previousFocus, previousOverflow
function closeEditor() { if (!busy.value) emit('close') }
onMounted(() => {
  previousFocus = document.activeElement
  previousOverflow = document.body.style.overflow
  dialog.value.showModal()
  document.body.style.overflow = 'hidden'
})
onBeforeUnmount(() => {
  dialog.value?.close()
  document.body.style.overflow = previousOverflow
  if (previousFocus?.isConnected) previousFocus.focus({ preventScroll: true })
})
const result = ref(props.match.result), busy = ref(false), error = ref(''), deleting = ref(null), editingNote = ref(null)
const form = reactive({ type: 'foul', occurred_time: new Date().toTimeString().slice(0, 5), goal_side: '' })
const base = `/api/events/${props.eventId}/matches/${props.match.id}`
const typeName = type => ({ foul: 'Фол', goal: 'Гол', var: 'VAR', save: 'Сейв' }[type] || type)
function editNote(note) { editingNote.value = note.id; Object.assign(form, { type: note.type, occurred_time: note.occurred_time, goal_side: note.goal_side ?? '' }); error.value = '' }
function newNote() { editingNote.value = null; Object.assign(form, { type: 'foul', occurred_time: new Date().toTimeString().slice(0, 5), goal_side: '' }) }
async function change(path, method, body) {
  busy.value = true; error.value = ''
  try { emit('updated', await api(path, { method, ...(body ? { body } : {}) })) }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
</script>
<template>
  <Teleport to="body">
  <dialog ref="dialog" class="match-editor-dialog" aria-labelledby="match-edit-title" @cancel.prevent="closeEditor" @click.self="closeEditor">
  <section class="panel match-editor-content"><div class="section-heading"><h3 id="match-edit-title">Редактирование матча: {{ match.home_team.name }} — {{ match.away_team.name }}</h3><button type="button" autofocus :disabled="busy" aria-label="Закрыть редактирование" @click="closeEditor">✕</button></div>
    <p class="muted">Круг {{ match.round_no }}. Очки пересчитаются автоматически. Уже назначенные пары не меняются. Исправления сохраняются в журнале.</p><p v-if="error" role="alert" class="error">{{ error }}</p>
    <form v-if="match.status === 'finished'" @submit.prevent="change(`${base}/result`, 'PATCH', { result, expected_result: match.result })"><fieldset :disabled="busy"><label>Результат<select v-model="result"><option value="home">Победа: {{ match.home_team.name }}</option><option value="draw">Ничья</option><option value="away">Победа: {{ match.away_team.name }}</option></select></label><button class="accent" type="submit">Сохранить результат</button></fieldset></form>
    <h4>Пометки</h4><ul v-if="match.notes.length"><li v-for="note in match.notes" :key="note.id"><p>{{ note.occurred_time }} · {{ typeName(note.type) }} · {{ note.goal_side === 'near' ? 'Ближние ворота' : note.goal_side === 'far' ? 'Дальние ворота' : 'Ворота не указаны' }}</p><div class="actions"><button :disabled="busy" @click="editNote(note)">Изменить</button><button class="danger" :disabled="busy" @click="deleting = note.id">Удалить</button></div><div v-if="deleting === note.id" role="alert"><p>Удалить эту пометку?</p><div class="actions"><button class="danger" :disabled="busy" @click="change(`${base}/notes/${note.id}`, 'DELETE')">Да, удалить</button><button :disabled="busy" @click="deleting = null">Отмена</button></div></div></li></ul><p v-else class="muted">Пометок нет.</p>
    <form @submit.prevent="change(editingNote ? `${base}/notes/${editingNote}` : `${base}/notes`, editingNote ? 'PATCH' : 'POST', form)"><fieldset :disabled="busy"><h4>{{ editingNote ? 'Изменить пометку' : 'Добавить пометку' }}</h4><label>Время<input v-model="form.occurred_time" type="time" step="60" required></label><label>Тип<select v-model="form.type"><option value="foul">Фол</option><option value="goal">Гол</option><option value="var">VAR</option><option value="save">Сейв</option></select></label><label>Ворота<select v-model="form.goal_side" required><option disabled value="">Выберите ворота</option><option value="near">Ближние</option><option value="far">Дальние</option></select></label><div class="actions"><button class="accent" type="submit">Сохранить пометку</button><button v-if="editingNote" type="button" @click="newNote">Новая пометка</button></div></fieldset></form>
    <p><button :disabled="busy" @click="closeEditor">Закрыть редактирование</button></p>
  </section>
  </dialog>
  </Teleport>
</template>
<style scoped>
.match-editor-dialog{width:calc(100% - 32px);max-width:720px;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);margin:auto;padding:0;border:1px solid #425b4b;border-radius:16px;background:#17271f;color:#e8f3ed;overflow:auto;overscroll-behavior:contain}
.match-editor-dialog::backdrop{background:rgb(0 0 0 / 70%)}
.match-editor-content{margin:0;border:0;border-radius:0;overflow-wrap:anywhere}
.section-heading{align-items:flex-start;flex-wrap:nowrap}.section-heading h3{margin:0;flex:1;min-width:0}.section-heading button{flex-shrink:0;padding:8px 12px}
textarea{width:100%;padding:12px;background:#0d1914;color:inherit;border:1px solid #425b4b;border-radius:8px;font:inherit}li{margin:16px 0}
@media(max-width:480px){.match-editor-content{padding:18px}}
</style>
