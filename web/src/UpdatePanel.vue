<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, state, baseAddress, prettyTime, type Row, useWork } from './core'
import { CloudDownload, RefreshCw, RotateCcw } from '@lucide/vue'
const details = ref<Row>(),
  consent = ref(false),
  { run, busy, error } = useWork()
onMounted(() =>
  run(async () => {
    details.value = await api('updates')
  })
)
function action(task: string) {
  const d = details.value!
  if (['upgrade', 'revert'].includes(task) && !confirm('请确认已备份。切换版本时站点将短暂重启，确定继续？'))
    return
  run(async () => {
    details.value = await api('updates', {
      task,
      channel: d.channel,
      policy: d.policy,
      accept_push: d.accept_push,
      consent: consent.value,
      sha256: d.latest?.sha256,
      confirm: ['upgrade', 'revert'].includes(task)
    })
    consent.value = false
    state.update = (await api('me')).update || ''
  }, '更新操作已提交。')
}
</script>
<template>
  <div v-if="details" class="desk-grid settings-content">
    <section class="panel pad stack">
      <div class="spread">
        <h2>73Desk</h2>
        <span class="pill approved">{{ details.version }}</span>
      </div>
      <p class="sub">NPCTeam 更新中心 · {{ details.domain }}</p>
      <div v-if="!details.ready" class="hint warn">
        未开启更新。请在服务器通过 QSL_ADMIN_HOTA_PUBLIC_KEY 显式指定 73Desk 的 RSA
        发布公钥绝对路径，再重启程序。
      </div>
      <div>
        <button class="btn dark" @click="action('check')" :disabled="!details.ready || busy">
          <RefreshCw />
          检查更新
        </button>
      </div>
      <p v-if="details.message" class="hint">{{ details.message }}</p>
      <section v-if="details.latest" class="stack qso-block">
        <h2>{{ details.latest.version }} · {{ details.latest.channel }}</h2>
        <small>
          {{ prettyTime(details.latest.published) }} · {{ (details.latest.bytes / 1048576).toFixed(1) }} MiB
        </small>
        <p class="pre">{{ details.latest.notes }}</p>
        <small class="mono wrap-text">SHA-256　{{ details.latest.sha256 }}</small>
        <div class="row wrap" v-if="details.ready && details.available && !details.queue">
          <button class="btn primary" :disabled="busy" @click="action('upgrade')">
            <CloudDownload />
            {{ details.downloaded === details.latest.sha256 ? '确认升级' : '一键下载并升级' }}
          </button>
          <button class="btn" :disabled="busy" @click="action('download')">仅下载</button>
          <button class="btn" @click="action('later')">稍后提醒</button>
          <button class="text-btn" @click="action('skip')">跳过</button>
        </div>
      </section>
      <button v-if="details.queue" class="btn" @click="action('cancel')">取消待执行任务</button>
      <div v-if="details.result?.message">
        <h3>最近切换</h3>
        <p class="sub">{{ details.result.message }}</p>
        <p class="pre">{{ details.result.notes }}</p>
      </div>
      <button v-if="details.can_revert && details.ready" class="btn" @click="action('revert')">
        <RotateCcw />
        回退到上一程序版本
      </button>
    </section>
    <section class="panel pad stack">
      <h2>更新偏好</h2>
      <label>
        通道
        <select v-model="details.channel">
          <option value="release">Release · 正式版</option>
          <option value="beta">Beta · 测试版</option>
        </select>
      </label>
      <label>
        方式
        <select v-model="details.policy">
          <option value="manual">仅手动检查</option>
          <option value="notify">每 6 小时检查并提醒</option>
          <option value="auto">自动下载并升级</option>
        </select>
      </label>
      <label class="check">
        <input v-model="details.accept_push" type="checkbox" />
        接收签名更新日志推送
      </label>
      <p v-if="details.accept_push" class="hint wrap-text">{{ baseAddress() }}api/hota/push</p>
      <label v-if="details.policy === 'auto'" class="check">
        <input v-model="consent" type="checkbox" />
        授权自动安装所选通道的已签名版本
      </label>
      <button
        class="btn primary"
        :disabled="busy || state.demo || (details.policy === 'auto' && !consent)"
        @click="action('settings')"
      >
        保存更新偏好
      </button>
      <small>接收通知不会自动授权安装。更新将影响全站。</small>
    </section>
  </div>
  <p class="error" v-if="error">{{ error }}</p>
</template>
