'use strict';

const endpoint = document.querySelector('[data-notify-address]');
if (endpoint) endpoint.textContent = new URL(endpoint.textContent,location.href).href;

for (const form of document.querySelectorAll('.confirm-update')) {
  form.addEventListener('submit',event=>{
    if (!confirm('将切换全站程序版本，已提交的台账将保留。确认继续？')) event.preventDefault();
  });
}
const notice=document.querySelector('[data-release-notice]');
const pending=document.querySelector('[data-pending]');
if (notice || pending) {
  async function refresh() {
    if (document.hidden) return;
    try {
      const response=await fetch('index.php?view=updates&status=1',{cache:'no-store',redirect:'error'});
      if (!response.ok) return;
      const data=await response.json();
      if (pending && !data.pending) location.replace('index.php?view=updates');
      if (notice) {
        notice.querySelector('a').textContent=data.notice;
        notice.hidden=!data.notice;
      }
    } catch { /* 断网或会话过期时保留当前页面。 */ }
  }
  refresh();
  setInterval(refresh,pending?3000:180000);
  document.addEventListener('visibilitychange',refresh);
}
