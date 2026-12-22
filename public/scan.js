'use strict';

const upload = document.querySelector('.scan-upload');
upload?.addEventListener('change', () => {
  const picker = upload.elements['photos[]'];
  const files = Array.from(picker.files);
  upload.elements.photo_count.value = files.length;
  const paired = upload.elements.layout.value === 'paired';
  const list = upload.querySelector('ol');
  list.hidden = !files.length;
  list.replaceChildren();
  for (let i = 0; i < files.length; i += paired ? 2 : 1) {
    const entry = document.createElement('li');
    entry.textContent = paired ? '正面 ' + files[i].name + ' · 反面 ' + (files[i+1]?.name || '缺少图片') : files[i].name;
    list.append(entry);
  }
  let error = '';
  if (paired && files.length % 2) error = '正反面需要成对选择。';
  if (files.length > (paired ? 16 : 8)) error = '每批最多 8 张卡片。';
  if (files.some(f => f.size > 6*1024*1024) || files.reduce((n,f) => n+f.size,0) > 24*1024*1024) {
    error = '每幅图片最多 6 MB，合计最多 24 MB。';
  }
  picker.setCustomValidity(error);
});

const editor = document.querySelector('.scan-editor');
let changed = !!document.querySelector('[data-unsaved]');
function updateCount() {
  const picked = editor.querySelectorAll('.scan-pick input:checked');
  const cards = new Set(Array.from(picked, input => input.closest('.scan-rows')));
  editor.querySelector('[data-total]').textContent = '已选 ' + cards.size + ' 张卡片 · ' + picked.length + ' 条通联';
  editor.querySelector('button[type="submit"]').disabled = !picked.length;
}
if (editor) {
  updateCount();
  window.addEventListener('beforeunload', event => {
    if (!changed) return;
    event.preventDefault();
    event.returnValue = true;
  });
  editor.addEventListener('submit', () => { changed = false; });
  editor.addEventListener('input', () => { changed = true; updateCount(); });
  for (const button of editor.querySelectorAll('[data-add-row]')) {
    const group = button.parentElement;
    const rows = group.getElementsByTagName('fieldset');
    button.hidden = rows.length >= 8;
    button.addEventListener('click', () => {
      const index = rows.length;
      if (index >= 8) return;
      const row = rows[0].cloneNode(true);
      row.querySelector('legend').textContent = '通联 ' + (index+1);
      row.querySelectorAll('p, .notice').forEach(el => el.remove());
      for (const field of row.querySelectorAll('input, select')) {
        const source = rows[0].querySelector('[name="' + field.name + '"]');
        field.name = field.name.replace(/^rows\[(\d+)\]\[\d+\]/, 'rows[$1][' + index + ']');
        if (field.type === 'checkbox') field.checked = false;
        else if (!/\[(station_id|peer_call)\]$/.test(field.name)) field.value = '';
        else field.value = source.value;
      }
      button.before(row);
      button.hidden = rows.length >= 8;
      row.querySelector('input').focus();
      changed = true;
    });
  }
}

document.querySelector('.scan-discard')?.addEventListener('submit', event => {
  if (!confirm('丢弃本批全部图片和校对内容？此操作无法撤销。')) event.preventDefault();
  else changed = false;
});

const read = document.querySelector('.scan-read');
if (read) {
  const endpoint = read.getAttribute('action');
  const all = read.querySelector('[data-read-all]');
  const buttons = Array.from(read.querySelectorAll('button[name="item"]'));
  const status = read.querySelector('[data-progress]');
  all.hidden = buttons.length < 2;
  // 每张实体卡一次请求。整批串行处理，刷新后从未成功的卡片继续。
  async function recognize(items) {
    if (!read.reportValidity()) return;
    if (changed && !confirm('开始识别会清除页面中尚未提交的修改，确定继续？')) return;
    const data = new FormData(read);
    data.set('progress','1');
    for (const form of [read, editor, document.querySelector('.scan-discard')]) form.inert = true;
    try {
      for (const [index, button] of items.entries()) {
        status.textContent = '正在识别第 ' + (Number(button.value)+1) + ' 张，本次进度 ' + (index+1) + ' / ' + items.length;
        data.set('item',button.value);
        const result = await fetch(endpoint,{method:'POST',body:data,redirect:'error'});
        if (!result.ok) throw new Error();
        const state = await result.json();
        data.set('version',state.version);
        if (!state.success) break;
      }
      changed = false;
      location.assign(endpoint);
    } catch {
      status.textContent = '识别中断。请刷新查看已保存的结果，检查登录状态或稍后再试。';
      status.after(Object.assign(document.createElement('a'),{href:endpoint,textContent:'刷新批次'}));
    } finally {
      for (const form of [read, editor, document.querySelector('.scan-discard')]) form.inert = false;
    }
  }
  all.addEventListener('click', () => recognize(buttons));
  read.addEventListener('submit', event => {
    event.preventDefault();
    if (buttons.includes(event.submitter)) recognize([event.submitter]);
  });
}
