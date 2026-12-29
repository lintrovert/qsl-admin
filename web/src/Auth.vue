<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import {
  ArrowRight,
  Eye,
  EyeOff,
  UserRound,
  LockKeyhole,
  Smartphone,
  ArrowLeft,
  Database as ServerIcon
} from '@lucide/vue'
import Brand from './Brand.vue'
import SignalArt from './SignalArt.vue'
import { state as s, useWork, session, open, api, notify, standalone } from './core'
import Storage from './Storage.vue'
const mode = ref(s.setup ? 'setup' : 'login'),
  user = reactive({ username: '', password: '', callsign: '', display_name: '', email: '', code: '' }),
  show = ref(false),
  file = ref<File>(),
  db = ref(false)
const { run, busy, error } = useWork()
const title = computed(() =>
  mode.value === 'login'
    ? '用户登录'
    : mode.value === 'setup'
      ? '创建管理员'
      : mode.value === 'join'
        ? '注册个人账号'
        : '找回密码'
)
function change(m: string) {
  mode.value = m
  user.password = ''
  error.value = ''
  show.value = false
}

async function submit() {
  await run(async () => {
    if (mode.value === 'join') {
      const fd = new FormData()
      fd.append('username', user.username)
      fd.append('password', user.password)
      fd.append('callsign', user.callsign)
      if (file.value) fd.append('proof', file.value)
      await api('register', fd)
    } else if (mode.value === 'reset') {
      await api('recovery/reset', { username: user.username, code: user.code, password: user.password })
      notify('重设成功，请使用新密码登录。')
      change('login')
      return
    } else if (mode.value === 'setup')
      await api('setup', { username: user.username, password: user.password, display_name: user.display_name })
    else await api('login', { username: user.username, password: user.password })
    await session()
  })
}
</script>
<template>
  <section class="login-shell">
    <div class="login-card">
      <div class="postcard">
        <SignalArt />
        <Brand />
        <div class="slogan">
          <h1>
            电波有信
            <span>。</span>
          </h1>
          <p>让每一次通联，都有回音。</p>
        </div>
        <div class="bottom-stamp">
          <div class="dial">
            <i v-for="i in 81" :key="i" :class="{ tall: i % 10 === 1, mid: i % 5 === 1, orange: i === 34 }"></i>
          </div>
          <div class="numbers">
            <span v-for="n in ['7.0', '7.1', '7.2', '7.3']" :key="n">{{ n }}</span>
            <b>MHz</b>
          </div>
          <div class="art-foot">
            <span>AMATEUR RADIO</span>
            <span>QSL &nbsp; / &nbsp; 73</span>
          </div>
        </div>
      </div>
      <section class="auth-side">
        <Brand class="mobile-logo" />
        <div class="auth-panel">
          <template v-if="db">
            <button class="text-btn" @click="db = false">
              <ArrowLeft :size="16" />
              返回初始化
            </button>
            <Storage initial @done="db = false" />
          </template>
          <template v-else>
            <div class="eyebrow">
              <span></span>
              73DESK &nbsp; / &nbsp; QSL
            </div>
            <h2>{{ title }}</h2>
            <p v-if="mode === 'login'" class="subtitle">登录 73Desk，管理你的 QSL 卡片</p>
            <p v-else-if="mode === 'setup'" class="subtitle">首次使用请在服务器本机创建管理员。</p>
            <p v-else-if="mode === 'join'" class="subtitle">用你的电台呼号申请卡片并查询寄送进度。</p>

            <form class="stack" @submit.prevent="submit">
              <button v-if="mode === 'setup' && s.local" type="button" class="btn subtle" @click="db = true">
                <ServerIcon />
                配置数据库 · 默认 SQLite
              </button>
              <label v-if="mode === 'setup'">
                显示名称
                <input v-model.trim="user.display_name" required maxlength="60" placeholder="管理员名称" />
              </label>
              <label>
                登录名
                <span class="input-icon">
                  <UserRound :size="17" />
                  <input
                    v-model.trim="user.username"
                    required
                    autocomplete="username"
                    maxlength="32"
                    placeholder="请输入登录名"
                  />
                </span>
              </label>
              <label v-if="mode === 'join'">
                电台呼号
                <input
                  v-model.trim="user.callsign"
                  required
                  placeholder="如 TEST1A"
                  autocapitalize="characters"
                />
              </label>
              <label v-if="mode === 'join'">
                电台执照（可后补）
                <input
                  type="file"
                  accept="image/jpeg,image/png,application/pdf"
                  @change="file = ($event.target as HTMLInputElement).files?.[0]"
                />
              </label>
              <template v-if="mode === 'reset'">
                <label>
                  已验证邮箱（使用备用码可跳过）
                  <div class="row">
                    <input v-model.trim="user.email" type="email" />
                    <button
                      type="button"
                      class="btn"
                      @click="
                        run(async () => {
                          await api('recovery/mail', { username: user.username, email: user.email })
                        }, '若账号和邮箱匹配，请查看恢复邮件。')
                      "
                    >
                      获取验证码
                    </button>
                  </div>
                </label>
                <label>
                  恢复码或验证码
                  <input v-model.trim="user.code" required autocomplete="one-time-code" />
                </label>
              </template>
              <label>
                <span class="spread">
                  {{ mode === 'reset' ? '新密码' : '密码' }}
                  <button v-if="mode === 'login'" type="button" class="text-btn" @click="change('reset')">
                    忘记密码？
                  </button>
                </span>
                <span class="input-icon">
                  <LockKeyhole :size="17" />
                  <input
                    v-model="user.password"
                    :type="show ? 'text' : 'password'"
                    :autocomplete="mode === 'login' ? 'current-password' : 'new-password'"
                    required
                    :placeholder="mode === 'login' ? '请输入密码' : '至少 10 个字符'"
                  />
                  <button type="button" class="icon" aria-label="切换密码可见性" @click="show = !show">
                    <component :is="show ? EyeOff : Eye" :size="18" />
                  </button>
                </span>
              </label>
              <small v-if="error" class="error">{{ error }}</small>
              <button class="btn primary hero-btn" :disabled="busy || (mode === 'setup' && !s.local)">
                {{ busy ? '正在处理…' : mode === 'login' ? '登录' : mode === 'reset' ? '重设密码' : title }}
                <ArrowRight :size="18" />
              </button>
            </form>
            <div v-if="mode === 'login' && s.demo" class="hint demo-buttons">
              本机演示账号 demo / member
              <br />
              演示密码　73Desk-demo!
            </div>
            <div class="auth-secondary" v-if="mode === 'login'">
              还没有个人账号？
              <button class="text-btn" @click="change('join')">注册个人账号</button>
            </div>
            <button v-else-if="mode !== 'setup'" class="text-btn" @click="change('login')">
              <ArrowLeft :size="15" />
              返回登录
            </button>
          </template>
        </div>
        <footer class="auth-foot">
          <span>73Desk · {{ s.version }}</span>
          <button v-if="!standalone" @click="open('install')">
            <Smartphone :size="15" />
            添加到主屏幕
          </button>
        </footer>
      </section>
    </div>
  </section>
</template>
