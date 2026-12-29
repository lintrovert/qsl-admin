<script setup lang="ts">
import { onMounted, ref, computed } from 'vue'
import { api, state as s, useWork, notify, type Row } from './core'
import { KeyRound, ShieldCheck, ScanLine, MessagesSquare, RefreshCw, Save, Trash2 } from '@lucide/vue'
const data = ref<Row>(),
  id = ref(''),
  form = ref<Row>({}),
  usage = ref<Row>(),
  filter = ref(''),
  { run, busy, error } = useWork()
const provider = computed<Row>(() => data.value?.providers.find((v: Row) => v.id === id.value) || {})
const activeUses = computed(() => [
  ...(data.value?.routes?.agent === id.value ? ['73 Copilot'] : []),
  ...(data.value?.routes?.scan === id.value ? ['AI 智能识卡'] : [])
])
const models = computed(() =>
  Object.entries(provider.value.models || {}).map(([key, val]) => ({ id: key, ...(val as Row) }) as Row)
)
const list = computed(() =>
  models.value.filter((m) => (m.name + ' ' + m.id).toLowerCase().includes(filter.value.toLowerCase()))
)
function select(k: string) {
  id.value = k
  usage.value = undefined
  filter.value = ''
  const p = provider.value
  form.value = {
    key: '',
    agent_model: p.agent_model,
    scan_model: p.scan_model,
    agent_enabled: data.value?.routes.agent === k,
    scan_enabled: data.value?.routes.scan === k,
    payg_confirmed: false,
    inherit: false
  }
}
onMounted(() =>
  run(async () => {
    data.value = await api('models')
    select(
      data.value!.routes.scan && data.value!.routes.scan !== 'custom'
        ? data.value!.routes.scan
        : data.value!.primary
    )
  })
)
async function act(task: string, role?: string) {
  if (task === 'clear' && !confirm('清除本站保存的该服务凭据，停用关联功能？')) return
  await run(async () => {
    const res = await api('models/' + id.value + '/' + task, { ...form.value, role, confirm: task === 'clear' })
    if (task === 'usage') {
      usage.value = res
      return
    }
    if (task === 'test') {
      notify('测试通过，未改动已保存配置。')
      return
    }
    data.value = res
    select(id.value)
    notify(task === 'sync' ? '模型目录已更新。' : '配置已更新。')
  })
}
const usageName: Row = { rolling: '5 小时', weekly: '本周', monthly: '本月' }
</script>
<template>
  <section v-if="data" class="models-layout">
    <aside class="provider-list panel">
      <h3>服务商</h3>
      <button
        v-for="p in data.providers"
        :key="p.id"
        :class="{ chosen: p.id === id }"
        @click="select(p.id)"
        :disabled="busy"
      >
        <span>
          <b>{{ p.name }}</b>
          <small>{{ p.has_key ? '凭据已保存' : '未配置' }}</small>
        </span>
        <span class="marks">
          <MessagesSquare v-if="data.routes.agent === p.id" :size="15" />
          <ScanLine v-if="data.routes.scan === p.id" :size="15" />
        </span>
      </button>
    </aside>
    <div class="stack">
      <section class="panel pad stack">
        <div class="spread">
          <h2>{{ provider.name }}</h2>
          <span class="pill" :class="provider.has_key ? 'approved' : 'cancelled'">
            {{ provider.has_key ? '密钥已保存' : '待配置' }}
          </span>
        </div>
        <small class="mono wrap-text">{{ provider.endpoint }}</small>
        <p v-if="provider.has_key && !s.demo" class="hint" :class="{ warn: !activeUses.length }">
          {{
            activeUses.length
              ? '当前已启用 ' + activeUses.join('、')
              : '密钥已保存，当前未启用任何用途。请勾选用途并保存配置。'
          }}
        </p>
        <p v-if="provider.plan === 'subscription'" class="hint">{{ provider.guidance }}</p>
        <label v-if="provider.plan === 'payg'" class="hint warn check">
          <input type="checkbox" v-model="form.payg_confirmed" />
          确认使用按量计费接口，测试和实际调用将单独产生费用
        </label>
        <label v-if="provider.legacy" class="check">
          <input type="checkbox" v-model="form.inherit" />
          将旧版密钥明确转入此订阅配置
        </label>
        <label>
          API Key
          <span class="input-icon">
            <KeyRound :size="16" />
            <input
              autocomplete="new-password"
              type="password"
              v-model="form.key"
              :disabled="s.demo || form.inherit"
              :placeholder="provider.has_key ? '已加密保存，留空保留当前密钥' : '填写所选服务的 API Key'"
            />
          </span>
        </label>
        <div class="row wrap" v-if="provider.can_query">
          <button class="btn small" @click="act('usage')" :disabled="busy || s.demo">查询订阅额度</button>
          <span v-if="usage">
            <span v-for="(v, k) in usage" :key="k" class="pill" :class="v.limited ? 'rejected' : 'approved'">
              {{ usageName[k] }} {{ v.used }}%
            </span>
          </span>
        </div>
        <section class="model-box" v-for="role in ['agent', 'scan']" :key="role">
          <label class="check">
            <input
              type="checkbox"
              v-model="form[role + '_enabled']"
              :disabled="role === 'scan' && data.custom"
            />
            用于 {{ role === 'agent' ? '73 Copilot' : 'AI 智能识卡' }}
          </label>
          <div class="row">
            <select :aria-label="role === 'agent' ? '对话模型' : '识卡模型'" v-model="form[role + '_model']">
              <option v-for="m in models.filter((x) => x[role])" :value="m.id" :key="m.id">{{ m.name }}</option>
            </select>
            <button class="btn" :disabled="busy || s.demo" @click="act('test', role)">
              {{ role === 'agent' ? '测试对话' : '测试识卡' }}
            </button>
          </div>
        </section>
        <p class="sub" v-if="data.custom">识卡由服务器环境配置管理。</p>
        <p class="sub">
          每种用途同时使用一家服务，启用后会替换原选择。测试仅发送固定短句或合成样卡，可能产生费用。
        </p>
        <div class="row wrap">
          <button class="btn primary" @click="act('save')" :disabled="busy || s.demo">
            <Save />
            保存配置
          </button>
          <button v-if="provider.has_key" class="btn danger" @click="act('clear')" :disabled="busy || s.demo">
            <Trash2 />
            清除密钥
          </button>
        </div>
        <p class="error" v-if="error">{{ error }}</p>
      </section>
      <section v-if="provider.can_sync" class="panel pad stack">
        <div class="spread">
          <h2>模型库 · {{ models.length }}</h2>
          <button class="btn small" @click="act('sync')" :disabled="busy || s.demo">
            <RefreshCw />
            同步模型库
          </button>
        </div>
        <input v-model.trim="filter" type="search" placeholder="搜索模型名称或 ID" />
        <div class="mini-list catalog">
          <div v-for="m in list" :key="m.id">
            <div>
              <b>{{ m.name }}</b>
              <small class="mono">{{ m.id }}</small>
            </div>
            <div class="row wrap">
              <button v-if="m.agent" class="text-btn" @click="form.agent_model = m.id">选作对话</button>
              <button v-if="m.scan" class="text-btn" @click="form.scan_model = m.id">选作识卡</button>
              <small v-if="!m.agent && !m.scan">只读</small>
            </div>
          </div>
        </div>
      </section>
    </div>
  </section>
  <p v-else-if="error" class="error">{{ error }}</p>
</template>
