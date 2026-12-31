<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, state, prettyTime, type Row, useWork } from './core'
import { CloudDownload, RefreshCw, RotateCcw } from '@lucide/vue'
const details = ref<Row>(),
  accepted = ref(true),
  consent = ref(false),
  { run, busy, error } = useWork()
onMounted(() =>
  run(async () => {
    details.value = await api('updates')
    accepted.value = !!details.value?.accept_updates
  })
)
function action(task: string) {
  const d = details.value!
  if (['upgrade', 'revert'].includes(task) && !confirm('请确认已备份。切换版本时站点将短暂重启，确定继续？'))
    return
  run(
    async () => {
      details.value = await api('updates', {
        task,
        channel: d.channel,
        policy: d.policy,
        accept_updates: d.accept_updates,
        consent: consent.value,
        sha256: d.latest?.sha256,
        confirm: ['upgrade', 'revert'].includes(task)
      })
      consent.value = false
      accepted.value = !!details.value?.accept_updates
      state.update = (await api('me')).update || ''
    },
    task === 'settings' ? '更新设置已保存。' : '操作完成。'
  )
}
</script>
<template>
  <div v-if="details" class="desk-grid settings-content">
    <section class="panel pad stack">
      <div class="spread">
        <h2>73Desk</h2>
        <span class="pill approved">{{ details.display_version || details.version }}</span>
      </div>
      <p v-if="!details.ready && !state.demo" class="hint warn">
        在线更新没有启用，请用 73Desk 主程序启动后重试。
      </p>
      <p v-else-if="!accepted" class="hint">已关闭更新。需要更新时，请先开启「接受更新」并保存。</p>
      <div>
        <button class="btn dark" @click="action('check')" :disabled="!details.ready || !accepted || busy">
          <RefreshCw />
          检查更新
        </button>
      </div>
      <p v-if="details.message" class="hint">{{ details.message }}</p>
      <section v-if="details.latest" class="stack qso-block">
        <h2>V.{{ details.latest.version }}</h2>
        <small>
          {{ prettyTime(details.latest.published) }} · {{ (details.latest.bytes / 1048576).toFixed(1) }} MiB
        </small>
        <p class="pre">{{ details.latest.notes }}</p>
        <div class="row wrap" v-if="details.ready && accepted && details.available && !details.queue">
          <button class="btn primary" :disabled="busy" @click="action('upgrade')">
            <CloudDownload />
            {{ details.downloaded === details.latest.sha256 ? '安装更新' : '下载并安装' }}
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
      <h2>更新设置</h2>
      <label class="check">
        <input v-model="details.accept_updates" type="checkbox" />
        接受更新
      </label>
      <label>
        更新方式
        <select v-model="details.policy" :disabled="!details.accept_updates">
          <option value="manual">手动更新</option>
          <option value="notify">有新版本时提醒我</option>
          <option value="auto">自动更新</option>
        </select>
      </label>
      <label>
        更新通道
        <select v-model="details.channel" :disabled="!details.accept_updates">
          <option value="release">正式版</option>
          <option value="beta">测试版</option>
        </select>
      </label>
      <label v-if="details.accept_updates && details.policy === 'auto'" class="check">
        <input v-model="consent" type="checkbox" />
        同意自动下载并安装新版本，安装时站点会短暂重启
      </label>
      <button
        class="btn primary"
        :disabled="busy || state.demo || (details.accept_updates && details.policy === 'auto' && !consent)"
        @click="action('settings')"
      >
        保存设置
      </button>
      <small>关闭「接受更新」后，不再检查、提醒或安装新版本。</small>
    </section>
  </div>
  <p class="error" v-if="error">{{ error }}</p>
</template>
