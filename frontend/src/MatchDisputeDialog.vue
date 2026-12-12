<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from './api'

const props = defineProps({ eventId: { type: Number, required: true }, match: { type: Object, required: true } })
const emit = defineEmits(['sent', 'close'])
const dialog = ref(null), reason = ref(''), busy = ref(false), error = ref('')
let previousFocus, previousOverflow
function closeDialog() { if (!busy.value) emit('close') }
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
async function send() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    await api(`/api/events/${props.eventId}/matches/${props.match.id}/disputes`, { method: 'POST', body: { reason: reason.value } })
    emit('sent')
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
</script>

<template>
  <Teleport to="body">
    <dialog ref="dialog" class="dispute-dialog" aria-labelledby="dispute-title" aria-describedby="dispute-description" @cancel.prevent="closeDialog" @click.self="closeDialog">
      <form class="panel dispute-content" @submit.prevent="send">
        <div class="section-heading"><h3 id="dispute-title">Оспорить: {{ match.home_team.name }} — {{ match.away_team.name }}</h3><button type="button" :disabled="busy" aria-label="Закрыть оспаривание" @click="closeDialog">✕</button></div>
        <p id="dispute-description" class="muted">Обращение увидит только администратор. Результат автоматически не меняется.</p>
        <p v-if="error" role="alert" class="error">{{ error }}</p>
        <fieldset :disabled="busy">
          <label>Причина<textarea v-model.trim="reason" autofocus rows="4" required maxlength="2000"></textarea></label>
          <div class="actions"><button class="accent" type="submit">{{ busy ? 'Отправляем…' : 'Отправить' }}</button><button type="button" @click="closeDialog">Отмена</button></div>
        </fieldset>
      </form>
    </dialog>
  </Teleport>
</template>

<style scoped>
.dispute-dialog{width:calc(100% - 32px);max-width:620px;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);margin:auto;padding:0;border:1px solid #425b4b;border-radius:16px;background:#17271f;color:#e8f3ed;overflow:auto;overscroll-behavior:contain}
.dispute-dialog::backdrop{background:rgb(0 0 0 / 70%)}
.dispute-content{margin:0;border:0;border-radius:0;overflow-wrap:anywhere}
.section-heading{align-items:flex-start;flex-wrap:nowrap}.section-heading h3{margin:0;flex:1;min-width:0}.section-heading button{flex-shrink:0;padding:8px 12px}
textarea{display:block;width:100%;margin-top:8px;padding:12px;border:1px solid #425b4b;border-radius:8px;background:#0d1914;color:inherit;font:inherit;resize:vertical}
@media(max-width:480px){.dispute-content{padding:18px}}
</style>
