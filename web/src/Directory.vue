<script setup lang="ts">
import { ref, computed } from 'vue'
import { Search, ArrowUpRight, ExternalLink } from '@lucide/vue'
import catalog from './bureaus.json'
import regions from './districts.json'
import { open, type Row } from './core'
const tab = ref('global'),
  keyword = ref(''),
  series = ref('G'),
  status = ref(''),
  area = ref('')
const names: Row = {
  active: '受理',
  closed: '暂停或关闭',
  unavailable: '无卡局',
  verify: '需核实',
  redirect: '转交其他局'
}
const visible = computed(() => {
  const term = keyword.value.toUpperCase()
  return (catalog.bureaus as Row[]).filter((b) => {
    if (status.value && b.status !== status.value) return false
    if (!term) return true
    return (
      [b.entity, b.entity_zh, b.id, b.name, ...(b.prefixes || [])].join(' ').toUpperCase().includes(term) ||
      (b.patterns || []).some((p: string) => new RegExp(p, 'i').test(term))
    )
  })
})
const ranges = computed(() =>
  Object.entries(regions)
    .flatMap(([k, areas]) =>
      areas.flatMap((a) =>
        [5, 6].map((n) => ({
          zone: k,
          region: a[0],
          count: a[n - 3],
          start: 'B' + series.value + k + String(a[1])[0] + 'A'.repeat(n - 4),
          end: 'B' + series.value + k + String(a[1])[1] + 'Z'.repeat(n - 4)
        }))
      )
    )
    .filter((a) => !area.value || area.value === a.zone)
)
</script>
<template>
  <div class="page-head">
    <div>
      <h1>呼号与卡局</h1>
      <p class="sub">呼号分配与全球 QSL 卡片寄递参考</p>
    </div>
    <div class="switch">
      <button :class="{ on: tab === 'global' }" @click="tab = 'global'">全球卡局</button>
      <button :class="{ on: tab === 'cn' }" @click="tab = 'cn'">国内呼号</button>
    </div>
  </div>
  <template v-if="tab === 'global'">
    <div class="row">
      <span class="input-icon">
        <Search :size="16" />
        <input type="search" v-model.trim="keyword" placeholder="输入国家、协会、呼号或前缀" />
      </span>
      <select class="auto" aria-label="服务状态" v-model="status">
        <option value="">全部状态</option>
        <option v-for="(v, k) in names" :key="k" :value="k">{{ v }}</option>
      </select>
    </div>
    <p class="sub">
      找到 {{ visible.length }} 条 · 目录核对日期 {{ catalog.checked_at }}，寄送前请复核受理范围。
    </p>
    <div class="station-grid directory">
      <article class="panel pad stack" v-for="b in visible" :key="b.id">
        <div class="spread">
          <h2>
            {{ b.entity_zh || b.entity }}
            <small>{{ b.id }}</small>
          </h2>
          <span :class="['pill', b.status === 'active' ? 'approved' : 'cancelled']">{{ names[b.status] }}</span>
        </div>
        <b>{{ b.name }}</b>
        <p class="pre">{{ b.address || b.recipient || '暂无收件资料' }}</p>
        <small>{{ b.notes }}</small>
        <div class="spread">
          <a v-if="b.source" class="text-btn" target="_blank" rel="noopener noreferrer" :href="b.source">
            资料来源
            <ExternalLink :size="13" />
          </a>
          <button
            class="text-btn"
            v-if="b.address && b.status === 'active'"
            @click="open('new', { direction: 'out', recipient: b.recipient || b.name, address: b.address })"
          >
            用于发卡
            <ArrowUpRight :size="15" />
          </button>
        </div>
      </article>
    </div>
  </template>
  <article v-else class="panel pad stack">
    <div class="row">
      <label>
        电台序列
        <select v-model="series">
          <option v-for="x in 'GHIDABCEFKLR'" :key="x" :value="x">B{{ x }}</option>
        </select>
      </label>
      <label>
        分区
        <select v-model="area">
          <option value="">全部分区</option>
          <option v-for="x in Object.keys(regions)" :key="x" :value="x">{{ x }} 区</option>
        </select>
      </label>
    </div>
    <p class="sub">工业和信息化部令第 67 号附件 2</p>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>分区</th>
            <th>省级行政区</th>
            <th>起始呼号</th>
            <th>截止呼号</th>
            <th>数量</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="x in ranges" :key="x.start">
            <td>{{ x.zone }}</td>
            <td>{{ x.region }}</td>
            <td class="mono">{{ x.start }}</td>
            <td class="mono">{{ x.end }}</td>
            <td>{{ x.count }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </article>
</template>
