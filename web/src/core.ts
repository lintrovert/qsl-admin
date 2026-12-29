import { reactive, ref, computed } from 'vue'
export type Row = Record<string, any>
export interface Notice {
  text: string
  error: boolean
}
export const state = reactive({
  ready: false,
  setup: false,
  demo: false,
  local: false,
  user: null as Row | null,
  csrf: '',
  version: '',
  edition: '',
  update: '',
  url: '',
  page: '',
  drawer: '',
  mobile: false,
  drawerData: {} as Row,
  revision: 0,
  stations: [] as Row[],
  filters: {} as Row,
  print: null as Row | null,
  query: '',
  alerts: [] as Notice[],
  loading: 0
})
export const staff = computed(() => ['admin', 'operator'].includes(state.user?.role))
export const admin = computed(() => state.user?.role === 'admin')
export const active = computed(() => state.stations.filter((x) => x.active))
export const roles: Row = { admin: '管理员', operator: '工作人员', member: '个人用户' }
export const statusName: Row = {
  pending: '待审核',
  approved: '已通过',
  rejected: '已退回',
  cancelled: '已撤回',
  received: '已收卡',
  draft: '待寄出',
  sent: '已寄出',
  delivered: '已签收',
  reserved: '待核销',
  retired: '已作废',
  released: '已释放'
}
export const stationName = (id: number) => state.stations.find((s) => s.id === Number(id))?.callsign || '未选择'
export const today = () => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Shanghai' }).format(new Date())
export const uid = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('')
export const siteRoot = () => new URL('./', location.href).href
export const baseAddress = () => state.url || siteRoot()
export const rootPath = () => location.pathname.replace(/\/[^/]*$/, '/')
export const appIcon = () => new URL('apple-touch-icon.png', siteRoot()).href
export const standalone =
  Boolean((navigator as any).standalone) || matchMedia('(display-mode: standalone)').matches
export const prettyTime = (s: number) =>
  s ? new Date(s * 1000).toLocaleString('zh-CN', { hour12: false }) : '—'
export function notify(text: string, error = false) {
  const item = reactive({ text, error })
  state.alerts.splice(0, state.alerts.length, item)
  setTimeout(
    () => {
      const i = state.alerts.indexOf(item)
      if (i !== -1) state.alerts.splice(i, 1)
    },
    error ? 4800 : 2100
  )
}
export function report(e: unknown) {
  notify((e as Error)?.message || '暂时无法操作。', true)
}
export function apiURL(path: string) {
  return new URL('api/' + path, siteRoot()).href
}
export async function api(path: string, data?: any, method?: string): Promise<any> {
  const init: RequestInit = {
    method: method || (data === undefined ? 'GET' : 'POST'),
    credentials: 'same-origin',
    cache: 'no-store',
    redirect: 'error'
  }
  if (data !== undefined) {
    const h = new Headers({ 'X-Desk-Request': '1', 'X-CSRF-Token': state.csrf })
    if (data instanceof FormData) init.body = data
    else {
      h.set('Content-Type', 'application/json')
      init.body = JSON.stringify(data)
    }
    init.headers = h
  }
  let res: Response
  try {
    res = await fetch(apiURL(path), init)
  } catch {
    throw new Error('连接中断，请检查本机服务后重试。')
  }
  let body: any
  try {
    body = await res.json()
  } catch {
    throw new Error('服务响应异常，请刷新后重试。')
  }
  if (!res.ok) {
    if (res.status === 401 && state.user) {
      state.user = null
      state.csrf = ''
      state.stations = []
      state.drawer = ''
      state.print = null
    }
    throw new Error(body.error || '服务暂不可用。')
  }
  return body.data
}
export function useWork() {
  const busy = ref(false),
    error = ref('')
  async function run(fn: () => Promise<any>, success = '') {
    if (busy.value) return
    busy.value = true
    error.value = ''
    try {
      await fn()
      if (success) notify(success)
    } catch (e) {
      error.value = (e as Error).message
      report(e)
    } finally {
      busy.value = false
    }
  }
  return { busy, error, run }
}
export function open(name: string, data: Row = {}) {
  state.alerts = []
  state.drawerData = data
  state.drawer = name
  state.mobile = false
}
export function close() {
  state.drawer = ''
  state.drawerData = {}
}
export function refresh() {
  state.revision++
}
export function routeFromHash() {
  const dest = location.hash.slice(1).split('?')[0] || ''
  const regular = ['home', 'cards', 'scan', 'stations', 'requests', 'labels', 'agent', 'reference']
  const allowed = admin.value
    ? [...regular, 'settings', 'accounts', 'models', 'mail', 'database', 'updates']
    : staff.value
      ? regular
      : ['mine', 'apply', 'profile', 'reference']
  state.page = allowed.includes(dest) ? dest : allowed[0]!
  document.documentElement.scrollTop = 0
  state.mobile = false
  close()
}
export function go(page: string, filters: Row = {}) {
  state.filters = filters
  state.query = filters.q || ''
  if (location.hash === '#' + page) {
    routeFromHash()
    refresh()
  } else location.hash = page
}
export async function stations() {
  state.stations = await api('stations')
}
export async function session() {
  const m = await api('me')
  const stationList = m.user ? await api('stations') : []
  state.user = m.user
  state.setup = m.setup
  state.demo = m.demo
  state.edition = m.edition
  state.version = m.display_version || m.version
  state.csrf = m.csrf || ''
  state.local = m.local
  state.url = m.url
  state.update = m.update || ''
  state.stations = stationList
  if (!m.user) {
    state.filters = {}
    state.query = ''
    state.print = null
  }
  state.ready = true
  routeFromHash()
}
export async function logout() {
  await api('logout', {})
  history.replaceState(null, '', location.pathname)
  await session()
}
export const newQso = (): Row => ({
  qso_date: '',
  qso_time: '',
  band: '',
  frequency: '',
  mode: '',
  rst_sent: '',
  rst_received: '',
  reply: ''
})
export const stringify = (x: any) => JSON.parse(JSON.stringify(x))
export const qs = (data: Row) =>
  new URLSearchParams(
    Object.entries(data)
      .filter(([, v]) => v !== '' && v != null)
      .map(([k, v]) => [k, String(v)])
  ).toString()
