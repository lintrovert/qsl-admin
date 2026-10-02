(() => {
  'use strict';

  const svgNamespace = 'http://www.w3.org/2000/svg';
  // ISO/IEC 15417 symbol widths, alternating bars and spaces. The stop symbol has seven elements.
  const widths = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232', '2331112'
  ];

  function code128Symbols(value) {
    if (!/^[\x20-\x7e]+$/.test(value)) throw new Error('编码包含条码无法表示的字符。');
    const symbols = [104]; // Start B
    for (let index = 0; index < value.length;) {
      const digits = /^\d+/.exec(value.slice(index))?.[0] || '';
      if (digits.length >= 4 && digits.length % 2 === 0) {
        if (index === 0) symbols[0] = 105; // Start C
        else symbols.push(99); // Switch B to C for numeric pairs.
        for (let n = 0; n < digits.length; n += 2) {
          symbols.push(Number(digits.slice(n, n + 2)));
        }
        index += digits.length;
        if (index < value.length) symbols.push(100); // Return to B.
      } else {
        symbols.push(value.charCodeAt(index) - 32);
        index += 1;
      }
    }
    let checksum = symbols[0];
    for (let i = 1; i < symbols.length; i++) checksum += i * symbols[i];
    return [...symbols, checksum % 103, 106];
  }

  function makeSvg(viewWidth, viewHeight, name, className) {
    const svg = document.createElementNS(svgNamespace, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + viewWidth + ' ' + viewHeight);
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', name);
    svg.setAttribute('class', className);
    svg.setAttribute('shape-rendering', 'crispEdges');
    const white = document.createElementNS(svgNamespace, 'rect');
    white.setAttribute('width', '100%');
    white.setAttribute('height', '100%');
    white.setAttribute('fill', '#fff');
    svg.append(white);
    return svg;
  }

  function addInk(svg, commands) {
    const path = document.createElementNS(svgNamespace, 'path');
    path.setAttribute('fill', '#000');
    path.setAttribute('d', commands.join(''));
    svg.append(path);
  }

  function linearBarcode(value, availableMm, compactPaper) {
    const quiet = 10;
    let x = quiet;
    const lines = [];
    for (const symbol of code128Symbols(value)) {
      const pattern = widths[symbol];
      for (let i = 0; i < pattern.length; i++) {
        const width = Number(pattern[i]);
        if (i % 2 === 0) lines.push('M' + x + ' 0h' + width + 'v1h-' + width + 'z');
        x += width;
      }
    }
    const modules = x + quiet;
    const svg = makeSvg(modules, 1, 'Code 128 条码 ' + value, 'qsl-linear');
    // 203 dpi heads commonly print 8 dots/mm. Prefer three dots per module, then two.
    const pitches = compactPaper ? [.254, 25.4 * 2 / 300] : [.375, .25];
    const pitch = pitches.find(candidate => modules * candidate <= availableMm);
    if (!pitch) throw new Error('该编码在当前纸张上过密，请选择宽幅标签纸。');
    svg.setAttribute('width', (modules * pitch) + 'mm');
    svg.setAttribute('preserveAspectRatio', 'none');
    addInk(svg, lines);
    return svg;
  }

  function matrixBarcode(value) {
    if (typeof window.qrcode !== 'function') throw new Error('未能加载二维码组件，请重新打开打印页。');
    const qr = window.qrcode(0, 'M');
    qr.addData(value, /^[A-Z0-9 $%*+.\/:\-]+$/.test(value) ? 'Alphanumeric' : 'Byte');
    qr.make();
    const count = qr.getModuleCount();
    const svg = makeSvg(count + 8, count + 8, '二维码 ' + value, 'qsl-matrix');
    const modules = [];
    for (let y = 0; y < count; y++) {
      for (let x = 0; x < count; x++) {
        if (qr.isDark(y, x)) modules.push('M' + (x + 4) + ' ' + (y + 4) + 'h1v1h-1z');
      }
    }
    addInk(svg, modules);
    return svg;
  }

  function populateLabel(label) {
    if (label.classList.contains('address-label')) return;
    const holder = label.querySelector('.codes');
    if (!holder || !holder.dataset.code) throw new Error('缺少实物编码，请重新打开对应登记。');
    if (!label.querySelector('.qsl-label-heading')) {
      const heading = document.createElement('div');
      heading.className = 'qsl-label-heading';
      for (const child of Array.from(label.children)) {
        if (child !== holder && !child.classList.contains('print-code')) heading.append(child);
      }
      label.prepend(heading);
    }
    const value = holder.dataset.code;
    const paper = label.closest('.print-sheet').dataset.paper;
    const usableWidth = {a5:200, wide:140, compact:56};
    const availableMm = usableWidth[paper] || 82;
    holder.replaceChildren(linearBarcode(value, availableMm, paper === 'compact'), matrixBarcode(value));
  }

  function labelFits(label) {
    const heading = label.querySelector('.qsl-label-heading');
    if (heading && heading.scrollHeight > heading.clientHeight + 1) return false;
    return label.scrollHeight <= label.clientHeight + 1 && label.scrollWidth <= label.clientWidth + 1;
  }

  async function render(sheet) {
    window.qslLabelsReady = false;
    const button = document.querySelector('[data-qsl-print]');
    if (button) button.disabled = true;
    document.querySelector('.qsl-print-error')?.remove();
    document.documentElement.classList.remove('qsl-print-incomplete');
    const labels = Array.from(sheet.querySelectorAll('.print-label'));
    const failures = [];
    for (const [index, label] of labels.entries()) {
      label.classList.remove('print-compact', 'print-small');
      try { populateLabel(label); }
      catch (error) { failures.push('第 ' + (index + 1) + ' 张标签：' + error.message); }
    }
    if (document.fonts) await document.fonts.ready;
    for (const [index, label] of labels.entries()) {
      for (const size of ['print-compact', 'print-small']) {
        if (labelFits(label)) break;
        label.classList.add(size);
      }
      if (!labelFits(label)) failures.push('第 ' + (index + 1) + ' 张标签文字超出纸张，请选择较大的标签纸。');
    }
    if (!labels.length) failures.push('当前没有可打印的标签。');
    window.qslLabelsReady = failures.length === 0;
    if (failures.length) {
      document.documentElement.classList.add('qsl-print-incomplete');
      const warning = document.createElement('p');
      warning.className = 'qsl-print-error';
      warning.setAttribute('role', 'alert');
      warning.textContent = failures.join(' ');
      sheet.before(warning);
    }
    if (button) button.disabled = !window.qslLabelsReady;
    window.dispatchEvent(new CustomEvent('qsl-labels-ready', {detail: {ready: window.qslLabelsReady}}));
  }

  function prepare() {
    const sheet = document.querySelector('.print-sheet');
    if (!sheet) return;
    const selector = document.querySelector('select[data-paper]');
    if (selector) {
      let maxModules = 0;
      for (const holder of sheet.querySelectorAll('.codes')) {
        const count = code128Symbols(holder.dataset.code).length;
        maxModules = Math.max(maxModules, (count - 1) * 11 + 13 + 20);
      }
      const compact = selector.querySelector('[value="compact"]');
      if (compact && maxModules * 25.4 * 2 / 300 > 56) compact.disabled = true;
      if (maxModules * .25 > 82) selector.value = 'wide';
      if (maxModules * .25 > 140 && selector.querySelector('[value="a5"]')) selector.value = 'a5';
      const change = () => { sheet.dataset.paper = selector.value; render(sheet); };
      selector.addEventListener('change', change);
      change();
    } else render(sheet);
    const button = document.querySelector('[data-qsl-print]');
    button?.addEventListener('click', async () => {
      if (!window.qslLabelsReady || button.disabled) return;
      if (!sheet.dataset.checkUrl) { window.print(); return; }
      const status = document.querySelector('[data-print-status]');
      button.disabled = true;
      try {
        const response = await fetch(sheet.dataset.checkUrl, {cache:'no-store', headers:{Accept:'application/json'}});
        if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('请刷新页面，核对当前有效标签后再打印。');
        const info = await response.json();
        if (info.signature !== sheet.dataset.labelSignature) {
          window.qslLabelsReady = false;
          document.documentElement.classList.add('qsl-print-incomplete');
          throw new Error('清单或编号已更新。请刷新预览，使用当前有效的纸签。');
        }
        if (status) status.hidden = true;
        if (window.qslLabelsReady) window.print();
      } catch (error) {
        if (status) { status.hidden=false; status.textContent=error.message || '标签状态核对失败，请刷新后重试。'; }
      } finally {
        button.disabled = !window.qslLabelsReady;
      }
    });
  }

  window.qslLabelsReady = false;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', prepare, {once: true});
  else prepare();
})();
