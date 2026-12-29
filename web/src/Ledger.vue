<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import {
  Search,
  Plus,
  Printer,
  Download,
  ScanLine,
  ChevronLeft,
  ChevronRight,
  RadioTower,
  ArrowDownLeft,
  ArrowUpRight,
  Filter,
  Inbox,
  SquarePen,
  RotateCcw
} from '@lucide/vue'
import { api, apiURL, go, open, qs, state as s, useWork, statusName, stations, type Row } from './core'
import { preview } from './print'
const filter = reactive<Row>({
  q: '',
  station_id: '',
  direction: '',
  status: '',
  from: '',
  to: '',
  ...s.filters
})
const { busy, run } = useWork(),
  selected = ref<number[]>([]),
  items = ref<Row[]>([]),
  total = ref(0),
  page = ref(1),
  hint = ref(''),
  more = ref(!!filter.from || !!filter.to)
const all = computed({
  get: () => !!items.value.length && items.value.every((x) => selected.value.includes(x.id)),
  set: (yes: boolean) => {
    selected.value = yes
      ? [...new Set([...selected.value, ...items.value.map((x) => x.id)])]
      : selected.value.filter((id) => !items.value.some((r) => r.id === id))
  }
})
const pages = computed(() => Math.max(1, Math.ceil(total.value / 15)))
async function load(p = 1) {
  await run(async () => {
    if (s.page === 'stations') {
      await stations()
      return
    }
    if (s.page === 'labels') {
      items.value = await api('labels')
      return
    }
    const res = await api('cards?' + qs({ ...filter, page: p }))
    page.value = p
    items.value = res.items
    total.value = res.total
    hint.value = res.hint || ''
    s.filters = { ...filter }
  })
}
async function filterNow() {
  selected.value = []
  await load()
}
function reset() {
  Object.keys(filter).forEach((k) => (filter[k] = ''))
  s.query = ''
  filterNow()
}
onMounted(() => load())
</script>
<template>
  <template v-if="s.page === 'cards'">
    <div class="page-head">
      <div>
        <h1>收发卡台账</h1>
        <p class="sub">按台站整理收卡、寄送与签收记录</p>
      </div>
      <div class="row">
        <a class="btn" :href="apiURL('export?' + qs(filter))" download>
          <Download />
          导出
        </a>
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
    <article class="panel">
      <form class="filter-box" @submit.prevent="filterNow">
        <div class="filter-row">
          <span class="input-icon">
            <Search :size="17" />
            <input
              v-model.trim="filter.q"
              placeholder="呼号、卡签编号、运单号…"
              type="search"
              aria-label="查询台账"
            />
          </span>
          <select v-model="filter.station_id" aria-label="托管台站" @change="filterNow">
            <option value="">全部台站</option>
            <option v-for="st in s.stations" :key="st.id" :value="st.id">{{ st.callsign }}</option>
          </select>
          <select v-model="filter.direction" aria-label="方向" @change="filterNow">
            <option value="">全部方向</option>
            <option value="in">收卡</option>
            <option value="out">发卡</option>
          </select>
          <select v-model="filter.status" aria-label="状态" @change="filterNow">
            <option value="">全部状态</option>
            <option v-for="k in ['received', 'draft', 'sent', 'delivered']" :key="k" :value="k">
              {{ statusName[k] }}
            </option>
          </select>
          <button class="btn" type="button" @click="more = !more">
            <Filter />
            日期
          </button>
          <button class="btn dark" :disabled="busy">查询</button>
        </div>
        <div v-if="more" class="row wrap">
          <label>
            登记起日
            <input type="date" v-model="filter.from" />
          </label>
          <label>
            登记止日
            <input type="date" v-model="filter.to" />
          </label>
        </div>
      </form>
      <div class="batch-bar">
        <span>
          共
          <b>{{ total }}</b>
          条
          <span v-if="selected.length">· 已选 {{ selected.length }}</span>
        </span>
        <div class="row wrap">
          <button class="text-btn" @click="reset">
            <RotateCcw :size="14" />
            重置
          </button>
          <button class="btn small" :disabled="!selected.length" @click="preview('card', selected)">
            <Printer />
            打印卡签
          </button>
          <button class="btn small" :disabled="!selected.length" @click="preview('address', selected)">
            地址签
          </button>
        </div>
      </div>
      <div v-if="items.length" class="table-wrap">
        <table>
          <thead>
            <tr>
              <th><input type="checkbox" v-model="all" aria-label="全选本页" /></th>
              <th>对方呼号 / 卡签编号</th>
              <th>本方台站</th>
              <th>方向</th>
              <th>通联</th>
              <th>张数</th>
              <th>登记日期</th>
              <th>状态</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in items" :key="row.id" @click="open('card', row)">
              <td @click.stop>
                <input type="checkbox" v-model="selected" :value="row.id" :aria-label="'选择 ' + row.code" />
              </td>
              <td>
                <button class="call">{{ row.peer_call }}</button>
                <small class="table-sub">{{ row.code }}</small>
              </td>
              <td>{{ row.station_call }}</td>
              <td>
                <span :class="['direction', row.direction]">
                  <component :is="row.direction === 'in' ? ArrowDownLeft : ArrowUpRight" :size="15" />
                  {{ row.direction === 'in' ? '收卡' : '发卡' }}
                </span>
              </td>
              <td>
                {{ [row.band, row.mode].filter(Boolean).join(' / ') || '—' }}
                <small class="table-sub">{{ row.qso_date }}</small>
              </td>
              <td>{{ row.quantity }}</td>
              <td class="mono">{{ row.card_date }}</td>
              <td>
                <span :class="['pill', row.status]">{{ statusName[row.status] }}</span>
              </td>
              <td><ChevronRight :size="15" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="empty">
        <Inbox />
        <b>{{ busy ? '正在查询…' : hint || '没有匹配的台账' }}</b>
        <button class="text-btn" @click="open('new')">
          登记一张卡片
          <ArrowUpRight :size="15" />
        </button>
      </div>
      <div class="pagination">
        <button class="btn small" :disabled="page === 1 || busy" @click="load(page - 1)">
          <ChevronLeft />
          上一页
        </button>
        <span>{{ page }} / {{ pages }}</span>
        <button class="btn small" :disabled="page >= pages || busy" @click="load(page + 1)">
          下一页
          <ChevronRight />
        </button>
      </div>
    </article>
  </template>
  <template v-else-if="s.page === 'stations'">
    <div class="page-head">
      <div>
        <h1>托管台站</h1>
        <p class="sub">台站停用后保留历史记录，暂停新申请和新登记。</p>
      </div>
      <button class="btn primary" @click="open('station')">
        <Plus />
        添加台站
      </button>
    </div>
    <div class="station-grid">
      <article class="panel station-item" v-for="st in s.stations" :key="st.id">
        <div class="spread">
          <span class="stat-ico teal"><RadioTower :size="20" /></span>
          <span class="pill" :class="st.active ? 'approved' : 'cancelled'">
            {{ st.active ? '托管中' : '已停用' }}
          </span>
        </div>
        <h2 class="mono">{{ st.callsign }}</h2>
        <b>{{ st.name || '未命名台站' }}</b>
        <p>{{ st.notes || '暂无台站备注' }}</p>
        <div class="spread">
          <button class="text-btn" @click="go('cards', { station_id: st.id })">
            查看 {{ st.records }} 条台账
            <ChevronRight :size="14" />
          </button>
          <button class="btn small" @click="open('station', st)">
            <SquarePen />
            编辑
          </button>
        </div>
      </article>
      <button class="new-tile" @click="open('station')">
        <Plus />
        添加托管台站
      </button>
    </div>
  </template>
  <template v-else>
    <div class="page-head">
      <div>
        <h1>标签打印</h1>
        <p class="sub">按需预留编号，贴签后核销实际枚数，未使用的编号自动释放。</p>
      </div>
      <div class="row">
        <button class="btn" @click="go('cards')">台账补打</button>
        <button class="btn primary" @click="open('reserve')">
          <Plus />
          预打印标签
        </button>
      </div>
    </div>
    <section class="panel">
      <div class="panel-head">
        <h2>预打印批次</h2>
        <span class="sub">{{ items.length }} 个批次</span>
      </div>
      <div v-if="items.length" class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>批次</th>
              <th>本方 / 对方</th>
              <th>登记日期</th>
              <th>预留枚数</th>
              <th>每枚张数</th>
              <th>核销状态</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="b in items" :key="b.id" @click="open('batch', b)">
              <td>
                <button class="call">#{{ b.id }}</button>
              </td>
              <td>{{ b.station_call }} → {{ b.peer_call }}</td>
              <td>{{ b.card_date }}</td>
              <td>{{ b.quantity }}</td>
              <td>{{ b.cards_each }}</td>
              <td>
                <span class="pill" :class="b.used == null ? 'pending' : 'approved'">
                  {{ b.used == null ? '待核销' : '已使用 ' + b.used + ' 枚' }}
                </span>
              </td>
              <td><ChevronRight :size="16" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="empty">
        <Printer />
        <b>还没有预打印批次</b>
        <span>登记好的卡片可以直接从台账选中打印。</span>
      </div>
    </section>
  </template>
</template>
