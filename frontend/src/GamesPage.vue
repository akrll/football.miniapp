<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { api } from './api'
import AdminMatchEditor from './AdminMatchEditor.vue'

const props = defineProps({ currentUser: { type: Object, required: true }, gameId: { type: Number, default: null } })
const emit = defineEmits(['navigate'])
const isAdmin = computed(() => props.currentUser.roles.some(role => role.name === 'admin'))
const editMatch = ref(null), disputeMatch = ref(null), disputeReason = ref('')
async function sendDispute() {
  busy.value = true; error.value = ''; notice.value = ''
  try { await api(`/api/events/${selected.value.id}/matches/${disputeMatch.value.id}/disputes`, { method: 'POST', body: { reason: disputeReason.value } }); disputeMatch.value = null; disputeReason.value = ''; notice.value = 'Оспаривание отправлено администратору.' }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
async function adminUpdated(event) {
  const historyPage = selected.value.history.current_page
  editMatch.value = null; applyEvent(event); await openEvent(event.id, historyPage); notice.value = 'Исправления сохранены, таблица обновлена.'
}
let detailRequest = 0
const canCreate = computed(() => props.currentUser.roles.some(role => ['admin', 'organizer'].includes(role.name)))
const canManage = computed(() => selected.value && canCreate.value)
const events = ref([]), legacy = ref([]), selected = ref(null), creating = ref(false)
const loading = ref(false), busy = ref(false), error = ref(''), notice = ref(''), confirmFinish = ref(false)
const deleteTarget = ref(null)
const deleteDialog = ref(null)
async function askDelete(id, name, legacyGame = false) {
  deleteTarget.value = { id, name, legacyGame }; error.value = ''
  await nextTick()
  deleteDialog.value?.focus()
}
async function deleteGame() {
  const target = deleteTarget.value
  if (!target || busy.value) return
  busy.value = true; error.value = ''; notice.value = ''
  try {
    await api(`/api/${target.legacyGame ? 'games' : 'events'}/${target.id}`, { method: 'DELETE' })
    deleteTarget.value = null
    if (target.legacyGame) { legacy.value = legacy.value.filter(game => game.id !== target.id) }
    else {
      if (props.gameId !== null) { await backToList() }
      else {
        await loadList(page.value)
        if (page.value > lastPage.value) await loadList(lastPage.value)
      }
    }
    notice.value = 'Игра удалена.'
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
const page = ref(1), lastPage = ref(1), firstPairs = ref([])
const localNow = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const noteMatchId = ref(null)
const currentTime = () => new Date().toTimeString().slice(0, 5)
const noteForm = reactive({ occurred_time: currentTime(), type: 'foul', goal_side: '' })
const noteTypeName = type => ({ foul: 'Фол', goal: 'Гол', var: 'VAR' }[type] || type)
const lastMatchInRound = computed(() => selected.value?.matches.filter(match => ['queued', 'playing'].includes(match.status)).length === 1)
function openNote(match) { noteMatchId.value = match.id; noteForm.occurred_time = currentTime(); noteForm.type = 'foul'; noteForm.goal_side = '' }
async function saveNote() {
  busy.value = true; error.value = ''; notice.value = ''
  try {
    applyEvent(await api(`/api/events/${selected.value.id}/matches/${noteMatchId.value}/notes`, { method: 'POST', body: { type: noteForm.type, occurred_time: noteForm.occurred_time, goal_side: noteForm.goal_side } }))
    noteMatchId.value = null; notice.value = 'Пометка добавлена.'
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
const form = reactive({ name: '', starts_at: localNow(), team_count: 3, field_count: 1, teams: [] })
const maxFields = computed(() => Math.max(1, Math.floor(Number(form.team_count) / 2)))
const statusName = value => ({ planned: 'Запланирована', active: 'Идет игра', finished: 'Завершена', playing: 'На поле', queued: 'Ожидает', cancelled: 'Отменен' }[value] || value)
const dateLabel = value => new Date(value).toLocaleDateString('ru-RU', { timeZone: 'UTC' })
const resultLabel = match => match.result === 'draw' ? 'Ничья' : `Победа: ${match.result === 'home' ? match.home_team.name : match.away_team.name}`
const sortedStandings = computed(() => [...(selected.value?.standings ?? [])].sort((a, b) => b.points - a.points || a.team.position - b.team.position))
const activeMatches = computed(() => selected.value?.matches.filter(match => match.status === 'playing') ?? [])
const fields = computed(() => Array.from({ length: selected.value?.field_count ?? 0 }, (_, i) => ({ number: i + 1, match: activeMatches.value.find(match => match.field_no === i + 1) })))

function syncTeams() {
  const count = Number(form.team_count)
  if (!Number.isInteger(count) || count < 2 || count > 32) return
  form.teams = Array.from({ length: count }, (_, i) => form.teams[i] ?? { name: `Команда ${i + 1}`, players: '' })
  if (form.field_count > maxFields.value) form.field_count = maxFields.value
}
watch(() => form.team_count, syncTeams)
syncTeams()
async function loadList(targetPage = page.value) {
  loading.value = true; error.value = ''
  try {
    const result = await api(`/api/events?page=${targetPage}`)
    events.value = result.data; page.value = result.current_page; lastPage.value = result.last_page
  } catch (e) { error.value = e.message } finally { loading.value = false }
}
function applyEvent(event) {
  const changed = selected.value?.id !== event.id
  selected.value = event
  if (!event.matches.some(match => match.id === noteMatchId.value && match.status === 'playing')) noteMatchId.value = null
  if (changed) {
    editMatch.value = null; disputeMatch.value = null; disputeReason.value = ''
    firstPairs.value = Array.from({ length: event.field_count }, (_, i) => ({ home_team_id: event.teams[i * 2].id, away_team_id: event.teams[i * 2 + 1].id }))
  }
}
async function openEvent(id, historyPage = 1) {
  if (props.gameId !== id) { emit('navigate', `/games/${id}/`); return }
  const request = ++detailRequest
  loading.value = true; error.value = ''; notice.value = ''; confirmFinish.value = false
  try {
    const event = await api(`/api/events/${id}?history_page=${historyPage}`)
    if (request === detailRequest && props.gameId === id) { applyEvent(event); creating.value = false }
  } catch (e) { if (request === detailRequest) error.value = e.message }
  finally { if (request === detailRequest) loading.value = false }
}
async function backToList() {
  if (props.gameId !== null) { emit('navigate', '/games/'); return }
  detailRequest++
  selected.value = null; creating.value = false; error.value = ''; notice.value = ''; confirmFinish.value = false
  await loadList()
}
function openCreate() { selected.value = null; creating.value = true; error.value = ''; notice.value = ''; form.starts_at = localNow() }
async function createEvent() {
  syncTeams(); error.value = ''

  busy.value = true
  try {
    const event = await api('/api/events', { method: 'POST', body: { name: form.name, starts_at: form.starts_at, team_count: form.team_count, field_count: form.field_count, teams: form.teams.map(team => ({ name: team.name })) } })
    applyEvent(event); creating.value = false; emit('navigate', `/games/${event.id}/`); notice.value = 'Игра создана. Выберите первые пары и запустите игру.'
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function startEvent() {
  busy.value = true; error.value = ''; notice.value = ''
  try { applyEvent(await api(`/api/events/${selected.value.id}/start`, { method: 'POST', body: { first_pairs: firstPairs.value } })); notice.value = 'Игра началась. После выбора результата следующие пары назначаются автоматически.' }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
async function saveResult(match, result) {
  busy.value = true; error.value = ''; notice.value = ''
  const previousRound = selected.value.current_round
  try {
    applyEvent(await api(`/api/events/${selected.value.id}/matches/${match.id}/result`, { method: 'POST', body: { result } }))
    notice.value = selected.value.current_round > previousRound ? `Круг ${previousRound} полностью завершен и учтен. Начался круг ${selected.value.current_round}.` : 'Результат сохранен. Следующая доступная пара назначена на поле.'
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function finishEvent() {
  busy.value = true; error.value = ''; notice.value = ''
  try { applyEvent(await api(`/api/events/${selected.value.id}/finish`, { method: 'POST', body: {} })); confirmFinish.value = false; notice.value = 'Игра завершена. В итогах учтены только полные круги.' }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
function teamTaken(id, fieldIndex, side) {
  return firstPairs.value.some((pair, i) => (i !== fieldIndex || side !== 'home') && pair.home_team_id === id || (i !== fieldIndex || side !== 'away') && pair.away_team_id === id)
}
watch(() => props.gameId, id => {
  deleteTarget.value = null
  if (id !== null) {
    if (selected.value?.id !== id) { selected.value = null; creating.value = false; openEvent(id) }
  } else backToList()
}, { immediate: true })
onMounted(async () => {
  try { legacy.value = (await api('/api/games')).data } catch { /* The new games list remains usable independently. */ }
})
</script>

<template>
  <section aria-labelledby="games-title">
    <div class="section-heading"><h2 id="games-title">{{ selected ? selected.name : creating ? 'Новая игра' : 'Игры' }}</h2><div class="actions">
      <button v-if="selected || creating || gameId" :disabled="busy" @click="backToList">К списку игр</button>
      <button v-if="!selected && !creating && canCreate" class="accent" @click="openCreate">Добавить игру</button>
      <button v-if="selected" :disabled="busy || loading" @click="openEvent(selected.id)">Обновить</button>
      <button v-if="selected && isAdmin" class="danger" :disabled="busy || loading" @click="askDelete(selected.id, selected.name)">Удалить игру</button>
    </div></div>
    <p v-if="error" role="alert" class="error">{{ error }}</p><p v-if="notice" role="status" class="success">{{ notice }}</p><p v-if="loading" role="status">Загрузка…</p>
    <div v-if="deleteTarget && isAdmin" ref="deleteDialog" tabindex="-1" class="panel" role="alertdialog" aria-labelledby="delete-game-title" aria-describedby="delete-game-description"><h3 id="delete-game-title">Удалить игру «{{ deleteTarget.name }}»?</h3><p id="delete-game-description">Игра исчезнет из списка и станет недоступна по ссылке. Восстановление через интерфейс не предусмотрено.</p><div class="actions"><button class="danger" :disabled="busy || loading" @click="deleteGame">{{ busy ? 'Удаляем…' : 'Подтвердить удаление' }}</button><button :disabled="busy" @click="deleteTarget = null">Отмена</button></div></div>

    <form v-if="creating" class="panel" @submit.prevent="createEvent"><fieldset :disabled="busy">
      <div class="form-grid"><label>Название игры<input v-model.trim="form.name" required maxlength="255" placeholder="Введите название игры"></label><label>Дата игры<input v-model="form.starts_at" type="date" required></label>
        <div class="form-grid counts"><label>Команд<input v-model.number="form.team_count" type="number" min="2" max="32" required></label><label>Полей<input v-model.number="form.field_count" type="number" min="1" :max="maxFields" required></label></div>
      </div>
      <p class="muted">От 2 до 32 команд. На каждом поле играют две команды. В команде максимум 8 игроков. Заполнение составов пока недоступно.</p>
      <div class="team-grid"><div v-for="(team, i) in form.teams" :key="i" class="roster-card"><label>Название команды {{ i + 1 }}<input v-model.trim="team.name" required maxlength="255"></label><label>Игроки<textarea rows="3" disabled placeholder="Заполнение состава пока недоступно" :aria-describedby="`roster-${i}`"></textarea></label><small :id="`roster-${i}`" class="muted">Заполнение игроков временно отключено.</small></div></div>
      <div class="actions form-actions"><button class="accent" type="submit">{{ busy ? 'Создаем…' : 'Создать игру' }}</button><button type="button" @click="backToList">Отмена</button></div>
    </fieldset></form>

    <template v-else-if="selected">
      <div class="panel event-info"><span class="badge">{{ statusName(selected.status) }}</span><p>{{ dateLabel(selected.starts_at) }}</p><p class="muted">Команд: {{ selected.team_count }} · Полей: {{ selected.field_count }} · Завершено кругов: {{ selected.completed_rounds }}</p></div>
      <form v-if="selected.status === 'planned' && canManage" class="panel" @submit.prevent="startEvent"><fieldset :disabled="busy || loading"><h3>Кто играет первым?</h3><p class="muted">Выберите по паре для каждого поля. При ничьей продолжит первая команда в паре.</p>
        <div class="team-grid"><div v-for="(pair, i) in firstPairs" :key="i"><h4>Поле {{ i + 1 }}</h4><label>Первая команда<select v-model.number="pair.home_team_id" required><option value="">Выберите команду</option><option v-for="team in selected.teams" :key="team.id" :value="team.id" :disabled="teamTaken(team.id, i, 'home')">{{ team.name }}</option></select></label><label>Вторая команда<select v-model.number="pair.away_team_id" required><option value="">Выберите команду</option><option v-for="team in selected.teams" :key="team.id" :value="team.id" :disabled="teamTaken(team.id, i, 'away')">{{ team.name }}</option></select></label></div></div>
        <button class="accent" type="submit">{{ busy ? 'Запускаем…' : 'Начать игру' }}</button>
      </fieldset></form>
      <p v-if="selected.status === 'planned' && !canManage" class="panel muted">Организатор выберет первые пары и запустит игру.</p>

      <template v-if="selected.status === 'active'">
        <div class="section-heading"><h3>Круг {{ selected.current_round }} · Сейчас на полях</h3><button v-if="canManage" class="danger" :disabled="busy" @click="confirmFinish = true">Завершить игру</button></div>
        <div v-if="confirmFinish" class="panel delete-confirmation" role="alertdialog" aria-labelledby="finish-title" aria-describedby="finish-description"><h3 id="finish-title">Завершить игру?</h3><p id="finish-description">Результаты незавершенного круга {{ selected.current_round }} не попадут в итоги. Незаконченные матчи будут отменены.</p><div class="actions"><button class="danger" :disabled="busy" @click="finishEvent">Завершить</button><button :disabled="busy" @click="confirmFinish = false">Продолжить игру</button></div></div>
        <p class="muted">В первом круге победитель играет со свободной командой, если эта пара еще не встречалась. При ничьей продолжает первая команда. Затем повторяется порядок полного круга.</p>
        <div class="field-grid"><article v-for="field in fields" :key="field.number" class="panel field-card"><p class="eyebrow">ПОЛЕ {{ field.number }} · КРУГ {{ selected.current_round }}</p><template v-if="field.match"><p v-if="lastMatchInRound" class="success">Последняя игра в этом круге</p><h3>{{ field.match.home_team.name }} — {{ field.match.away_team.name }}</h3>
          <div v-if="canManage" class="result-buttons"><button class="accent" :disabled="busy || loading" @click="saveResult(field.match, 'home')">Победа: {{ field.match.home_team.name }}</button><button :disabled="busy || loading" @click="saveResult(field.match, 'draw')">Ничья</button><button class="accent" :disabled="busy || loading" @click="saveResult(field.match, 'away')">Победа: {{ field.match.away_team.name }}</button><p class="muted">Выбор завершает матч и запускает следующую пару.</p></div><p v-else class="muted">Матч идет. Организатор внесет результат после окончания.</p>
          <button v-if="canManage && noteMatchId !== field.match.id" :disabled="busy || loading" @click="openNote(field.match)">Добавить пометку</button>
          <form v-if="canManage && noteMatchId === field.match.id" class="note-form" @submit.prevent="saveNote"><fieldset :disabled="busy || loading"><label>Время события<input v-model="noteForm.occurred_time" type="time" step="60" required></label><label>Тип события<select v-model="noteForm.type" required><option value="foul">Фол</option><option value="goal">Гол</option><option value="var">VAR</option></select></label><label>Ворота<select v-model="noteForm.goal_side" required><option disabled value="">Выберите ворота</option><option value="near">Ближние</option><option value="far">Дальние</option></select></label><div class="actions"><button class="accent" type="submit">Сохранить пометку</button><button type="button" @click="noteMatchId = null">Отмена</button></div></fieldset></form>
          <ul v-if="field.match.notes.length" class="match-notes"><li v-for="note in field.match.notes" :key="note.id">{{ note.occurred_time }} · {{ noteTypeName(note.type) }}<span v-if="note.goal_side"> · {{ note.goal_side === 'near' ? 'Ближние ворота' : 'Дальние ворота' }}</span></li></ul>
          <button v-if="isAdmin" :disabled="busy || loading" @click="editMatch = field.match; noteMatchId = null; disputeMatch = null">Управление пометками</button>
        </template><p v-else class="muted">Поле ожидает свободные команды. Следующая пара появится автоматически.</p></article></div>
      </template>

      <div v-if="selected.status === 'finished'" class="panel"><h3>Игра завершена</h3><p>Учтено полных кругов: {{ selected.completed_rounds }}.</p><p class="muted">Матчи незавершенного круга не учитываются в итогах.</p></div>
      <h3>{{ selected.status === 'active' ? 'Текущая таблица' : 'Итоги полных кругов' }}</h3><p class="muted">Победа — 3 очка, ничья — 1, поражение — 0. {{ selected.status === 'active' ? 'Таблица обновляется после каждого матча. Результаты текущего круга предварительные и будут исключены, если круг не завершить.' : 'Незавершенный круг не учитывается.' }}</p>
      <div class="panel table-container standings-container"><table class="standings-table"><thead><tr><th scope="col">Команда</th><th scope="col" title="Игр" aria-label="Игр">И</th><th scope="col" title="Побед" aria-label="Побед">В</th><th scope="col" title="Ничьих" aria-label="Ничьих">Н</th><th scope="col" title="Поражений" aria-label="Поражений">П</th><th scope="col" title="Очки" aria-label="Очки">О</th></tr></thead><tbody><tr v-for="row in sortedStandings" :key="row.team.id"><th scope="row">{{ row.team.name }}</th><td>{{ row.played }}</td><td>{{ row.wins }}</td><td>{{ row.draws }}</td><td>{{ row.losses }}</td><td>{{ row.points }}</td></tr></tbody></table></div>

      <details class="panel"><summary>Команды и составы</summary><div class="team-grid"><div v-for="team in selected.teams" :key="team.id"><h4>{{ team.name }}</h4><ol v-if="team.players.length"><li v-for="(player, i) in team.players" :key="i">{{ player }}</li></ol><p v-else class="muted">Состав не заполнен.</p></div></div></details>
      <details v-if="selected.matches.length" class="panel"><summary>Все пары круга {{ selected.current_round }}</summary><ul class="match-list"><li v-for="match in selected.matches" :key="match.id"><span>{{ match.home_team.name }} — {{ match.away_team.name }}</span><span class="muted">{{ match.status === 'finished' ? resultLabel(match) : statusName(match.status) }}</span><button v-if="isAdmin && match.started_at" :disabled="busy || loading" @click="editMatch = match; disputeMatch = null">Исправить / пометки</button></li></ul></details>
      <details v-if="selected.schedule.length" class="panel"><summary>Порядок повторяющегося круга</summary><ol><li v-for="(pair, i) in selected.schedule" :key="i">{{ pair.home_team.name }} — {{ pair.away_team.name }}</li></ol><p class="muted">На нескольких полях следующая пара выбирается с учетом занятости команд. Каждая пара встречается один раз за круг.</p></details>

      <details class="panel" :key="`history-${selected.id}`"><summary>История результатов ({{ selected.history.total }})</summary><p v-if="!selected.history.total" class="muted">Завершенных матчей пока нет.</p><div v-else class="panel table-container"><table><thead><tr><th>Круг</th><th>Матч</th><th>Результат</th><th>Сохранил</th><th>Учет</th><th>Действия</th></tr></thead><tbody><tr v-for="match in selected.history.data" :key="match.id"><td>{{ match.round_no }}</td><td>{{ match.home_team.name }} — {{ match.away_team.name }}</td><td>{{ resultLabel(match) }}<details v-if="match.notes.length"><summary>Пометки ({{ match.notes.length }})</summary><ul><li v-for="note in match.notes" :key="note.id">{{ note.occurred_time }} · {{ noteTypeName(note.type) }}<span v-if="note.goal_side"> · {{ note.goal_side === 'near' ? 'Ближние ворота' : 'Дальние ворота' }}</span></li></ul></details></td><td>{{ match.saved_by_name || 'Не указан (старая запись)' }}<p v-if="match.edited_by_name" class="muted">Исправил: {{ match.edited_by_name }}</p></td><td :class="match.is_counted ? 'success' : 'muted'">{{ match.is_counted ? 'Учтен' : selected.status === 'finished' ? 'Не учтен: круг не завершен' : 'Предварительно: круг не завершен' }}</td><td><div class="actions"><button :disabled="busy || loading" @click="disputeMatch = match; disputeReason = ''; editMatch = null">Оспорить</button><button v-if="isAdmin" :disabled="busy || loading" @click="editMatch = match; disputeMatch = null">Исправить / пометки</button></div></td></tr></tbody></table></div>
      <nav v-if="selected.history.last_page > 1" class="pagination" aria-label="История результатов"><button :disabled="busy || loading || selected.history.current_page === 1" @click="openEvent(selected.id, selected.history.current_page - 1)">Назад</button><span>{{ selected.history.current_page }} / {{ selected.history.last_page }}</span><button :disabled="busy || loading || selected.history.current_page === selected.history.last_page" @click="openEvent(selected.id, selected.history.current_page + 1)">Далее</button></nav>
      </details>
      <form v-if="disputeMatch" class="panel" @submit.prevent="sendDispute"><h3>Оспорить: {{ disputeMatch.home_team.name }} — {{ disputeMatch.away_team.name }}</h3><fieldset :disabled="busy"><label>Причина<textarea v-model.trim="disputeReason" rows="3" required maxlength="2000"></textarea></label><p class="muted">Обращение увидит только администратор. Результат автоматически не меняется.</p><div class="actions"><button class="accent" type="submit">Отправить</button><button type="button" @click="disputeMatch = null">Отмена</button></div></fieldset></form>
      <AdminMatchEditor v-if="isAdmin && editMatch" :key="editMatch.id" :event-id="selected.id" :match="editMatch" @updated="adminUpdated" @close="editMatch = null" />
    </template>

    <template v-else-if="!gameId">
      <div v-if="!loading && !events.length" class="panel muted">Игр пока нет. Организатор может создать первую игру.</div>
      <article v-for="event in events" :key="event.id" class="panel event-card" :class="{ 'event-card--finished': event.status === 'finished' }"><div class="section-heading"><div><h3>{{ event.name }}</h3><p>{{ dateLabel(event.starts_at) }}</p><p class="muted">{{ event.team_count }} команд · {{ event.field_count }} полей · {{ statusName(event.status) }} · Полных кругов: {{ event.completed_rounds }}</p></div><div class="actions"><button :disabled="busy || loading" @click="openEvent(event.id)">Открыть</button><button v-if="isAdmin" class="danger" :disabled="busy || loading" @click="askDelete(event.id, event.name)">Удалить</button></div></div></article>
      <nav v-if="lastPage > 1" class="pagination" aria-label="Страницы игр"><button :disabled="loading || page === 1" @click="loadList(page - 1)">Назад</button><span>{{ page }} / {{ lastPage }}</span><button :disabled="loading || page === lastPage" @click="loadList(page + 1)">Далее</button></nav>
      <details v-if="legacy.length" class="panel"><summary>Предыдущие одиночные матчи</summary><article v-for="game in legacy" :key="game.id"><h4>{{ game.home_team.name }} — {{ game.away_team.name }}</h4><p>{{ dateLabel(game.starts_at) }} · {{ game.home_score ?? '—' }} : {{ game.away_score ?? '—' }}</p><button v-if="isAdmin" class="danger" :disabled="busy || loading" @click="askDelete(game.id, `${game.home_team.name} — ${game.away_team.name}`, true)">Удалить</button></article></details>
    </template>
  </section>
</template>

<style scoped>
.team-grid,.field-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:20px}.counts{gap:16px}.roster-card{padding:16px;background:#102017;border:1px solid #2b4034;border-radius:12px}.roster-card label:first-child{margin-top:0}textarea{display:block;width:100%;margin-top:8px;padding:12px;border:1px solid #425b4b;border-radius:8px;background:#0d1914;color:inherit;font:inherit;resize:vertical}.form-actions{margin-top:24px}.badge{display:inline-block;padding:6px 12px;border-radius:16px;background:#2b4034;color:#a6e8b9}.field-card{margin:8px 0 24px}.result-buttons{display:grid;gap:12px}.result-buttons button{white-space:normal;overflow-wrap:anywhere}summary{cursor:pointer;font-weight:650}details li{margin:10px 0}.match-list{list-style:none;padding:0}.match-list li{display:flex;justify-content:space-between;gap:20px;padding:10px 0;border-bottom:1px solid #2b4034}.event-info p:last-child{margin-bottom:0}th,td{white-space:normal}table{min-width:520px}@media(max-width:640px){.section-heading>.actions{width:100%}.section-heading>.actions button{flex:1}.counts{grid-template-columns:1fr 1fr}}
.standings-table{min-width:0;table-layout:fixed}.standings-table th,.standings-table td{overflow-wrap:anywhere}.standings-table th:first-child{width:40%}.standings-table th:not(:first-child),.standings-table td{text-align:center;width:12%;font-variant-numeric:tabular-nums}@media(max-width:640px){.standings-container{padding:4px}.standings-table th,.standings-table td{padding:12px 3px;font-size:13px}}
.event-card--finished{background:#121f18;border-color:#26372d;color:#a6b5ac}.event-card--finished h3{color:#a6b5ac}.event-card--finished .muted{color:#8e9e94}.event-card--finished button{color:#a6b5ac;border-color:#35493c}.event-card--finished button:hover:not(:disabled){background:#203127;border-color:#688773;color:#e8f3ed}
</style>

