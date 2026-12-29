<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, state as s, type Row, useWork } from './core'
import { MailCheck, Save } from '@lucide/vue'
const data = ref<Row>(),
  to = ref(''),
  { busy, run, error } = useWork()
async function load() {
  data.value = await api('connections')
}
onMounted(() => run(load))
function save(type: string) {
  run(
    async () => {
      await api('connections/' + type, type === 'test' ? { to: to.value } : data.value![type])
      if (type !== 'test') await load()
    },
    type === 'test' ? 'SMTP 已接受测试邮件。' : '已保存配置。'
  )
}
</script>
<template>
  <div v-if="data" class="desk-grid settings-content">
    <form class="panel pad stack" @submit.prevent="save('smtp')">
      <div class="spread">
        <h2>SMTP 发信</h2>
        <label class="check">
          <input v-model="data.smtp.enabled" type="checkbox" />
          启用发信
        </label>
      </div>
      <p class="sub">用于个人邮箱验证和密码找回，授权码加密保存。</p>
      <div class="fields">
        <label>
          服务器
          <input v-model="data.smtp.host" required />
        </label>
        <label>
          端口
          <input v-model.number="data.smtp.port" type="number" required min="1" max="65535" />
        </label>
        <label>
          连接方式
          <select v-model="data.smtp.encryption">
            <option value="tls">STARTTLS</option>
            <option value="ssl">SSL / TLS</option>
            <option value="none">本机明文测试</option>
          </select>
        </label>
        <label class="check">
          <input v-model="data.smtp.auth" type="checkbox" />
          身份认证
        </label>
        <template v-if="data.smtp.auth">
          <label>
            认证账号
            <input v-model="data.smtp.username" required autocomplete="off" />
          </label>
          <label>
            授权码
            <input
              type="password"
              autocomplete="new-password"
              v-model="data.smtp.password"
              :placeholder="data.smtp.saved ? '已保存，留空保留' : ''"
            />
          </label>
        </template>
        <label>
          发信地址
          <input type="email" v-model="data.smtp.from_address" required />
        </label>
        <label>
          发件人名称
          <input v-model.trim="data.smtp.from_name" />
        </label>
        <label>
          回复邮箱
          <input type="email" v-model="data.smtp.reply_to" />
        </label>
      </div>
      <div>
        <button class="btn primary" :disabled="busy || s.demo">
          <Save />
          保存邮件设置
        </button>
      </div>
      <hr />
      <label>
        发送测试邮件
        <input type="email" v-model.trim="to" placeholder="接收测试邮件的地址" />
      </label>
      <div>
        <button class="btn" type="button" :disabled="!to || busy || s.demo" @click="save('test')">
          <MailCheck />
          用已保存的配置发送
        </button>
      </div>
    </form>
    <div class="stack">
      <form class="panel pad stack" @submit.prevent="save('qrz')">
        <h2>QRZ.COM 地址查询</h2>
        <p class="sub">使用具有 XML 服务权限的账号，发卡时可查询对方公开的收件资料。</p>
        <label>
          账号
          <input autocomplete="off" v-model="data.qrz.username" :disabled="data.qrz.env" />
        </label>
        <label>
          密码
          <input
            type="password"
            autocomplete="new-password"
            v-model="data.qrz.password"
            :disabled="data.qrz.env"
            :placeholder="data.qrz.saved ? '已保存，留空保留' : ''"
          />
        </label>
        <button class="btn" :disabled="data.qrz.env || busy || s.demo">
          {{ data.qrz.env ? '由服务器环境管理' : '保存地址查询设置' }}
        </button>
      </form>
    </div>
  </div>
  <p v-if="error" class="error">{{ error }}</p>
</template>
