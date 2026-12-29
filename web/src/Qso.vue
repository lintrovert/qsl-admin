<script setup lang="ts">
import { computed } from 'vue'
import { active, type Row } from './core'
const p = defineProps<{ row: Row; scan?: boolean }>()
const mainFields = [
  ['qso_date', '通联日期 · UTC', 'date'],
  ['qso_time', '时间 · UTC', 'time'],
  ['frequency', '频率 · MHz', 'text'],
  ['band', '波段', 'text'],
  ['mode', '模式', 'text'],
  ['rst_sent', '本方发出', 'text'],
  ['rst_received', '本方收到', 'text']
]
const example: Row = { band: '20m', frequency: '14.074', mode: 'FT8', rst_sent: '-05', rst_received: '+01' }
function unsure(k: string) {
  return p.row.uncertain?.includes(k)
}
</script>
<template>
  <div class="qso-grid">
    <template v-if="scan">
      <label :class="{ uncertain: unsure('station_call') || !row.station_id }">
        本方台站
        <select v-model="row.station_id">
          <option :value="undefined">请核对 {{ row.station_call || '' }}</option>
          <option v-for="st in active" :key="st.id" :value="st.id">{{ st.callsign }}</option>
        </select>
      </label>
      <label :class="{ uncertain: unsure('peer_call') }">
        对方呼号
        <input v-model.trim="row.peer_call" maxlength="32" placeholder="对方呼号" autocapitalize="characters" />
      </label>
    </template>
    <label v-for="[key, label, type] in mainFields" :key="key" :class="{ uncertain: unsure(key) }">
      {{ label }}
      <input v-model.trim="row[key]" :type="type" :placeholder="example[key]" maxlength="32" />
    </label>
    <label :class="{ uncertain: unsure('reply') }">
      回卡意愿
      <select v-model="row.reply">
        <option value="">未标明</option>
        <option value="PLS">PLS · 请求回卡</option>
        <option value="TNX">TNX · 感谢来卡</option>
      </select>
    </label>
  </div>
</template>
