<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Database, ShieldCheck, ArrowRight } from '@lucide/vue'
import { api, useWork, state, session, type Row, notify } from './core'
const props = defineProps<{ initial?: boolean }>(),
  emit = defineEmits(['done'])
const current = ref<Row>(),
  preview = ref<Row>(),
  agreed = ref(false),
  password = ref(''),
  { busy, run } = useWork()
const cfg = reactive({
  driver: 'sqlite',
  host: '127.0.0.1',
  port: 3306,
  database: 'desk73',
  username: '',
  password: '',
  tls: true
})
const names: Row = { sqlite: 'SQLite', mysql: 'MySQL', postgres: 'PostgreSQL' }
const summary = (m: Row) => (m?.driver === 'sqlite' ? m.file : m?.host + ':' + m?.port + '/' + m?.database)
onMounted(() => {
  if (!state.demo)
    run(async () => {
      current.value = await api('database')
      if (current.value) cfg.driver = current.value.current.driver
    })
})
function change() {
  preview.value = undefined
  agreed.value = false
  password.value = ''
}
async function check() {
  await run(async () => {
    preview.value = await api('database/test', cfg)
    agreed.value = false
    notify('连接预检通过，尚未写入目标库。')
  })
}
async function save() {
  await run(async () => {
    if (!preview.value) return
    const result = await api('database/switch', {
      ticket: preview.value.ticket,
      current_password: password.value,
      confirm: agreed.value
    })
    current.value = result
    change()
    cfg.password = ''
    notify('已核对并启用新数据库。')
    await session()
    emit('done')
  })
}
function selectDriver() {
  cfg.port = cfg.driver === 'mysql' ? 3306 : 5432
  change()
}
</script>
<template>
  <div class="stack">
    <div>
      <h2>数据库</h2>
      <p class="sub">SQLite 可直接使用。切换至独立空库时，会保留原库。</p>
    </div>
    <p v-if="state.demo" class="hint">演示使用临时 SQLite，禁止连接其他数据库。</p>
    <template v-else>
      <div v-if="current" class="hint">
        <Database :size="16" />
        当前 {{ names[current.current.driver] }} · {{ summary(current.current) }}
        <br />
        台站 {{ current.counts.stations }}　台账 {{ current.counts.cards }}　个人用户
        {{ current.counts.members }}
      </div>
      <form class="stack" @input="change" @submit.prevent="check">
        <label>
          目标数据库
          <select v-model="cfg.driver" @change="selectDriver">
            <option v-for="(name, id) in names" :key="id" :value="id">{{ name }}</option>
          </select>
        </label>
        <template v-if="cfg.driver !== 'sqlite'">
          <div class="fields">
            <label>
              数据库主机
              <input v-model.trim="cfg.host" required />
            </label>
            <label>
              端口
              <input v-model.number="cfg.port" type="number" required min="1" max="65535" />
            </label>
            <label>
              数据库名
              <input v-model.trim="cfg.database" required />
            </label>
            <label>
              账号
              <input v-model.trim="cfg.username" autocomplete="off" required />
            </label>
          </div>
          <label>
            数据库密码
            <input type="password" required autocomplete="new-password" v-model="cfg.password" />
          </label>
          <label class="check">
            <input type="checkbox" v-model="cfg.tls" />
            使用 TLS 并验证服务器证书
          </label>
        </template>
        <p v-else class="sub">使用本地独立文件，无需数据库服务。</p>
        <button
          v-if="cfg.driver !== 'sqlite' || current?.current.driver !== 'sqlite'"
          class="btn"
          :disabled="busy"
        >
          <ShieldCheck />
          测试连接与迁移预检
        </button>
        <button v-else-if="initial" type="button" class="btn" @click="emit('done')">继续使用 SQLite</button>
      </form>
      <form v-if="preview" class="stack" @submit.prevent="save">
        <div class="hint warn">
          将迁移至 {{ names[preview.target.driver] }} ·
          {{ summary(preview.target) }}。迁移期间暂停写入，请先做好备份。凭据加密保存到数据目录。
        </div>
        <label v-if="!initial">
          当前管理员密码
          <input type="password" v-model="password" required autocomplete="current-password" />
        </label>
        <label class="check">
          <input v-model="agreed" type="checkbox" required />
          确认迁移数据并启用新的数据库
        </label>
        <button class="btn primary" :disabled="!agreed || busy">
          迁移并切换
          <ArrowRight />
        </button>
      </form>
    </template>
  </div>
</template>
