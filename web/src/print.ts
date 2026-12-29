import { state, api, report, type Row } from './core'
import QRCode from 'qrcode'
// 保留 73Desk 卡签编号的 Code 128 B/C 切换和校验算法。
const widths = [
  '212222',
  '222122',
  '222221',
  '121223',
  '121322',
  '131222',
  '122213',
  '122312',
  '132212',
  '221213',
  '221312',
  '231212',
  '112232',
  '122132',
  '122231',
  '113222',
  '123122',
  '123221',
  '223211',
  '221132',
  '221231',
  '213212',
  '223112',
  '312131',
  '311222',
  '321122',
  '321221',
  '312212',
  '322112',
  '322211',
  '212123',
  '212321',
  '232121',
  '111323',
  '131123',
  '131321',
  '112313',
  '132113',
  '132311',
  '211313',
  '231113',
  '231311',
  '112133',
  '112331',
  '132131',
  '113123',
  '113321',
  '133121',
  '313121',
  '211331',
  '231131',
  '213113',
  '213311',
  '213131',
  '311123',
  '311321',
  '331121',
  '312113',
  '312311',
  '332111',
  '314111',
  '221411',
  '431111',
  '111224',
  '111422',
  '121124',
  '121421',
  '141122',
  '141221',
  '112214',
  '112412',
  '122114',
  '122411',
  '142112',
  '142211',
  '241211',
  '221114',
  '413111',
  '241112',
  '134111',
  '111242',
  '121142',
  '121241',
  '114212',
  '124112',
  '124211',
  '411212',
  '421112',
  '421211',
  '212141',
  '214121',
  '412121',
  '111143',
  '111341',
  '131141',
  '114113',
  '114311',
  '411113',
  '411311',
  '113141',
  '114131',
  '311141',
  '411131',
  '211412',
  '211214',
  '211232',
  '2331112'
]

function code128Symbols(value: string) {
  if (!/^[\x20-\x7e]+$/.test(value)) throw new Error('编码包含条码无法表示的字符。')
  const symbols = [104]
  for (let index = 0; index < value.length; ) {
    const digits = /^\d+/.exec(value.slice(index))?.[0] || ''
    if (digits.length >= 4 && digits.length % 2 === 0) {
      if (index === 0) symbols[0] = 105
      else symbols.push(99)
      for (let n = 0; n < digits.length; n += 2) {
        symbols.push(Number(digits.slice(n, n + 2)))
      }
      index += digits.length
      if (index < value.length) symbols.push(100)
    } else {
      symbols.push(value.charCodeAt(index) - 32)
      index += 1
    }
  }
  let checksum = symbols[0]
  for (let i = 1; i < symbols.length; i++) checksum += i * symbols[i]
  return [...symbols, checksum % 103, 106]
}

export function barcode(code: string) {
  let x = 10
  let d = ''
  for (const symbol of code128Symbols(code)) {
    const pattern = widths[symbol]!
    for (let i = 0; i < pattern.length; i++) {
      const w = Number(pattern[i])
      if (i % 2 === 0) d += 'M' + x + ' 0h' + w + 'v40h-' + w + 'z'
      x += w
    }
  }
  return { view: '0 0 ' + (x + 10) + ' 40', d }
}
export async function preview(kind: string, ids: number[], batch_id?: number, extra: Row = {}) {
  try {
    const input = { kind, ids, batch_id }
    const job = await api(extra.confirm ? 'print/reissue' : 'print/preview', { ...input, ...extra })
    const items: Row[] = []
    for (const row of job.items) {
      const qr = await QRCode.toDataURL(row.code, { width: 250, margin: 2, errorCorrectionLevel: 'M' })
      items.push({ ...row, qr, bar: barcode(row.code) })
    }
    state.alerts = []
    state.print = { ...job, input, items }
  } catch (e) {
    report(e)
  }
}
