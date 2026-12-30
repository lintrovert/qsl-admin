<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, state, baseAddress, prettyTime, type Row, useWork, notify } from './core'
import { CloudDownload, RefreshCw, RotateCcw, Copy, CheckCircle2, CircleAlert } from '@lucide/vue'
const details = ref<Row>(),
  savedPush = ref(false),
  consent = ref(false),
  hub = ref(''),
  pairKey = ref(''),
  pairing = ref(false),
  { run, busy, error } = useWork()
async function copyFingerprint() {
  const fp = details.value?.publisher_fingerprint
  if (!fp) return
  try {
    await navigator.clipboard.writeText(fp)
    notify('公钥指纹已复制')
  } catch {
    notify('请选中指纹后手动复制。', true)
  }
}
onMounted(() =>
  run(async () => {
    details.value = await api('updates')
    savedPush.value = !!details.value?.accept_push
    hub.value = details.value?.hub || ''
  })
)
function pair() {
  const key = pairKey.value
  pairKey.value = ''
  run(async () => {
    details.value = await api('updates', { task: 'pair', hub: hub.value, key })
    savedPush.value = !!details.value?.accept_push
    hub.value = details.value?.hub || ''
    pairing.value = false
    state.update = (await api('me')).update || ''
  }, '对接成功。')
}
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
    savedPush.value = !!details.value?.accept_push
    state.update = (await api('me')).update || ''
  }, '更新操作已提交。')
}
</script>
<template>
  <div v-if="details" class="desk-grid settings-content">
    <section class="panel pad stack">
      <div class="spread">
        <h2>73Desk</h2>
        <span class="pill approved">{{ details.display_version || details.version }}</span>
      </div>
      <p class="sub">NPCTeam 更新中心 · {{ details.domain }}</p>
      <div class="update-access">
        <div class="spread">
          <strong>服务器配置</strong>
          <span class="pill" :class="details.ready ? 'approved' : 'cancelled'">
            {{ state.demo ? '演示模式' : details.ready ? '本机已就绪' : '待配置' }}
          </span>
        </div>
        <div
          v-for="item in [
            { name: '发布公钥', ok: !!details.publisher_fingerprint, yes: '已载入', no: '未载入' },
            { name: '托管启动', ok: details.supervised, yes: '已启动', no: '未启动' },
            {
              name: '签名通知',
              ok: details.push_ready,
              yes: '已允许接收',
              no: savedPush ? '等待服务器配置' : '未启用'
            }
          ]"
          :key="item.name"
          class="spread"
        >
          <span>{{ item.name }}</span>
          <span class="update-status" :class="{ good: item.ok }">
            <CheckCircle2 v-if="item.ok" :size="15" />
            <CircleAlert v-else :size="15" />
            {{ item.ok ? item.yes : item.no }}
          </span>
        </div>
        <template v-if="details.publisher_fingerprint">
          <div class="spread">
            <small>内置公钥指纹 · SHA-256</small>
            <button class="text-btn" @click="copyFingerprint">
              <Copy :size="14" />
              复制指纹
            </button>
          </div>
          <code class="mono wrap-text">{{ details.publisher_fingerprint }}</code>
          <small>请与更新中心对应发行版的指纹核对。更换验签公钥需重新编译程序。</small>
        </template>
      </div>
      <div v-if="!details.ready && !state.demo" class="hint warn wrap-text">
        <p v-if="!details.publisher_fingerprint">当前程序没有有效的内置验签公钥，请核对发行版及程序来源。</p>
        <p v-if="!details.supervised">请通过 73Desk 基础程序启动托管进程。</p>
      </div>
      <div>
        <button class="btn dark" @click="action('check')" :disabled="!details.ready || busy">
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
    <div class="update-side">
      <section class="panel pad stack">
        <div class="spread">
          <h2>更新中心对接</h2>
          <span class="pill" :class="details.paired ? 'approved' : 'cancelled'">
            {{ details.paired ? '已对接' : '未对接' }}
          </span>
        </div>
        <template v-if="details.paired">
          <p class="sub wrap-text">
            {{ details.paired_channel === 'release' ? 'Release · 正式版' : 'Beta · 测试版' }} ·
            {{ prettyTime(details.paired_at) }}
            <template v-if="details.paired_site">
              <br />
              登记地址　{{ details.paired_site }}
            </template>
          </p>
          <p v-if="details.channel !== details.paired_channel" class="hint warn">
            对接只适用于上述通道。更换通道后，请在更新中心删除本站并重新建立对接。
          </p>
          <div v-if="!pairing">
            <button class="btn" :disabled="busy || state.demo" @click="pairing = true">重新对接</button>
          </div>
        </template>
        <p v-else class="sub">对接后可接收新版本通知。未对接时仍可手动检查和下载更新。</p>
        <form v-if="!details.paired || pairing" class="stack" @submit.prevent="pair">
          <label>
            更新中心地址
            <input v-model="hub" type="url" required autocomplete="off" spellcheck="false" />
          </label>
          <label>
            对接 Key
            <input
              v-model="pairKey"
              type="password"
              required
              autocomplete="off"
              maxlength="128"
              placeholder="npcpair_…"
            />
          </label>
          <div class="row wrap">
            <button class="btn primary" type="submit" :disabled="busy || state.demo || !pairKey">对接</button>
            <button v-if="pairing" class="text-btn" type="button" @click="((pairing = false), (pairKey = ''))">
              取消
            </button>
          </div>
          <small>
            Key 由更新中心管理员生成，30
            分钟内有效，只能使用一次。对接会设置更新通道并开启接收推送，不改变更新方式。
          </small>
        </form>
      </section>
      <section class="panel pad stack">
        <h2>更新偏好</h2>
        <label>
          更新通道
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
        <small>保存后生效。接收通知不会自动授权安装。更新将影响全站。</small>
      </section>
    </div>
  </div>
  <p class="error" v-if="error">{{ error }}</p>
</template>
<style scoped>
.update-access {
  display: grid;
  min-width: 0;
  gap: 11px;
  border: 1px solid var(--line, #dce5e2);
  padding: 16px;
  border-radius: 12px;
  font-size: 13px;
}
.update-access code {
  display: block;
  padding: 10px;
  font-size: 12px;
  background: #f3f6f5;
  border-radius: 7px;
  word-break: break-all;
  user-select: all;
}
.update-side {
  display: grid;
  align-content: start;
  min-width: 0;
  gap: 20px;
}
.update-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  color: #8b591f;
}
.update-status.good {
  color: #21654e;
}
</style>
