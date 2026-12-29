<script setup lang="ts">
import { onMounted, ref, computed } from 'vue'
import { Printer, Send, Plus, Trash2, Check, Search, ChevronRight } from '@lucide/vue'
import {
  active,
  api,
  close,
  newQso,
  open,
  refresh,
  state as s,
  stations,
  statusName,
  today,
  uid,
  useWork,
  notify,
  type Row
} from './core'
import Qso from './Qso.vue'
import { preview } from './print'
const view = s.drawer,
  props = s.drawerData
const m = ref<Row>({
  direction: 'in',
  quantity: 1,
  station_id: active.value[0]?.id || '',
  peer_call: '',
  card_date: today(),
  request_key: uid(),
  qsos: [newQso()],
  cards_each: 1,
  active: 1,
  sent_date: today(),
  ...props
})
const edit = ref(view !== 'card'),
  ready = ref(view !== 'card' && view !== 'batch'),
  send = ref(false),
  used = ref<number>(),
  duplicates = ref(false)
const { busy, run, error } = useWork()
const details = computed(() => view === 'card' && !edit.value)
onMounted(() => {
  if (!ready.value)
    run(async () => {
      m.value = await api((view === 'card' ? 'cards/' : 'labels/') + props.id)
      if (view === 'card' && !m.value.sent_date) m.value.sent_date = today()
      ready.value = true
    })
})
async function apply() {
  await run(async () => {
    const x = m.value
    if (view === 'station') {
      await api('stations' + (props.id ? '/' + props.id : ''), x, props.id ? 'PATCH' : 'POST')
      await stations()
      close()
      refresh()
      notify('台站已保存')
    } else if (view === 'new') {
      const card = await api('cards', x)
      refresh()
      open('card', card)
      notify('登记成功 · ' + card.code)
    } else if (view === 'reserve') {
      const batch = await api('labels', x)
      refresh()
      open('batch', batch)
      notify('标签编号已预留')
    } else if (view === 'batch') {
      if (!confirm('确认使用前 ' + used.value + ' 枚并释放余下编号？核销后将生成相应台账。')) return
      m.value = await api('labels/' + x.id + '/settle', { stamp: x.stamp, used: used.value })
      refresh()
      notify('批次核销成功')
    } else if (edit.value) {
      m.value = await api('cards/' + x.id, { ...x, duplicates_ok: duplicates.value }, 'PATCH')
      edit.value = false
      refresh()
      notify('卡片已保存')
    } else if (send.value) {
      await api('cards/' + x.id + '/send', x)
      m.value = await api('cards/' + x.id)
      send.value = false
      refresh()
      notify('已登记寄出')
    }
  })
}
function lookup() {
  run(async () => {
    const info = await api('qrz', { callsign: m.value.peer_call })
    Object.assign(m.value, info)
    notify('已带入地址，请逐项核对。')
  })
}
function sign() {
  if (confirm('确认对方已经收到卡片？'))
    run(async () => {
      await api('cards/' + props.id + '/sign', {})
      m.value = await api('cards/' + props.id)
      refresh()
      notify('已签收')
    })
}
function editEntry() {
  edit.value = true
  send.value = false
}
function startSend() {
  send.value = true
  m.value.sent_date = today()
}
</script>
<template>
  <div v-if="!ready" class="empty">{{ error || '正在读取…' }}</div>
  <form v-else class="stack entry" @submit.prevent="apply">
    <template v-if="view === 'station'">
      <label>
        本方台站呼号
        <input
          v-model.trim="m.callsign"
          :disabled="!!props.id"
          required
          maxlength="32"
          placeholder="请输入呼号"
          autocapitalize="characters"
        />
      </label>
      <label>
        台站名称
        <input v-model.trim="m.name" maxlength="80" placeholder="便于区分的台站名称" />
      </label>
      <label>
        备注
        <textarea v-model="m.notes" maxlength="500" rows="4"></textarea>
      </label>
      <label v-if="props.id" class="check">
        <input type="checkbox" v-model="m.active" :true-value="1" :false-value="0" />
        启用此台站
      </label>
    </template>
    <template v-else-if="view === 'batch'">
      <div class="summary">
        <div class="spread">
          <b>批次 #{{ m.id }}</b>
          <span class="pill">{{ m.used == null ? '待核销' : '已核销' }}</span>
        </div>
        <h2>{{ m.station_call }} → {{ m.peer_call }}</h2>
        <p>{{ m.card_date }} · 预留 {{ m.quantity }} 枚 · 每枚 {{ m.cards_each }} 张</p>
      </div>
      <template v-if="m.used == null">
        <button class="btn" type="button" @click="preview('reserved', [], m.id)">
          <Printer />
          打印本批次
        </button>
        <label>
          实际使用枚数
          <input
            v-model.number="used"
            type="number"
            min="0"
            :max="m.quantity"
            required
            placeholder="从第一枚起连续使用的数量"
          />
        </label>
        <div class="hint">核销前核对首尾编号。填 0 会释放整批编号。</div>
      </template>
      <div v-else class="hint">已使用 {{ m.used }} 枚，剩余 {{ m.quantity - m.used }} 枚已释放。</div>
      <div class="mini-list">
        <div v-for="item in m.items" :key="item.code">
          <span class="mono">#{{ item.position }}　{{ item.active_code || item.code }}</span>
          <span>
            {{
              item.active_code && item.active_code !== item.code
                ? '已换号'
                : item.state === 'reserved'
                  ? '预留'
                  : '已入账'
            }}
          </span>
        </div>
      </div>
    </template>
    <template v-else-if="!active.length && view !== 'card'">
      <div class="empty">
        还没有启用的托管台站。
        <button type="button" class="btn primary" @click="open('station')">添加台站</button>
      </div>
    </template>
    <template v-else>
      <template v-if="view === 'card'">
        <div class="summary">
          <div class="spread">
            <span>
              {{ m.station_call }} · {{ m.direction === 'in' ? '收卡' : '发卡' }} · {{ m.quantity }} 张
            </span>
            <span :class="['pill', m.status]">{{ statusName[m.status] }}</span>
          </div>
          <h2>{{ m.peer_call }}</h2>
          <p class="mono">{{ m.code }}</p>
          <small>登记日期 {{ m.card_date }}</small>
        </div>
        <div v-if="details" class="row wrap">
          <button type="button" class="btn small" @click="preview('card', [m.id])">
            <Printer />
            打印卡签
          </button>
          <button
            v-if="m.address && m.recipient"
            type="button"
            class="btn small"
            @click="preview('address', [m.id])"
          >
            打印地址签
          </button>
          <button
            v-if="['received', 'draft'].includes(m.status)"
            class="btn small"
            type="button"
            @click="editEntry"
          >
            编辑记录
          </button>
        </div>
      </template>
      <template v-else>
        <div class="switch wide">
          <button
            type="button"
            v-for="[id, title] in [
              ['in', '收卡'],
              ['out', '发卡']
            ]"
            :key="id"
            :class="{ on: m.direction === id }"
            @click="m.direction = id"
          >
            {{ title }}
          </button>
        </div>
        <div class="fields">
          <label>
            托管台站
            <select v-model="m.station_id" required>
              <option v-for="st in active" :key="st.id" :value="st.id">
                {{ st.callsign }} · {{ st.name }}
              </option>
            </select>
          </label>
          <label>
            对方呼号
            <input
              v-model.trim="m.peer_call"
              maxlength="32"
              required
              autocapitalize="characters"
              placeholder="含移动前后缀"
            />
          </label>
          <label>
            登记日期
            <input v-model="m.card_date" type="date" required />
          </label>
          <label>
            {{ view === 'reserve' ? '预留标签枚数' : '实体卡张数' }}
            <input
              v-model.number="m.quantity"
              type="number"
              required
              min="1"
              :max="view === 'reserve' ? 500 : 9999"
            />
          </label>
          <label v-if="view === 'reserve'">
            每枚对应卡片张数
            <input v-model.number="m.cards_each" required type="number" min="1" max="9999" />
          </label>
        </div>
      </template>
      <template v-if="view !== 'reserve'">
        <div class="spread">
          <h3>通联资料</h3>
          <button
            type="button"
            v-if="edit && m.qsos.length < 8"
            class="text-btn"
            @click="m.qsos.push(newQso())"
          >
            <Plus :size="15" />
            添加通联
          </button>
        </div>
        <section v-for="(q, i) in m.qsos" :key="i" class="qso-block">
          <div v-if="m.qsos.length > 1" class="spread">
            <b>QSO {{ Number(i) + 1 }}</b>
            <button type="button" v-if="edit" class="icon" aria-label="移除通联" @click="m.qsos.splice(i, 1)">
              <Trash2 :size="16" />
            </button>
          </div>
          <Qso v-if="edit" :row="q" />
          <div v-else class="fact-list">
            <span>
              UTC 日期
              <b>{{ q.qso_date || '—' }} {{ q.qso_time }}</b>
            </span>
            <span>
              波段 / 频率
              <b>{{ q.band || '—' }} {{ q.frequency ? q.frequency + ' MHz' : '' }}</b>
            </span>
            <span>
              模式
              <b>{{ q.mode || '—' }}</b>
            </span>
            <span>
              发出 / 收到
              <b>{{ q.rst_sent || '—' }} / {{ q.rst_received || '—' }}</b>
            </span>
            <span>
              回卡意愿
              <b>{{ q.reply || '—' }}</b>
            </span>
          </div>
        </section>
        <label v-if="edit && m.scan_imported" class="check">
          <input v-model="duplicates" type="checkbox" />
          已核对其他卡片中的疑似重复通联
        </label>
        <template v-if="m.direction === 'out' || m.address || m.recipient">
          <div class="spread">
            <h3>收件资料</h3>
            <button v-if="edit" type="button" class="text-btn" @click="lookup">
              <Search :size="15" />
              从 QRZ 查询
            </button>
          </div>
          <template v-if="edit">
            <div class="fields">
              <label>
                收件人
                <input v-model.trim="m.recipient" maxlength="80" />
              </label>
              <label>
                邮编
                <input v-model.trim="m.postal" maxlength="20" />
              </label>
            </div>
            <label>
              邮寄地址
              <textarea v-model="m.address" rows="3" maxlength="360"></textarea>
            </label>
          </template>
          <p v-else class="pre">
            {{ m.recipient || '未填写' }}　{{ m.postal }}
            <br />
            {{ m.address }}
          </p>
        </template>
      </template>
      <label v-if="edit">
        备注
        <textarea v-model="m.notes" maxlength="500" rows="2" placeholder="选填"></textarea>
      </label>
      <p class="pre" v-else-if="m.notes">{{ m.notes }}</p>
      <div v-if="details && m.status === 'draft' && !send" class="row">
        <button type="button" class="btn primary" @click="startSend">
          <Send />
          登记寄出
        </button>
      </div>
      <template v-if="send">
        <h3>寄送信息</h3>
        <div class="fields">
          <label>
            寄出日期
            <input type="date" v-model="m.sent_date" :max="today()" required />
          </label>
          <label>
            寄送方式
            <input required v-model.trim="m.carrier" placeholder="如 挂号信" />
          </label>
        </div>
        <label>
          运单号
          <input v-model.trim="m.tracking" />
        </label>
      </template>
      <section v-if="m.status === 'sent' || m.status === 'delivered'" class="hint">
        {{ m.sent_date }} · {{ m.carrier }}　{{ m.tracking }}
      </section>
      <button v-if="details && m.status === 'sent'" type="button" class="btn primary" @click="sign">
        <Check />
        确认签收
      </button>
    </template>
    <div
      class="form-footer"
      v-if="
        (view === 'batch' && m.used == null) ||
        view === 'station' ||
        (view === 'card' && (edit || send)) ||
        (active.length && ['new', 'reserve'].includes(view))
      "
    >
      <button type="button" class="btn" @click="close">取消</button>
      <button class="btn primary" :disabled="busy">
        {{
          busy
            ? '正在保存…'
            : view === 'station'
              ? '保存台站'
              : view === 'new'
                ? '确认登记'
                : view === 'reserve'
                  ? '生成预打印批次'
                  : view === 'batch'
                    ? '确认核销'
                    : send
                      ? '确认寄出'
                      : '保存修改'
        }}
      </button>
    </div>
  </form>
</template>
