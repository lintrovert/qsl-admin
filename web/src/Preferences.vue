<script setup lang="ts">
import { onMounted, ref, reactive, computed, watch } from 'vue'
import {
  Globe2,
  Cpu,
  Database,
  CloudDownload,
  Mail,
  ShieldCheck,
  Copy,
  Smartphone,
  ExternalLink,
  LockKeyhole,
  Link,
  Save,
  Share
} from '@lucide/vue'
import QRCode from 'qrcode'
import {
  state as s,
  useWork,
  go,
  api,
  siteRoot,
  baseAddress,
  notify,
  prettyTime,
  type Row,
  open,
  standalone
} from './core'
import Storage from './Storage.vue'
import ModelPrefs from './ModelPrefs.vue'
import UpdatePanel from './UpdatePanel.vue'
import Connections from './Connections.vue'
const props = defineProps<{ install?: boolean }>()
const menu = [
  ['settings', '站点与 HTTPS', Globe2],
  ['models', 'AI 模型', Cpu],
  ['mail', '邮件与地址', Mail],
  ['database', '数据库', Database],
  ['updates', '系统更新', CloudDownload]
] as any[]
const current = ref<Row>(),
  { busy, run, error } = useWork(),
  code = ref('')
const d = reactive<Row>({ scheme: 'http', address: '', mode: 'upload', port: 443, confirm: false })
const cert = ref<File>(),
  priv = ref<File>()
