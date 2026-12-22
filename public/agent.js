'use strict';
const form = document.querySelector('.agent-form');
if (form) {
  const history = document.querySelector('.agent-history');
  if (history) history.scrollTop = history.scrollHeight;
  for (const button of document.querySelectorAll('[data-question]')) {
    button.addEventListener('click', () => {
      const field = form.elements.question;
      field.value = (field.value.trimEnd() ? field.value.trimEnd() + '\n' : '') + button.dataset.question;
      field.focus();
    });
  }
  form.addEventListener('submit', event => {
    if (event.submitter?.value === 'clear') return;
    if (form.getAttribute('aria-busy') === 'true') return event.preventDefault();
    form.setAttribute('aria-busy','true');
    if (event.submitter) event.submitter.textContent = '正在等待回答…';
  });
}
