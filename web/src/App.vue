<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, defineAsyncComponent } from 'vue'
import { NConfigProvider, NDrawer, NDrawerContent, NDialogProvider, zhCN, dateZhCN } from 'naive-ui'
import {
  PanelsTopLeft,
  Inbox,
  ScanLine,
  RadioTower,
  ClipboardCheck,
  Printer,
  MessagesSquare,
  BookOpen,
  UsersRound,
  Settings,
  LogOut,
  Search,
  Menu,
  Bell,
  ChevronRight,
  X,
  LockKeyhole,
  MailPlus,
  UserRound,
  BookUser,
  Smartphone,
  ArrowUpRight,
  CheckCircle2,
  AlertCircle
} from '@lucide/vue'
import {
  state as s,
  session,
  go,
  open,
  close,
  logout,
  routeFromHash,
  staff,
  admin,
  roles,
  api,
  notify,
  report,
  standalone
} from './core'
import Brand from './Brand.vue'
import Auth from './Auth.vue'
import Overview from './Overview.vue'
import Ledger from './Ledger.vue'
import Entry from './Entry.vue'
import Print from './Print.vue'
import Preferences from './Preferences.vue'
import People from './People.vue'
import { useDialog } from 'naive-ui'
const Scan = defineAsyncComponent(() => import('./Scan.vue'))
const Directory = defineAsyncComponent(() => import('./Directory.vue'))
const Assistant = defineAsyncComponent(() => import('./Assistant.vue'))
const authReady = ref(false),
  fatal = ref(''),
  clock = ref(new Date()),
  search = ref<HTMLInputElement>(),
  userMenu = ref(false)