function readURL(url: string) {
  d.scheme = url ? url.split(':')[0] : location.protocol.slice(0, -1)
  d.address = url.replace(/^https?:\/\//, '').replace(/\/$/, '')
}
const installUrl = computed(() => baseAddress())
const local = computed(() => ['localhost', '127.0.0.1', '[::1]'].includes(new URL(installUrl.value).hostname))
async function qr() {
  code.value = local.value
    ? ''
    : await QRCode.toDataURL(installUrl.value, { width: 240, margin: 2, color: { dark: '#122e36' } })
}
async function load() {
  current.value = await api('site')
  s.url = current.value!.url
  readURL(s.url)
  await qr()
}
onMounted(() => {
  if (props.install) qr()
  else if (s.page === 'settings') run(load)
})
function save() {
  run(async () => {
    await api('site', { scheme: d.scheme, address: d.address })
    await load()
  }, '站点地址已保存。')
}
function tls(disable = false) {
  if (disable && !confirm('关闭后会恢复原来的访问地址，使用内置 HTTPS 的连接可能中断。确认关闭？')) return
  run(
    async () => {
      const body: Row = disable
        ? { action: 'disable', confirm: true }
        : { mode: d.mode, port: d.port, email: d.email, confirm: d.confirm }
      if (!disable && d.mode === 'upload') {
        if (!cert.value || !priv.value || cert.value.size > 131072 || priv.value.size > 131072)
          throw new Error('请选择完整的 PEM 证书链和密钥，单个文件不超过 128 KB。')
        body.chain = await cert.value.text()
        body.key = await priv.value.text()
      }
      await api('site/tls', body)
      cert.value = priv.value = undefined
      d.confirm = false
      await load()
    },
    disable ? '内置 SSL 已关闭。' : '内置 SSL 已启用。'
  )
}
async function copy() {
  try {
    await navigator.clipboard.writeText(installUrl.value)
    notify('已复制安装地址。')
  } catch {
    notify('请长按下方地址复制。')
  }
}
</script>
<template>
  <template v-if="install">
    <div class="stack install-panel">
      <div class="stat-ico teal"><Smartphone /></div>
      <h2>把 73Desk 放到手机主屏幕</h2>
      <img v-if="code" :src="code" class="qr" alt="安装地址二维码" />
      <p class="hint warn" v-if="local">
        当前地址仅限本机。请先在后台设置手机可访问的站点地址，或使用手机打开已配置的域名。
      </p>
      <p class="mono wrap-text">{{ installUrl }}</p>
      <div v-if="!local" class="row wrap">
        <a class="btn" :href="installUrl">
          <ExternalLink />
          打开站点
        </a>
        <button class="btn" @click="copy">
          <Copy />
          复制地址
        </button>
      </div>
      <ol>
        <li>在 iPhone 或 iPad 的 Safari 打开站点。</li>
        <li>
          点共享图标
          <Share :size="16" />
          ，找到「添加到主屏幕」。
        </li>
        <li>如有「作为网页 App 打开」选项请开启，再轻点「添加」。</li>
      </ol>
      <small>从图标启动后仍需网络连接，首次打开可能需要重新登录。</small>
    </div>
  </template>
  <template v-else>
    <div class="page-head">
      <div>
        <h1>系统设置</h1>
        <p class="sub">管理此站点的访问方式、外部服务和运行版本</p>
      </div>
    </div>
    <div class="setting-tabs">
      <button v-for="[id, label, icon] in menu" :key="id" :class="{ on: s.page === id }" @click="go(id)">
        <component :is="icon" :size="17" />
        {{ label }}
      </button>
    </div>
    <template v-if="s.page === 'settings' && current">
      <div class="desk-grid settings-content">
        <div class="stack">
          <form class="panel pad stack" @submit.prevent="save">
            <div class="spread">
              <h2>站点地址</h2>
              <button type="button" class="text-btn" :disabled="current.locked" @click="readURL(siteRoot())">
                <Link :size="15" />
                使用当前地址
              </button>
            </div>
            <label>
              IP 或域名
              <div class="url-pair">
                <select v-model="d.scheme" aria-label="访问协议" :disabled="current.locked">
                  <option value="http">http://</option>
                  <option value="https">https://</option>
                </select>
                <input
                  v-model.trim="d.address"
                  placeholder="radio.example.org:8093/desk"
                  :disabled="current.locked"
                />
              </div>
            </label>
            <p class="sub" v-if="current.locked">
              <LockKeyhole :size="14" />
              内置 SSL 已锁定协议与地址，请先关闭内置 SSL。
            </p>
            <p class="sub" v-else>
              留空才跟随浏览器的访问地址。已有 Nginx 或其他 HTTPS 代理时，选择 https:// 即可，证书由代理管理。
            </p>
            <div>
              <button class="btn primary" :disabled="busy || current.locked">
                <Save />
                保存地址
              </button>
            </div>
          </form>
          <form class="panel pad stack" @submit.prevent="tls(false)">
            <div class="spread">
              <h2>内置 SSL</h2>
              <span :class="['pill', current.active ? 'approved' : 'cancelled']">
                {{ current.active ? '已启用' : current.busy ? '正在申请' : '未启用' }}
              </span>
            </div>
            <div v-if="current.issue" class="hint warn">{{ current.issue }}</div>
            <template v-if="current.configured || current.active">
              <div v-if="current.expires" class="hint">证书到期时间　{{ prettyTime(current.expires) }}</div>
              <button
                class="btn danger"
                type="button"
                :disabled="busy || current.busy || s.demo"
                @click="tls(true)"
              >
                关闭内置 SSL
              </button>
            </template>
            <template v-else>
              <div class="switch wide">
                <button type="button" :class="{ on: d.mode === 'upload' }" @click="d.mode = 'upload'">
                  上传证书
                </button>
                <button type="button" :class="{ on: d.mode === 'auto' }" @click="d.mode = 'auto'">
                  自动申请与续期
                </button>
              </div>
              <template v-if="d.mode === 'upload'">
                <div class="fields">
                  <label>
                    PEM 证书完整链
                    <input
                      type="file"
                      accept=".pem,.crt,.cer"
                      @change="cert = ($event.target as HTMLInputElement).files?.[0]"
                    />
                  </label>
                  <label>
                    PEM 私钥
                    <input
                      type="file"
                      accept=".pem,.key"
                      @change="priv = ($event.target as HTMLInputElement).files?.[0]"
                    />
                  </label>
                </div>
                <label>
                  HTTPS 端口
                  <input type="number" min="1" max="65535" v-model.number="d.port" />
                </label>
              </template>
              <template v-else>
                <div class="hint">
                  使用 Let's Encrypt 免费证书。域名需公开解析到本机，80 与 443
                  端口须可访问且未占用。保持服务在线以便自动续期。
                </div>
                <label>
                  联系邮箱
                  <input type="email" v-model.trim="d.email" placeholder="选填" />
                </label>
              </template>
              <label class="check">
                <input type="checkbox" v-model="d.confirm" />
                确认开启内置 SSL{{ d.mode === 'auto' ? '并接受证书机构服务条款' : '' }}
              </label>
              <div class="row wrap">
                <button class="btn" :disabled="busy || s.demo || !current.stored || !d.confirm">
                  <ShieldCheck />
                  {{ busy ? '正在校验…' : '启用内置 SSL' }}
                </button>
                <small v-if="!current.stored">请先保存站点地址</small>
              </div>
            </template>
          </form>
        </div>
        <div class="stack">
          <article class="panel pad stack">
            <h2>手机安装地址</h2>
            <img v-if="code" class="qr" :src="code" alt="手机安装二维码" />
            <p v-else class="hint warn">回环地址无法在其他设备打开。</p>
            <p class="mono wrap-text">{{ installUrl }}</p>
            <button class="btn" @click="open('install')">
              <Smartphone />
              添加到主屏幕
            </button>
          </article>
        </div>
      </div>
    </template>
    <ModelPrefs v-if="s.page === 'models'" />
    <section v-if="s.page === 'database'" class="panel pad form-panel"><Storage /></section>
    <Connections v-if="s.page === 'mail'" />
    <UpdatePanel v-if="s.page === 'updates'" />
    <p class="error" v-if="error">{{ error }}</p>
  </template>
</template>
