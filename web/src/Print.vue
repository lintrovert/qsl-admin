<script setup lang="ts">
import { onMounted, onUnmounted, ref, computed, nextTick } from 'vue'
import { Printer, RefreshCw, X } from '@lucide/vue'
import { api, report, state, uid, notify, refresh } from './core'
import { preview } from './print'
const job = computed(() => state.print!),
  address = computed(() => job.value.kind === 'address'),
  paper = ref(address.value ? '100mm 70mm' : '90mm 50mm')
const [width, height] = paper.value.split(' ')
const rule = document.createElement('style'),
  busy = ref(false)
function updatePaper() {
  rule.textContent = '@media print {@page { size:' + paper.value + '; margin:0}}'
}
onMounted(() => {
  document.head.appendChild(rule)
  updatePaper()
})
onUnmounted(() => rule.remove())
const reprintKey = ref(uid())
async function reissue() {
  if (!confirm('换号后原有纸质标签将立即失效。只想再打印一次时，请选取消后直接打印。确定换号？')) return
  busy.value = true
  await preview(job.value.input.kind, job.value.input.ids, job.value.input.batch_id, {
    stamp: job.value.stamp,
    confirm: true,
    request_key: reprintKey.value
  })
  busy.value = false
  reprintKey.value = uid()
  state.drawer = ''
  refresh()
}
async function print() {
  try {
    const check = await api('print/preview', job.value.input)
    if (check.stamp !== job.value.stamp) {
      notify('记录已修改，请重新预览后打印。', true)
      return
    }
    await nextTick()
    if (
      [...document.querySelectorAll<HTMLElement>('.paper')].some(
        (el) => el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1
      )
    ) {
      notify('标签内容超出纸张，请放大纸型或精简地址。', true)
      return
    }
    window.print()
  } catch (e) {
    report(e)
  }
}
</script>
<template>
  <Teleport to="body">
    <div id="print-view">
      <div class="print-options">
        <b>{{ address ? '地址签' : '卡签' }}预览 · {{ job.items.length }} 枚</b>
        <select v-model="paper" aria-label="标签纸型" @change="updatePaper">
          <option v-if="!address" value="90mm 50mm">90 × 50 mm</option>
          <option value="100mm 70mm">100 × 70 mm</option>
          <option value="100mm 100mm">100 × 100 mm</option>
        </select>
        <button class="btn" :disabled="busy" @click="reissue">
          <RefreshCw />
          换号重印
        </button>
        <button class="btn primary" :disabled="busy" @click="print">
          <Printer />
          打印
        </button>
        <button class="icon" aria-label="关闭预览" @click="state.print = null"><X /></button>
      </div>
      <p>按实际大小 100% 打印。同号补打直接点打印，换号会作废旧签。</p>
      <div
        v-for="r in job.items"
        :key="r.code"
        class="paper"
        :style="{ width: paper.split(' ')[0], height: paper.split(' ')[1] }"
      >
        <section>
          <b v-if="address">{{ r.recipient }}　{{ r.postal }}</b>
          <b v-else>{{ r.peer_call }}</b>
          <div v-if="address" class="address">{{ r.address }}</div>
          <p>{{ r.station_call }} · {{ r.direction === 'in' ? '收卡' : '发卡' }} · {{ r.quantity }} 张</p>
          <p v-if="!address">{{ r.card_date }}　{{ r.band }} {{ r.mode }}</p>
        </section>
        <img :src="r.qr" alt="卡签二维码" />
        <svg
          :viewBox="r.bar.view"
          preserveAspectRatio="none"
          shape-rendering="crispEdges"
          aria-label="Code 128"
        >
          <path :d="r.bar.d" />
        </svg>
        <strong>{{ r.code }}</strong>
      </div>
    </div>
  </Teleport>
</template>