type MenuEntry = [string, string, any]
const groups = computed<{ label: string; items: MenuEntry[] }[]>(() => {
  const shared: MenuEntry = ['reference', '呼号与卡局', BookOpen]
  if (!staff.value)
    return [
      {
        label: '个人空间',
        items: [
          ['mine', '我的 QSL', Inbox],
          ['apply', '申请卡片', MailPlus],
          ['profile', '个人设置', UserRound],
          shared
        ]
      }
    ]
  const menus: { label: string; items: MenuEntry[] }[] = [
    {
      label: '工作空间',
      items: [
        ['home', '工作台', PanelsTopLeft],
        ['cards', '收发卡台账', Inbox],
        ['scan', 'AI 智能识卡', ScanLine],
        ['requests', '申请审核', ClipboardCheck],
        ['labels', '标签打印', Printer]
      ]
    },
    {
      label: '电台工具',
      items: [['stations', '托管台站', RadioTower], ['agent', '73 Copilot', MessagesSquare], shared]
    }
  ]
  if (admin.value)
    menus.push({
      label: '系统管理',
      items: [
        ['accounts', '账号管理', UsersRound],
        ['settings', '系统设置', Settings]
      ]
    })
  return menus
})
const settings = ['settings', 'models', 'mail', 'database', 'updates']
const current = computed(() => (settings.includes(s.page) ? 'settings' : s.page))
const pageName = computed(
  () => groups.value.flatMap((g) => g.items).find((x) => x[0] === current.value)?.[1] || '工作台'
)
const theme = {
  common: {
    primaryColor: '#ca4e21',
    primaryColorHover: '#af3f17',
    primaryColorPressed: '#943210',
    borderRadius: '9px',
    textColor1: '#172f35',
    fontFamily: 'Inter Variable, Microsoft YaHei, sans-serif'
  }
}
const drawerNames: Record<string, string> = {
  card: '卡片详情',
  new: '登记卡片',
  station: '托管台站',
  reserve: '预打印标签',
  batch: '标签批次',
  review: '审核申请',
  license: '执照审核',
  account: '新增工作人员',
  password: '修改密码',
  install: '添加到主屏幕',
  assist: '协助找回账号'
}
const nav = () => {
  userMenu.value = false
  routeFromHash()
}
async function boot() {
  fatal.value = ''
  try {
    await session()
    authReady.value = true
  } catch (e) {
    fatal.value = (e as Error).message
  }
}
function findCard() {
  if (!s.query.trim()) {
    search.value?.focus()
    return
  }
  go('cards', { q: s.query.trim() })
}
function shortcuts(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && staff.value) {
    e.preventDefault()
    search.value?.focus()
    search.value?.select()
  }
  if (e.key === 'Escape') {
    s.mobile = false
    userMenu.value = false
  }
}
let timer: number
onMounted(() => {
  window.addEventListener('hashchange', nav)
  window.addEventListener('keydown', shortcuts)
  boot()
  timer = window.setInterval(() => {
    clock.value = new Date()
    if (admin.value && clock.value.getSeconds() === 0 && !document.hidden)
      api('me')
        .then((m) => (s.update = m.update || ''))
        .catch(() => {})
  }, 1000)
})
onUnmounted(() => {
  clearInterval(timer)
  window.removeEventListener('hashchange', nav)
  window.removeEventListener('keydown', shortcuts)
})
</script>
<template>
  <n-config-provider :theme-overrides="theme" :locale="zhCN" :date-locale="dateZhCN">
    <n-dialog-provider>
      <div v-if="fatal" class="center-screen">
        <Brand />
        <p>{{ fatal }}</p>
        <button class="btn primary" @click="boot">重新连接</button>
      </div>
      <div v-else-if="!authReady" class="center-screen">
        <Brand />
        <span class="spinner" />
      </div>
      <Auth v-else-if="!s.user" />
      <div v-else class="shell">
        <button v-if="s.mobile" class="veil" aria-label="关闭导航" @click="s.mobile = false" />
        <aside class="rail" :class="{ opened: s.mobile }">
          <button class="brand-link" @click="go(staff ? 'home' : 'mine')"><Brand /></button>
          <nav>
            <section v-for="g in groups" :key="g.label">
              <h3>{{ g.label }}</h3>
              <button
                v-for="[id, name, icon] in g.items"
                :key="id"
                :class="{ active: current === id }"
                @click="go(id)"
              >
                <component :is="icon" :size="18" />
                <span>{{ name }}</span>
                <i v-if="id === 'scan'" class="ai-light"></i>
              </button>
            </section>
          </nav>
          <footer>
            <button v-if="!standalone" class="to-phone" @click="open('install')">
              <Smartphone :size="16" />
              添加到主屏幕
              <ArrowUpRight :size="14" />
            </button>
            <div class="mini-profile">
              <div class="avatar">{{ s.user.display_name?.slice(0, 1) }}</div>
              <span>
                <b>{{ s.user.display_name }}</b>
                <small>{{ roles[s.user.role] }}</small>
              </span>
              <button class="icon" title="退出登录" aria-label="退出登录" @click="logout().catch(report)">
                <LogOut :size="17" />
              </button>
            </div>
          </footer>
        </aside>
        <div class="workspace">
          <header class="topbar">
            <button aria-label="菜单" class="icon burger" @click="s.mobile = true"><Menu :size="22" /></button>
            <div class="crumb">
              <span>73Desk</span>
              <ChevronRight :size="14" />
              <b>{{ pageName }}</b>
            </div>
            <form v-if="staff" class="quick" @submit.prevent="findCard">
              <Search :size="16" />
              <input ref="search" v-model="s.query" aria-label="全局检索" placeholder="搜索呼号、卡签编号…" />
              <kbd>Ctrl K</kbd>
            </form>
            <div class="tools">
              <span class="utc">
                <b>{{ clock.toISOString().slice(11, 19) }}</b>
                UTC
              </span>
              <button v-if="admin" class="icon" title="系统更新" aria-label="系统更新" @click="go('updates')">
                <Bell :size="19" />
                <i v-if="s.update" class="badge-dot" />
              </button>
              <button class="avatar" @click="userMenu = !userMenu" aria-label="账号菜单">
                {{ s.user.display_name?.slice(0, 1) }}
              </button>
            </div>
            <template v-if="userMenu">
              <button class="clickaway" aria-label="收起" @click="userMenu = false" />
              <div class="popover" @click="userMenu = false">
                <b>{{ s.user.display_name }}</b>
                <small>@{{ s.user.username }} · {{ roles[s.user.role] }}</small>
                <button @click="open('password')">
                  <LockKeyhole :size="15" />
                  修改密码
                </button>
                <button @click="logout().catch(report)">
                  <LogOut :size="15" />
                  退出登录
                </button>
              </div>
            </template>
          </header>
          <main class="page">
            <div v-if="s.demo" class="demo-note">
              本机演示 · 使用合成资料，模型请求在本机模拟 · 退出程序后清空
            </div>
            <section :key="s.page + '-' + s.revision" class="page-body">
              <Overview v-if="s.page === 'home'" />
              <Ledger v-else-if="['cards', 'stations', 'labels'].includes(s.page)" />
              <Scan v-else-if="s.page === 'scan'" />
              <Assistant v-else-if="s.page === 'agent'" />
              <Directory v-else-if="s.page === 'reference'" />
              <Preferences v-else-if="settings.includes(s.page) && admin" />
              <People v-else />
            </section>
          </main>
        </div>
      </div>
      <n-drawer
        :show="!!s.drawer"
        :width="s.drawer === 'new' || s.drawer === 'card' ? 'min(710px, 100vw)' : 'min(550px, 100vw)'"
        placement="right"
        :mask-closable="s.drawer === 'install'"
        @update:show="
          (v: boolean) => {
            if (!v) close()
          }
        "
      >
        <n-drawer-content :title="drawerNames[s.drawer]" closable :native-scrollbar="true">
          <Entry
            v-if="['new', 'card', 'station', 'reserve', 'batch'].includes(s.drawer)"
            :key="s.drawer + String(s.drawerData.id || 0)"
          />
          <Preferences v-else-if="s.drawer === 'install'" install />
          <People v-else-if="s.drawer" modal />
        </n-drawer-content>
      </n-drawer>
      <Print v-if="s.print" />
      <div class="toasts" role="status">
        <div v-for="(m, i) in s.alerts" :key="i" :class="{ bad: m.error }">
          <component :is="m.error ? AlertCircle : CheckCircle2" :size="18" />
          {{ m.text }}
          <button class="icon" aria-label="关闭提示" @click="s.alerts.splice(i, 1)"><X :size="15" /></button>
        </div>
      </div>
    </n-dialog-provider>
  </n-config-provider>
</template>
