<script setup lang="ts">
import { ref, onMounted, computed } from 'vue'
import {
  Upload,
  Images,
  Plus,
  Trash2,
  Check,
  ChevronLeft,
  ChevronRight,
  ScanLine,
  Maximize2,
  ArrowRight,
  Save,
  Printer,
  X,
  RefreshCw,
  FileCheck2
} from '@lucide/vue'
import {
  api,
  apiURL,
  go,
  notify,
  newQso,
  admin,
  active,
  open,
  report,
  state as s,
  useWork,
  type Row
} from './core'
import Qso from './Qso.vue'
import { preview as print } from './print'
const { run, busy, error } = useWork()
const duplex = ref(true),
  consent = ref(false),
  files = ref<File[]>([]),
  batch = ref<Row>(),
  jobs = ref<Row[]>([]),
  model = ref<Row>({}),
  position = ref(0),
  zoom = ref(''),
  review = ref<Row>(),
  confirm = ref(false),
  dup = ref(false),
  progress = ref(''),
  drag = ref(false)
const current = computed(() => batch.value?.items?.[position.value])
const total = computed(
  () =>
    batch.value?.items?.reduce(
      (n: number, item: Row) => n + item.rows.filter((q: Row) => q.selected).length,
      0
    ) || 0
)
const source = (i: number) => apiURL('scans/' + batch.value?.id + '/photos/' + i)
const inProgress = computed(() => jobs.value.filter((x) => !x.result))
const completed = computed(() => jobs.value.filter((x) => x.result).slice(0, 5))
function pick(list: FileList | null) {
  if (list) files.value = Array.from(list)
}
function inspectResult(v: string) {
  return JSON.parse(v) as number[]
}
async function load() {
  jobs.value = await api('scans')
}
onMounted(() =>
  run(async () => {
    await load()
    model.value = (await api('ai/status')).scan
  })
)
async function restore(id: string) {
  position.value = 0
  review.value = undefined
  consent.value = false
  batch.value = await api('scans/' + id)
}
async function upload(sample = false) {
  await run(async () => {
    if (
      !sample &&
      (!files.value.length ||
        files.value.length > (duplex.value ? 16 : 8) ||
        (duplex.value && files.value.length % 2))
    )
      throw new Error('请选择完整的图片，正反面需成对上传。')
    const fd = new FormData()
    if (sample) fd.append('sample', '1')
    else {
      fd.append('duplex', duplex.value ? '1' : '0')
      files.value.forEach((f) => fd.append('photos', f))
    }
    const item = await api('scans', fd)
    await restore(item.id)
    files.value = []
  })
}
async function abandon(id: string) {
  if (!window.confirm('确定删除整批卡面和未入账的草稿？')) return
  await run(async () => {
    await api('scans/' + id, {}, 'DELETE')
    batch.value = undefined
    await load()
  })
}
async function read(all = false) {
  if (!all && current.value.read && !window.confirm('重新识别会替换这张卡的校对内容，可能再次计费。确认继续？'))
    return
  await run(async () => {
    const b = batch.value!
    const ids = all
      ? b.items.map((x: Row, i: number) => (x.read ? -1 : i)).filter((i: number) => i >= 0)
      : [position.value]
    if (!ids.length) {
      notify('全部卡片均已识别。')
      return
    }
    try {
      for (const i of ids) {
        position.value = i
        progress.value = '正在识别第 ' + (i + 1) + ' 张…'
        const old = batch.value!
        batch.value = await api('scans/' + old.id + '/read', {
          items: old.items,
          card_date: old.card_date,
          revision: old.revision,
          position: i + 1,
          model_revision: model.value.revision,
          consent: consent.value
        })
      }
      notify('识别完成。请逐条核对，确认后勾选需要入账的通联。')
    } finally {
      progress.value = ''
    }
  })
}
async function save(preview = false, back = false) {
  await run(async () => {
    const b = batch.value!
    const resp = await api('scans/' + b.id + '/' + (preview ? 'preview' : 'save'), {
      revision: b.revision,
      items: b.items,
      card_date: b.card_date
    })
    b.revision = resp.revision
    if (preview) {
      review.value = resp
      dup.value = false
      confirm.value = false
    } else {
      notify('草稿已保存。')
      if (back) {
        batch.value = undefined
        await load()
      }
    }
  })
}
function commit() {
  run(async () => {
    const b = batch.value!
    const result = await api('scans/' + b.id + '/commit', {
      revision: b.revision,
      token: review.value!.token,
      confirm: confirm.value,
      duplicates_ok: dup.value
    })
    batch.value = { id: b.id, result }
    review.value = undefined
    await load()
  })
}
function dropFiles(e: DragEvent) {
  drag.value = false
  pick(e.dataTransfer?.files || null)
}
</script>
<template>
  <div class="page-head">
    <div>
      <h1>AI 智能识卡</h1>
      <p class="sub">按实体卡建账，同卡多条通联只生成一枚卡签。</p>
    </div>
    <div class="steps">
      <span
        v-for="(t, i) in ['上传', '校对', '确认', '入账']"
        :key="t"
        :class="{ on: i === (!batch ? 0 : batch.result ? 3 : review ? 2 : 1) }"
      >
        <i>{{ i + 1 }}</i>
        {{ t }}
      </span>
    </div>
  </div>
  <template v-if="!batch">
    <div class="desk-grid scan-start">
      <section class="panel pad stack">
        <div class="spread">
          <h2>上传卡片</h2>
          <div class="switch">
            <button :class="{ on: duplex }" @click="duplex = true">正反面</button>
            <button :class="{ on: !duplex }" @click="duplex = false">单面</button>
          </div>
        </div>
        <label
          class="dropzone"
          :class="{ drag }"
          @dragover.prevent="drag = true"
          @dragleave="drag = false"
          @drop.prevent="dropFiles"
        >
          <input
            type="file"
            multiple
            accept="image/png,image/jpeg,image/webp"
            @change="pick(($event.target as HTMLInputElement).files)"
          />
          <span class="stat-ico teal"><Upload :size="24" /></span>
          <b>{{ files.length ? '已选择 ' + files.length + ' 幅图片' : '点击或拖入卡片照片' }}</b>
          <span>
            {{ duplex ? '按第 1 张正面、反面，第 2 张正面、反面依次选择' : '每张图片对应一张实体卡' }}
          </span>
          <small>JPG / PNG / WebP · 每幅 ≤ 6 MB · 每批 ≤ 24 MB</small>
        </label>
        <div class="mini-list" v-if="files.length">
          <div v-for="(f, i) in files" :key="i">
            <span>
              第 {{ duplex ? Math.floor(i / 2) + 1 : i + 1 }} 张 {{ duplex ? (i % 2 ? '反' : '正') : '' }}面
            </span>
            <small>{{ f.name }}</small>
          </div>
        </div>
        <div class="spread">
          <button class="text-btn" @click="upload(true)" :disabled="busy">
            <Images :size="16" />
            体验合成样卡
          </button>
          <button class="btn primary" @click="upload(false)" :disabled="busy || !files.length">
            上传并预览
            <ArrowRight />
          </button>
        </div>
      </section>
      <section class="panel pad stack">
        <h2>识别服务</h2>
        <div class="service-summary">
          <span class="stat-ico orange"><ScanLine /></span>
          <div>
            <b>{{ model.label || '手动校对' }}</b>
            <small>{{ model.model || '尚未启用模型' }}</small>
          </div>
        </div>
        <p class="sub">每批最多 8 张实物卡。上传只在本站生成预览。核对并授权后才发送至所选模型。</p>
        <p class="sub">卡片暂存 1 小时，入账或丢弃后删除。请先遮挡不必要的地址和个人信息。</p>
        <button v-if="admin" class="btn" @click="go('models')">模型设置</button>
      </section>
    </div>
    <div v-if="!active.length" class="hint warn">
      建账前需要至少一个在管台站。
      <button class="text-btn" @click="open('station')">添加台站</button>
    </div>
    <section class="panel pad" v-if="jobs.length">
      <h2>当前草稿与最近入账</h2>
      <div class="mini-list">
        <div v-for="x in inProgress" :key="x.id">
          <span>草稿 · {{ x.created_at }}</span>
          <div class="row">
            <button class="text-btn" @click="run(() => restore(x.id))">继续校对</button>
            <button class="icon danger" @click="abandon(x.id)" title="丢弃批次"><Trash2 :size="16" /></button>
          </div>
        </div>
        <div v-for="x in completed" :key="x.id">
          <span>已入账 {{ inspectResult(x.result).length }} 张 · {{ x.created_at }}</span>
          <button class="text-btn" @click="print('card', inspectResult(x.result))">打印卡签</button>
        </div>
      </div>
    </section>
  </template>
  <section v-else-if="batch.result" class="panel empty">
    <FileCheck2 />
    <h2>已登记 {{ batch.result.length }} 张卡片</h2>
    <span>本批临时图像和未选内容已清除。</span>
    <div class="row wrap">
      <button v-for="id in batch.result" :key="id" class="text-btn" @click="open('card', { id })">
        台账 #{{ id }}
      </button>
    </div>
    <div class="row">
      <button class="btn" @click="batch = undefined">继续上传</button>
      <button class="btn primary" @click="print('card', batch.result)">
        <Printer />
        打印本批卡签
      </button>
    </div>
  </section>
  <section v-else-if="review" class="panel pad stack">
    <h2>本批将登记 {{ review.preview.cards.length }} 张收卡，{{ review.preview.qsos }} 条通联</h2>
    <div class="qso-block" v-for="item in review.preview.cards" :key="item.position">
      <h3>第 {{ item.position }} 张 · {{ item.peer_call }}</h3>
      <div v-for="(q, i) in item.rows" :key="i">
        <p>
          {{ q.station_call }} · {{ q.qso_date }} {{ q.qso_time }} UTC · {{ q.frequency }}
          {{ q.frequency ? 'MHz' : '' }} {{ q.band }} · {{ q.mode }} · {{ q.rst_sent }} / {{ q.rst_received }}
          {{ q.reply }}
        </p>
        <div v-if="q.duplicates?.length" class="hint warn">疑似重复　{{ q.duplicates.join('、') }}</div>
      </div>
    </div>
    <label v-if="review.preview.warnings" class="check">
      <input type="checkbox" v-model="dup" />
      我已逐一核对疑似重复项，确定仍需登记
    </label>
    <label class="check">
      <input type="checkbox" v-model="confirm" />
      我已核对原图，确认入账并清除本批所有临时图片。
    </label>
    <div class="row">
      <button class="btn" @click="review = undefined">返回校对</button>
      <button
        class="btn primary"
        :disabled="busy || !confirm || (review.preview.warnings > 0 && !dup)"
        @click="commit"
      >
        确认批量入账
      </button>
    </div>
  </section>
  <template v-else-if="current">
    <div class="scan-top panel">
      <div class="row">
        <button class="icon" aria-label="上一张" :disabled="!position || busy" @click="position--">
          <ChevronLeft />
        </button>
        <b>第 {{ position + 1 }} / {{ batch.items.length }} 张</b>
        <button
          class="icon"
          aria-label="下一张"
          :disabled="position + 1 >= batch.items.length || busy"
          @click="position++"
        >
          <ChevronRight />
        </button>
      </div>
      <div class="row">
        <button class="text-btn" :disabled="busy" @click="save(false, true)">保存并返回</button>
        <button class="icon danger" title="丢弃批次" @click="abandon(batch.id)" :disabled="busy">
          <Trash2 :size="17" />
        </button>
      </div>
    </div>
    <div class="scan-review">
      <section class="panel pad stack photos">
        <button
          v-for="n in current.sides"
          :key="current.photo + n"
          class="photo"
          @click="zoom = source(current.photo + n - 1)"
        >
          <img :src="source(current.photo + n - 1)" :alt="n === 1 ? '正面' : '反面'" />
          <span>
            <Maximize2 :size="15" />
            {{ n === 1 ? '正面' : '反面' }}
          </span>
        </button>
        <div v-if="current.sample" class="hint">
          本机合成样卡，不发送到外部模型。示例台站为 TEST1A。确认入账会写入当前台账。
        </div>
        <template v-else-if="model.id">
          <p class="sub">
            {{ model.label }} · {{ model.model }}
            <br />
            {{ model.endpoint }}
          </p>
          <label class="check">
            <input type="checkbox" v-model="consent" />
            授权将本批卡面发送至上述服务，可能产生费用。
          </label>
        </template>
        <div v-else class="hint">模型未开启，可以直接对照卡面填写。</div>
        <div class="row wrap" v-if="current.sample || model.id">
          <button class="btn dark" :disabled="busy || (!current.sample && !consent)" @click="read()">
            <ScanLine />
            {{ progress || (current.read ? '重新识别' : '识别当前卡片') }}
          </button>
          <button v-if="batch.items.length > 1" class="btn" :disabled="busy || !consent" @click="read(true)">
            识别全部待处理
          </button>
        </div>
      </section>
      <fieldset class="stack panel pad" :disabled="busy">
        <div class="spread">
          <h2>通联校对</h2>
          <label>
            登记日期
            <input v-model="batch.card_date" type="date" />
          </label>
        </div>
        <p class="sub">
          信号报告按本方视角填写。请核对手写数字、日期顺序和呼号前后缀，逐条勾选需要入账的记录。
        </p>
        <div class="qso-block" v-for="(row, i) in current.rows" :key="i">
          <div class="spread">
            <label class="check">
              <input type="checkbox" v-model="row.selected" />
              选中第 {{ Number(i) + 1 }} 条通联
            </label>
            <button v-if="current.rows.length > 1" class="icon" @click="current.rows.splice(i, 1)">
              <Trash2 :size="16" />
            </button>
          </div>
          <Qso :row="row" scan />
          <div class="hint warn" v-if="row.uncertain?.length">高亮字段存在不确定内容，请人工核对。</div>
        </div>
        <button
          class="text-btn"
          :disabled="current.rows.length >= 8"
          @click="
            current.rows.push({
              ...newQso(),
              peer_call: current.rows[0].peer_call,
              station_id: current.rows[0].station_id
            })
          "
        >
          <Plus :size="16" />
          补录通联
        </button>
        <label>
          本卡备注
          <textarea v-model="current.notes" rows="2" />
        </label>
      </fieldset>
    </div>
    <div class="scan-actions panel">
      <span>
        已选择
        <b>{{ total }}</b>
        条通联
      </span>
      <div class="row">
        <button class="btn" :disabled="busy" @click="save()">
          <Save />
          保存草稿
        </button>
        <button class="btn primary" :disabled="!total || busy" @click="save(true)">
          检查并预览入账
          <ArrowRight />
        </button>
      </div>
    </div>
  </template>
  <p v-if="error" class="error">{{ error }}</p>
  <button v-if="zoom" class="lightbox" @click="zoom = ''">
    <X />
    <img :src="zoom" alt="卡片大图" />
  </button>
</template>
