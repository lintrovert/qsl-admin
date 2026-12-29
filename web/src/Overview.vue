<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import {
  ArrowDownLeft,
  ArrowUpRight,
  ArrowRight,
  ScanLine,
  Plus,
  Inbox,
  Send,
  PackageOpen,
  ClipboardCheck,
  FileBadge,
  Printer,
  RadioTower,
  ChevronRight,
  Activity,
  CalendarDays,
  BookOpen
} from '@lucide/vue'
import { api, go, open, state as s, useWork, type Row, statusName } from './core'
import SignalArt from './SignalArt.vue'
const data = ref<Row>(),
  { run, error, busy } = useWork(),
  period = ref(7)
function load() {
  run(async () => {
    data.value = await api('overview')
  })
}
onMounted(load)
const stats = [
  {
    key: 'received',
    label: '累计收卡',
    icon: Inbox,
    color: 'teal',
    click: () => go('cards', { direction: 'in' })
  },
  { key: 'sent', label: '累计寄出', icon: Send, color: 'blue', click: () => go('cards', { direction: 'out' }) },
  {
    key: 'pending',
    label: '待寄卡片',
    icon: PackageOpen,
    color: 'orange',
    click: () => go('cards', { status: 'draft' })
  },
  {
    key: 'requests',
    label: '待审核申请',
    icon: ClipboardCheck,
    color: 'purple',
    click: () => go('requests', { status: 'pending' })
  }
]
const work = computed(() => [
  {
    label: '待审核申请',
    n: data.value?.totals.requests,
    icon: ClipboardCheck,
    action: () => go('requests', { status: 'pending' })
  },
  {
    label: '待核验执照',
    n: data.value?.totals.licenses,
    icon: FileBadge,
    action: () => go('requests', { tab: 'licenses' })
  },
  {
    label: '待寄卡片',
    n: data.value?.totals.pending,
    icon: Send,
    action: () => go('cards', { status: 'draft' })
  },
  { label: '待核销标签批次', n: data.value?.totals.labels, icon: Printer, action: () => go('labels') }
])
const days = computed(() =>
  Array.from({ length: period.value }, (_, i) => {
    const date = new Date(data.value?.today + 'T12:00:00Z')
    date.setUTCDate(date.getUTCDate() - period.value + i + 1)
    const key = date.toISOString().slice(0, 10)
    const amount = (dir: string) =>
      Number(data.value?.daily.find((r: Row) => r.card_date === key && r.direction === dir)?.n || 0)
    return { key, day: key.slice(5).replace('-', '/'), received: amount('in'), sent: amount('out') }
  })
)
const maxVal = computed(() =>
  Math.max(4, Math.ceil(Math.max(...days.value.map((d) => Math.max(d.received, d.sent))) / 4) * 4)
)
const chartEmpty = computed(() => days.value.every((d) => !d.received && !d.sent))
const dayLabel = new Intl.DateTimeFormat('zh-CN', {
  year: 'numeric',
  month: 'long',
  day: 'numeric',
  weekday: 'long',
  timeZone: 'Asia/Shanghai'
}).format(new Date())
</script>
<template>
  <div class="page-head">
    <div>
      <h1>工作台</h1>
      <p class="sub">
        {{ dayLabel }}
        <span class="divider"></span>
        托管 {{ data?.totals.stations || 0 }} 个启用台站
      </p>
    </div>
    <div class="row">
      <button class="btn" @click="go('scan')">
        <ScanLine />
        AI 识卡
      </button>
      <button class="btn primary" @click="open('new')">
        <Plus />
        登记卡片
      </button>
    </div>
  </div>
  <div v-if="busy" class="busy"><span class="spinner" /></div>
  <button v-else-if="error" class="btn" @click="load">重新加载</button>
  <template v-if="data">
    <div v-if="!data.totals.stations && !data.totals.records" class="launch-banner">
      <div>
        <div class="eyebrow">
          <RadioTower :size="15" />
          ON THE AIR
        </div>
        <h2>从你的第一个台站开始</h2>
        <p>录入本方呼号，建立收发卡台账。之后可用 AI 校对卡面并打印卡签。</p>
        <button class="btn dark" @click="open('station')">
          <Plus />
          添加台站
        </button>
      </div>
      <SignalArt />
    </div>
    <div class="stats">
      <button v-for="item in stats" :key="item.key" class="panel stat" @click="item.click">
        <div class="stat-ico" :class="item.color"><component :is="item.icon" :size="21" /></div>
        <div>
          <span>{{ item.label }}</span>
          <b>
            {{ Number(data.totals[item.key]).toLocaleString() }}
            <small>{{ item.key === 'requests' ? '项' : '张' }}</small>
          </b>
        </div>
        <ChevronRight class="stat-go" :size="16" />
      </button>
    </div>
    <div class="desk-grid">
      <article v-if="data.totals.records || data.totals.stations" class="panel chart-panel">
        <div class="panel-head">
          <h2>收发卡趋势</h2>
          <div class="switch">
            <button v-for="n in [7, 30]" :key="n" :class="{ on: period === n }" @click="period = n">
              近 {{ n }} 天
            </button>
          </div>
        </div>
        <div class="legend">
          <span>收卡</span>
          <span>发卡</span>
          <small>单位 · 张</small>
        </div>
        <div class="chart" :class="{ month: period === 30 }">
          <div v-for="i in 5" :key="i" class="y-line" :style="{ bottom: (i - 1) * 25 + '%' }">
            <small>{{ ((i - 1) * maxVal) / 4 }}</small>
          </div>
          <div v-for="(d, i) in days" :key="d.key" class="bar-group" tabindex="0">
            <span class="bar in" :style="{ height: (d.received / maxVal) * 100 + '%' }"></span>
            <span class="bar out" :style="{ height: (d.sent / maxVal) * 100 + '%' }"></span>
            <small v-if="period === 7 || i % 5 === 0" class="x-day">{{ d.day }}</small>
            <div class="bar-label">{{ d.day }}　收 {{ d.received }}　发 {{ d.sent }}</div>
          </div>
          <span v-if="chartEmpty" class="chart-empty">这段时间还没有登记</span>
        </div>
      </article>
      <article v-else class="panel first-steps">
        <div class="panel-head">
          <h2>开始使用</h2>
          <BookOpen :size="18" />
        </div>
        <button
          v-for="([name, desc, target, icon], i) in [
            ['管理台站', '按本方呼号分开整理每一张卡片', 'stations', RadioTower],
            ['录入通联', '上传正反面，逐条核实手写内容', 'scan', ScanLine],
            ['打印标签', '使用二维码和条码追踪收发进度', 'labels', Printer]
          ] as any[]"
          :key="i"
          @click="go(target)"
        >
          <span class="stat-ico teal"><component :is="icon" :size="18" /></span>
          <span>
            <b>{{ name }}</b>
            <small>{{ desc }}</small>
          </span>
          <ChevronRight :size="16" />
        </button>
      </article>
      <article class="panel tasks">
        <div class="panel-head">
          <h2>待办事项</h2>
          <span class="sub">{{ work.filter((w) => w.n).length }} 类待处理</span>
        </div>
        <button v-for="w in work" :key="w.label" @click="w.action">
          <component :is="w.icon" :size="17" />
          <span>{{ w.label }}</span>
          <b :class="{ fresh: w.n }">{{ w.n }}</b>
          <ChevronRight :size="16" />
        </button>
      </article>
    </div>
    <article class="panel recent">
      <div class="panel-head">
        <h2>最近登记</h2>
        <button class="text-btn" @click="go('cards')">
          查看全部
          <ArrowRight :size="15" />
        </button>
      </div>
      <div v-if="data.recent.length" class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>对方呼号</th>
              <th>托管台站</th>
              <th>方向</th>
              <th>波段 / 模式</th>
              <th>张数</th>
              <th>登记日期</th>
              <th>状态</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in data.recent" :key="r.id" @click="open('card', r)">
              <td>
                <button class="call">{{ r.peer_call }}</button>
              </td>
              <td>{{ r.station_call }}</td>
              <td>
                <span class="direction" :class="r.direction">
                  <component :is="r.direction === 'in' ? ArrowDownLeft : ArrowUpRight" :size="15" />
                  {{ r.direction === 'in' ? '收卡' : '发卡' }}
                </span>
              </td>
              <td>{{ [r.band, r.mode].filter(Boolean).join(' · ') || '—' }}</td>
              <td>{{ r.quantity }}</td>
              <td class="muted mono">{{ r.card_date }}</td>
              <td>
                <span class="pill" :class="r.status">{{ statusName[r.status] }}</span>
              </td>
              <td><ChevronRight class="muted" :size="15" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="empty compact">
        <Inbox />
        登记收发卡后，最近的记录将显示在这里。
      </div>
    </article>
  </template>
</template>
