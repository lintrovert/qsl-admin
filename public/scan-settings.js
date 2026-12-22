'use strict';

const form = document.querySelector('.ai-form');
if (form) {
  const result = form.querySelector('[data-test-result]');
  const controls = form.querySelectorAll('button, input, select');
  let changed = false;
  form.addEventListener('input', () => { changed = true; result.hidden = true; });
  window.addEventListener('beforeunload', event => {
    if (!changed) return;
    event.preventDefault();
    event.returnValue = true;
  });
  form.elements.api_key.addEventListener('keydown', event => {
    if (event.key === 'Enter') event.preventDefault();
  });
  form.addEventListener('submit', async event => {
    const action = event.submitter?.value;
    if (!action?.startsWith('test-')) { changed = false; return; }
    event.preventDefault();
    const body = new FormData(form);
    body.set('operation', action);
    body.set('ajax','1');
    result.hidden = false;
    result.className = 'notice';
    result.textContent = action === 'test-agent' ? '正在发送测试短句…' : '正在用合成样卡测试识别…';
    const enabled = Array.from(controls).filter(control => !control.disabled);
    for (const control of enabled) control.disabled = true;
    form.setAttribute('aria-busy','true');
    try {
      const response = await fetch(form.getAttribute('action'), {method:'POST',body,redirect:'error'});
      const data = await response.json();
      result.className = response.ok ? 'notice success' : 'notice error';
      result.textContent = data.message;
    } catch {
      result.className = 'notice error';
      result.textContent = '测试未完成，请检查网络与登录状态后重试。';
    } finally {
      for (const control of enabled) control.disabled = false;
      form.removeAttribute('aria-busy');
    }
  });
}
