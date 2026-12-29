<script setup lang="ts">
import { onMounted, nextTick, ref } from 'vue'
import { api, go, admin, useWork, type Row } from './core'
import {
  Send,
  Trash2,
  MessagesSquare,
  Languages,
  RadioTower,
  Mail,
  ArrowUpRight,
  AudioLines
} from '@lucide/vue'
const model = ref<Row>({}),
  chat = ref<Row[]>([]),
  q = ref(''),
  bottom = ref<HTMLElement>(),
  input = ref<HTMLTextAreaElement>(),
  { run, busy, error } = useWork()
const prompts = [
  { icon: Languages, name: '翻译卡面', text: '帮我翻译这段 QSL 卡片留言。' },
  { icon: RadioTower, name: '核对报告', text: '如何从本方视角填写 FT8 信号报告？' },
  { icon: Mail, name: '起草回信', text: '用英语写一段简短的回卡致谢，语气自然。' }
]
onMounted(() =>
  run(async () => {
    model.value = (await api('ai/status')).agent
  })
)
function send() {
  if (!q.value.trim()) return
  run(async () => {
    const question = q.value.trim(),
      revision = model.value.revision
    const latest = (await api('ai/status')).agent
    if (latest.revision !== revision) {
      chat.value = []
      model.value = latest
      throw new Error('服务已切换，已清空历史，请重新核对。')
    }
    const answer = await api('agent', { question, history: chat.value.slice(-4), revision })
    chat.value.push({ question, answer })
    q.value = ''
    await nextTick()
    bottom.value?.scrollIntoView({ behavior: 'smooth' })
  })
}
function choose(text: string) {
  q.value = text
  input.value?.focus()
}
</script>
<template>
  <div class="page-head">
    <div>
      <h1>73 Copilot</h1>
      <p class="sub">{{ model.label || '尚未启用对话服务' }} {{ model.model ? '· ' + model.model : '' }}</p>
    </div>
    <button class="btn" :disabled="busy" @click="chat = []">
      <Trash2 />
      清空对话
    </button>
  </div>
  <article class="panel chat">
    <div v-if="!chat.length" class="chat-empty">
      <div class="chat-mark"><AudioLines :size="35" /></div>
      <h2>需要一起核对卡片吗？</h2>
      <p>翻译留言、核对报告，或为下一次通联准备回信。</p>
      <div class="row wrap" v-if="model.id">
        <button class="btn" v-for="p in prompts" :key="p.name" @click="choose(p.text)">
          <component :is="p.icon" />
          {{ p.name }}
        </button>
      </div>
      <button v-else-if="admin" class="btn dark" @click="go('models')">
        配置对话模型
        <ArrowUpRight />
      </button>
    </div>
    <div class="messages" v-else>
      <template v-for="(entry, i) in chat" :key="i">
        <p class="bubble sent-by-me">{{ entry.question }}</p>
        <div class="bubble answer">
          <b>73 Copilot</b>
          <p class="pre">{{ entry.answer }}</p>
        </div>
      </template>
      <div ref="bottom"></div>
    </div>
    <div class="compose">
      <div v-if="busy" class="sub">正在处理…</div>
      <div v-if="error" class="error">{{ error }}</div>
      <form @submit.prevent="send">
        <textarea
          ref="input"
          v-model="q"
          rows="3"
          maxlength="3500"
          :disabled="!model.id || busy"
          placeholder="输入问题，按 Ctrl + Enter 发送"
          @keydown.ctrl.enter.prevent="send"
        />
        <button class="btn primary" :disabled="busy || !model.id || !q.trim()">
          <Send />
          发送
        </button>
      </form>
      <small>发送当前问题和最近 4 轮对话。请勿填写密钥、执照或私人收件资料。离开本页会清空对话。</small>
    </div>
  </article>
</template>
