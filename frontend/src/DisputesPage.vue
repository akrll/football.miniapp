<script setup>
import { onMounted, reactive, ref } from 'vue'
import { api } from './api'
const records = ref([]), page = ref(1), lastPage = ref(1), total = ref(0), busy = ref(false), error = ref('')
const resolutions = reactive({})
async function load(target = page.value) {
  busy.value = true; error.value = ''
  try { const data = await api(`/api/admin/disputes?page=${target}`); records.value = data.data; page.value = data.current_page; lastPage.value = data.last_page; total.value = data.total }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
async function review(record, status) {
  busy.value = true; error.value = ''
  try { await api(`/api/admin/disputes/${record.id}`, { method: 'PATCH', body: { status, resolution: resolutions[record.id] || null } }); await load() }
  catch (e) { error.value = e.message } finally { busy.value = false }
}
onMounted(() => load())
</script>
<template>
  <section aria-labelledby="disputes-title"><div class="section-heading"><h2 id="disputes-title">Оспаривания результатов · {{ total }}</h2><button :disabled="busy" @click="load()">Обновить</button></div><p class="muted">Этот блок и обращения доступны только администраторам.</p><p v-if="error" class="error" role="alert">{{ error }}</p><p v-if="!records.length && !busy" class="panel muted">Обращений пока нет.</p>
    <article v-for="record in records" :key="record.id" class="panel"><h3>{{ record.home_name }} — {{ record.away_name }}</h3><p>{{ record.event_name }} · Круг {{ record.round_no }} · {{ record.status === 'open' ? 'Новое' : record.status === 'resolved' ? 'Рассмотрено' : 'Отклонено' }}</p><p>Отправил: {{ record.reporter_name }} · {{ record.created_at }} UTC</p><p class="dispute-reason">{{ record.reason }}</p><p>Результат сохранил: {{ record.saved_by_name || 'Не указан (старая запись)' }}</p><p><a v-if="!record.event_deleted_at" class="button-link" :href="`/games/${record.event_id}/`">Открыть игру и исправить матч</a><span v-else class="muted">Игра удалена</span></p>
      <template v-if="record.status === 'open'"><label>Решение / комментарий<textarea v-model="resolutions[record.id]" rows="3" maxlength="2000"></textarea></label><div class="actions"><button class="accent" :disabled="busy" @click="review(record, 'resolved')">Рассмотрено</button><button :disabled="busy" @click="review(record, 'dismissed')">Отклонить</button></div></template><p v-else>Рассмотрел: {{ record.reviewed_by_name }}. {{ record.resolution }}</p>
    </article><nav v-if="lastPage > 1" class="pagination" aria-label="Страницы оспариваний"><button :disabled="busy || page === 1" @click="load(page - 1)">Назад</button><span>{{ page }} / {{ lastPage }}</span><button :disabled="busy || page === lastPage" @click="load(page + 1)">Далее</button></nav>
  </section>
</template>
<style scoped>textarea{display:block;width:100%;margin-top:8px;padding:12px;border:1px solid #425b4b;border-radius:8px;background:#0d1914;color:inherit;font:inherit;resize:vertical}.dispute-reason{white-space:pre-wrap;overflow-wrap:anywhere}</style>
