<script setup lang="ts">
import { computed, onMounted, ref, reactive } from 'vue'
import {
  UserPlus,
  ChevronRight,
  ClipboardCheck,
  MailPlus,
  KeyRound,
  FileBadge,
  ArrowUpRight,
  ShieldCheck,
  MailCheck,
  UserRound,
  Check,
  Inbox
} from '@lucide/vue'
import {
  api,
  apiURL,
  notify,
  session,
  state as s,
  open,
  active,
  go,
  close,
  refresh,
  uid,
  statusName,
  roles,
  type Row,
  useWork,
  prettyTime
} from './core'
const props = defineProps<{ modal?: boolean }>(),
  p = s.drawerData
const view = props.modal ? s.drawer : s.page,
  tab = ref(s.filters.tab || 'items'),
  filter = ref(s.filters.status || 'pending'),
  file = ref<File>(),
  receipt = ref<Row>(),
  mailSent = ref(false)
const d = reactive<Row>({
  decision: 'approved',
  card_id: 0,
  station_id: active.value[0]?.id,
  quantity: 1,
  request_key: uid()
})
const result = ref<Row>({}),
  { busy, run, error } = useWork()
const member = computed(() => s.user || {})
const entries = computed(
  () => result.value.items?.filter((x: Row) => !filter.value || x.status === filter.value) || []
)
function load() {
  return run(async () => {
    if (['requests', 'mine', 'accounts'].includes(view)) result.value = await api(view)
    if (view === 'review') result.value = await api('requests/' + p.id)
  })
}
onMounted(load)
function post() {
  run(async () => {
    switch (view) {
      case 'account':
        await api('accounts', d)
        break
      case 'license':
        await api('members/' + p.id + '/review', d)
        break
      case 'review':
        await api('requests/' + p.id + '/review', d)
        break
      case 'password':
        await api('password', d)
        notify('密码已修改，请重新登录。')
        await session()
        return
      case 'apply': {
        const body = new FormData()
        for (const k of [
          'station_id',
          'quantity',
          'recipient',
          'address',
          'postal',
          'message',
          'band',
          'qso_date',
          'mode',
          'request_key'
        ])
          body.append(k, String(d[k] ?? ''))
        if (file.value) body.append('proof', file.value)
        await api('requests', body)
        notify('申请已提交，审核进度可在我的 QSL 查看。')
        await session()
        go('mine')
        return
      }
      case 'assist':
      case 'profile':
        receipt.value = await api('recovery/issue', {
          current_password: d.current_password,
          member_id: p.id,
          verified: d.verified
        })
        d.current_password = ''
        return
    }
    close()
    refresh()
    notify('操作成功')
  })
}
function toggle(u: Row) {
  if (!confirm((u.enabled ? '确认停用 ' : '确认启用 ') + u.display_name + '？')) return
  run(async () => {
    await api('accounts/' + u.id + '/toggle', { enabled: !u.enabled })
    refresh()
  })
}
function uploadProof() {
  if (!file.value) return
  const body = new FormData()
  body.append('proof', file.value)
  run(async () => {
    await api('mine/proof', body)
    file.value = undefined
    await session()
    refresh()
  }, '执照已提交，等待工作人员核验。')
}
function memberAction(kind: string, id: number) {
  if (!confirm(kind === 'requests' ? '确认撤回本次申请？' : '确认本人已经收到这张卡片？')) return
  run(async () => {
    await api(kind + '/' + id + (kind === 'requests' ? '/cancel' : '/sign'), {})
    refresh()
  })
}
function bind() {
  run(async () => {
    if (!mailSent.value) {
      await api('email/request', d)
      mailSent.value = true
      notify('验证码已发送。')
    } else {
      await api('email/confirm', d)
      await session()
      notify('找回邮箱已验证。')
      refresh()
    }
  })
}
</script>
<template>
  <template v-if="view === 'accounts'">
    <div class="page-head">
      <div>
        <h1>账号管理</h1>
        <p class="sub">管理员、工作人员与个人申请账号分开管理</p>
      </div>
      <button class="btn primary" @click="open('account')">
        <UserPlus />
        新增工作人员
      </button>
    </div>
    <section class="panel">
      <div class="panel-head"><h2>工作人员</h2></div>
      <div class="mini-list inset">
        <div v-for="u in result.staff" :key="u.id">
          <div class="person">
            <span class="avatar">{{ u.display_name?.slice(0, 1) }}</span>
            <div>
              <b>{{ u.display_name }}</b>
              <small>@{{ u.username }} · {{ roles[u.role] }}</small>
            </div>
          </div>
          <div class="row">
            <span class="pill" :class="u.enabled ? 'approved' : 'cancelled'">
              {{ u.enabled ? '已启用' : '已停用' }}
            </span>
            <button v-if="u.role === 'operator'" class="btn small" @click="toggle(u)">
              {{ u.enabled ? '停用' : '启用' }}
            </button>
          </div>
        </div>
      </div>
    </section>
    <section class="panel">
      <div class="panel-head">
        <h2>个人账号</h2>
        <small>{{ result.members?.length || 0 }} 个账号</small>
      </div>
      <div v-if="result.members?.length" class="mini-list inset">
        <div v-for="u in result.members" :key="u.id">
          <div>
            <b>{{ u.callsign }}</b>
            <small>@{{ u.username }}</small>
          </div>
          <div class="row">
            <span :class="['pill', u.status]">{{ statusName[u.status] }}</span>
            <button v-if="u.status === 'approved' && u.mime" class="btn small" @click="open('assist', u)">
              协助找回
            </button>
          </div>
        </div>
      </div>
      <div v-else class="empty">
        <UserRound />
        暂无个人账号
      </div>
    </section>
  </template>
  <template v-else-if="view === 'requests'">
    <div class="page-head">
      <div>
        <h1>申请审核</h1>
        <p class="sub">核对执照呼号后，将申请关联到发卡台账。</p>
      </div>
      <div class="switch">
        <button :class="{ on: tab === 'items' }" @click="tab = 'items'">卡片申请</button>
        <button :class="{ on: tab === 'licenses' }" @click="tab = 'licenses'">
          执照核验 {{ result.members?.length || 0 }}
        </button>
      </div>
    </div>
    <section v-if="tab === 'licenses'" class="panel">
      <div class="panel-head"><h2>待核验执照</h2></div>
      <div v-if="result.members?.length" class="mini-list inset">
        <button v-for="u in result.members" :key="u.id" @click="open('license', u)">
          <span>
            <b>{{ u.callsign }}　@{{ u.username }}</b>
            <small>{{ u.created_at }}</small>
          </span>
          <span class="text-btn">
            核验执照
            <ChevronRight :size="16" />
          </span>
        </button>
      </div>
      <div v-else class="empty">
        <ShieldCheck />
        暂无待核验执照
      </div>
    </section>
    <section v-else class="panel">
      <div class="panel-head">
        <h2>卡片申请</h2>
        <select aria-label="申请状态" v-model="filter" class="auto">
          <option value="">全部状态</option>
          <option v-for="id in ['pending', 'approved', 'rejected', 'cancelled']" :key="id" :value="id">
            {{ statusName[id] }}
          </option>
        </select>
      </div>
      <div v-if="entries.length" class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>申请呼号</th>
              <th>申请台站</th>
              <th>数量</th>
              <th>呼号核验</th>
              <th>申请时间</th>
              <th>申请状态</th>
              <th />
            </tr>
          </thead>
          <tbody>
            <tr v-for="x in entries" :key="x.id" @click="open('review', x)">
              <td>
                <button class="call">{{ x.peer_call }}</button>
              </td>
              <td>{{ x.station_call }}</td>
              <td>{{ x.quantity }} 张</td>
              <td>
                <span :class="['pill', x.verified]">{{ statusName[x.verified] }}</span>
              </td>
              <td>{{ x.created_at }}</td>
              <td>
                <span :class="['pill', x.status]">{{ statusName[x.status] }}</span>
              </td>
              <td><ChevronRight :size="16" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="empty">
        <ClipboardCheck />
        {{ busy ? '正在加载…' : '没有符合条件的申请' }}
      </div>
    </section>
  </template>
  <template v-else-if="view === 'mine'">
    <div class="page-head">
      <div>
        <h1>我的 QSL</h1>
        <p class="sub">{{ member.callsign }} · 呼号{{ statusName[member.status] }}</p>
      </div>
      <button class="btn primary" @click="go('apply')">
        <MailPlus />
        申请卡片
      </button>
    </div>
    <div v-if="member.status !== 'approved'" class="hint warn">
      {{
        member.reason || (!member.mime ? '可先提交电台执照，也可以在首次申请时上传。' : '电台执照正在审核中。')
      }}
      呼号核准后即可查看本人的历史通联。
    </div>
    <form
      v-if="member.status === 'rejected' || (member.status === 'pending' && !member.mime)"
      class="panel pad stack form-panel"
      @submit.prevent="uploadProof"
    >
      <label>
        本人电台执照 · JPG、PNG 或 PDF，最多 6 MB
        <input
          type="file"
          required
          accept=".jpg,.jpeg,.png,.pdf"
          @change="file = ($event.target as HTMLInputElement).files?.[0]"
        />
      </label>
      <div>
        <button class="btn primary" :disabled="busy || !file">
          <FileBadge />
          {{ member.status === 'rejected' ? '重新提交执照' : '提交执照核验' }}
        </button>
      </div>
    </form>
    <section class="panel">
      <div class="panel-head"><h2>申请进度</h2></div>
      <div v-if="result.requests?.length" class="mini-list inset">
        <div v-for="item in result.requests" :key="item.id">
          <div>
            <b>{{ item.station_call }} · {{ item.quantity }} 张</b>
            <small>{{ item.created_at }}　{{ item.reason }}</small>
          </div>
          <div class="row">
            <span :class="['pill', item.status]">{{ statusName[item.status] }}</span>
            <span v-if="item.card_state" :class="['pill', item.card_state]">
              {{ statusName[item.card_state] }}
            </span>
            <button
              v-if="item.status === 'pending'"
              class="btn small"
              @click="memberAction('requests', item.id)"
            >
              撤回
            </button>
          </div>
        </div>
      </div>
      <div v-else class="empty compact">
        <MailPlus />
        还没有申请记录
      </div>
    </section>
    <section class="panel">
      <div class="panel-head"><h2>本人的收发记录</h2></div>
      <div v-if="result.cards?.length" class="mini-list inset">
        <div v-for="x in result.cards" :key="x.id">
          <div>
            <b>{{ x.station_call }} · {{ x.code }}</b>
            <small>
              {{ x.qso_date || x.card_date }}　{{ x.band }} {{ x.mode }}　{{ x.carrier }} {{ x.tracking }}
            </small>
          </div>
          <div class="row">
            <span :class="['pill', x.status]">{{ statusName[x.status] }}</span>
            <button v-if="x.status === 'sent'" class="btn small" @click="memberAction('cards', x.id)">
              确认签收
            </button>
          </div>
        </div>
      </div>
      <div v-else class="empty compact">
        <Inbox />
        尚无可见台账
      </div>
    </section>
  </template>
  <template v-else-if="view === 'apply'">
    <div class="page-head">
      <div>
        <h1>申请卡片</h1>
        <p class="sub">为 {{ member.callsign }} 提交 QSL 寄送申请</p>
      </div>
    </div>
    <form v-if="active.length" class="panel pad stack form-panel" @submit.prevent="post">
      <div class="fields">
        <label>
          通联台站
          <select v-model="d.station_id" required>
            <option v-for="st in active" :key="st.id" :value="st.id">{{ st.callsign }} {{ st.name }}</option>
          </select>
        </label>
        <label>
          数量
          <input type="number" v-model.number="d.quantity" min="1" max="9999" required />
        </label>
        <label>
          通联日期 · UTC
          <input type="date" v-model="d.qso_date" />
        </label>
        <label>
          波段
          <input v-model="d.band" placeholder="20m" />
        </label>
        <label>
          模式
          <input v-model="d.mode" placeholder="FT8" />
        </label>
        <label>
          收件人
          <input v-model="d.recipient" required maxlength="80" />
        </label>
        <label>
          邮编
          <input v-model="d.postal" maxlength="20" />
        </label>
      </div>
      <label>
        收件地址
        <textarea required v-model="d.address" maxlength="360" />
      </label>
      <label>
        留言
        <textarea v-model="d.message" maxlength="300" />
      </label>
      <label v-if="member.status === 'rejected' || (member.status === 'pending' && !member.mime)">
        电台执照 · JPG、PNG 或 PDF，最多 6 MB
        <input
          required
          type="file"
          accept=".jpg,.jpeg,.png,.pdf"
          @change="file = ($event.target as HTMLInputElement).files?.[0]"
        />
      </label>
      <button class="btn primary" :disabled="busy">提交申请</button>
    </form>
    <div v-else class="panel empty">
      <MailPlus />
      当前没有开放申请的台站
    </div>
  </template>
  <template v-else-if="view === 'review' || view === 'license'">
    <div class="stack">
      <div class="summary">
        <h2>{{ p.callsign || p.peer_call }}</h2>
        <p>@{{ p.username }} · {{ p.created_at }}</p>
      </div>
      <a
        v-if="p.mime"
        target="_blank"
        rel="noopener"
        class="btn"
        :href="apiURL('members/' + (p.member_id || p.id) + '/proof')"
      >
        <FileBadge />
        查看电台执照
        <ArrowUpRight />
      </a>
      <template v-if="view === 'review'">
        <div class="fact-list">
          <span>
            台站
            <b>{{ p.station_call }}</b>
          </span>
          <span>
            数量
            <b>{{ p.quantity }}</b>
          </span>
          <span>
            日期
            <b>{{ p.qso_date || '—' }}</b>
          </span>
          <span>
            波段 / 模式
            <b>{{ p.band }} {{ p.mode }}</b>
          </span>
        </div>
        <p class="pre">
          {{ p.recipient }} · {{ p.postal }}
          <br />
          {{ p.address }}
        </p>
        <p>{{ p.message }}</p>
        <div v-if="p.status !== 'pending'" class="hint">
          {{ statusName[p.status] }} · {{ p.reason }}
          <button v-if="p.card_id" class="text-btn" @click="open('card', { id: p.card_id })">关联台账</button>
        </div>
        <div v-else-if="p.verified !== 'approved'" class="hint warn">
          请先核准呼号。
          <button
            v-if="p.mime && p.verified === 'pending'"
            class="text-btn"
            @click="open('license', { ...p, id: p.member_id, callsign: p.peer_call })"
          >
            核验执照
          </button>
        </div>
      </template>
      <form v-if="view === 'license' || p.status === 'pending'" @submit.prevent="post" class="stack">
        <label>
          审核决定
          <select v-model="d.decision">
            <option value="approved">通过</option>
            <option value="rejected">退回</option>
          </select>
        </label>
        <label v-if="d.decision === 'rejected'">
          退回原因
          <textarea v-model.trim="d.reason" required maxlength="240" />
        </label>
        <label v-else-if="view === 'review'">
          发卡台账
          <select v-model="d.card_id">
            <option :value="0">新建待寄记录</option>
            <option v-for="x in result.candidates" :key="x.id" :value="x.id">
              {{ x.code }} · {{ x.quantity }} 张
            </option>
          </select>
        </label>
        <label class="check">
          <input type="checkbox" required />
          我已核对呼号和申请资料
        </label>
        <button
          class="btn primary"
          :disabled="busy || (view === 'review' && p.verified !== 'approved' && d.decision === 'approved')"
        >
          确认审核
        </button>
      </form>
    </div>
  </template>
  <template v-else-if="view === 'profile' || view === 'assist'">
    <div class="page-head" v-if="view === 'profile'">
      <h1>个人设置</h1>
      <button class="btn" @click="open('password')">修改密码</button>
    </div>
    <form v-if="view === 'profile'" class="panel stack pad form-panel" @submit.prevent="bind">
      <h2>找回邮箱</h2>
      <p class="sub">当前验证邮箱　{{ member.recovery_email || '未绑定' }}</p>
      <template v-if="!mailSent">
        <label>
          当前密码
          <input type="password" v-model="d.current_password" required autocomplete="current-password" />
        </label>
        <label>
          电子邮箱
          <input type="email" v-model="d.email" required />
        </label>
      </template>
      <label v-else>
        验证码
        <input v-model="d.code" required autocomplete="one-time-code" />
      </label>
      <button class="btn" :disabled="busy">
        <MailCheck />
        {{ mailSent ? '确认绑定' : '发送验证邮件' }}
      </button>
    </form>
    <form @submit.prevent="post" :class="['stack', { 'panel pad form-panel': view === 'profile' }]">
      <h2>{{ view === 'profile' ? '备用恢复码' : p.callsign + ' · 协助找回' }}</h2>
      <template v-if="receipt">
        <div class="hint">
          <strong class="mono">{{ receipt.code }}</strong>
          <p>有效期至 {{ prettyTime(receipt.expires) }}。此码只展示一次，请妥善保存。</p>
        </div>
      </template>
      <template v-else>
        <p class="sub">
          {{
            view === 'profile' ? '有效期 90 天，重新签发后旧码作废。' : '仅通过可信渠道交付，15 分钟内有效。'
          }}
        </p>
        <label v-if="view === 'assist'" class="check">
          <input v-model="d.verified" type="checkbox" required />
          已通过原可信渠道核实执照与账号持有人身份
        </label>
        <label>
          当前密码
          <input type="password" v-model="d.current_password" autocomplete="current-password" required />
        </label>
        <button class="btn" :disabled="busy">
          <KeyRound />
          签发恢复码
        </button>
      </template>
    </form>
  </template>
  <form v-else class="stack" @submit.prevent="post">
    <template v-if="view === 'account'">
      <label>
        登录名
        <input v-model.trim="d.username" required maxlength="32" />
      </label>
      <label>
        显示名称
        <input v-model.trim="d.display_name" maxlength="60" required />
      </label>
    </template>
    <label v-else>
      当前密码
      <input v-model="d.current_password" type="password" autocomplete="current-password" required />
    </label>
    <label>
      新密码
      <input
        v-model="d.password"
        type="password"
        autocomplete="new-password"
        required
        placeholder="至少 10 个字符"
      />
    </label>
    <button class="btn primary" :disabled="busy">{{ view === 'account' ? '创建账号' : '保存新密码' }}</button>
  </form>
</template>
