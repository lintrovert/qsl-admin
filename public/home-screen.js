(() => {
  'use strict';

  const view = document.body.dataset.view;
  const standalone = navigator.standalone === true || matchMedia('(display-mode: standalone)').matches;
  const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const base = new URL('./',location.href);
  const install = document.querySelector('.home-install-link');

  if (standalone && view === 'install') {
    // 部分系统会保留添加时的页面，仍然走统一启动入口。
    location.replace('index.php?view=launch');
    return;
  }
  if (standalone || view === 'install') {
    install.hidden = true;
  } else if (ios && ['login','member-login','register','mine','home'].includes(view)) {
    document.querySelector('.page-title .actions')?.append(install);
  }

  function makeAppTabs() {
    const menu = document.querySelector('.menu');
    if (!menu || !window.HTMLDialogElement) return;
    const links = new Map(Array.from(menu.querySelectorAll('a'), a=>[new URL(a.href).searchParams.get('view'),a]));
    const team = links.has('home');
    const items = team
      ? [['home','总览'],['cards','台账'],['scan','识卡'],['requests','审核']]
      : links.has('mine') ? [['mine','我的 QSL'],['apply','申请卡片'],['reference','卡局目录']]
      : [['login','管理登录'],['member-login','个人登录'],['register','注册'],['reference','卡局目录']];
    const icons = {
      home:'M3 10 12 3l9 7v11h-6v-7H9v7H3z',
      cards:'M3 5h18v14H3z M3 6l9 7 9-7',
      scan:'M3 8V3h5m8 0h5v5M3 16v5h5m8 0h5v-5M2 12h20',
      requests:'M5 4h14v17H5z M9 3h6v3H9z M8 13l3 3 5-6',
      more:'M5 11h.1v2H5z M12 11h.1v2H12z M19 11h.1v2H19z',
      user:'M16 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M4 21a8 7 0 0 1 16 0',
      login:'M12 2 4 5v7c0 5 5 9 8 10 3-1 8-5 8-10V5z M9 12l2 2 4-4',
      apply:'M4 3h16v18H4z M12 8v8m-4-4h8',
      reference:'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0 M2 12h20M12 2q-8 10 0 20 8-10 0-20'
    };
    const bar = document.createElement('nav');
    bar.className = 'app-tabs';
    bar.setAttribute('aria-label','主屏幕导航');
    function tab(element,key,label) {
      const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
      const path = document.createElementNS(svg.namespaceURI,'path');
      path.setAttribute('d',icons[key] || icons.user);
      svg.setAttribute('viewBox','0 0 24 24');
      svg.setAttribute('aria-hidden','true');
      svg.append(path);
      element.replaceChildren(svg,label);
      bar.append(element);
    }
    const current = view==='scan' ? 'scan' : new URL(menu.querySelector('[aria-current]')?.href || location.href).searchParams.get('view');
    for (const [key,label] of items) {
      const a = document.createElement('a');
      a.href = links.get(key)?.href || 'index.php?view=scan';
      if (key===current) a.setAttribute('aria-current','page');
      tab(a,key,label);
      links.delete(key);
    }
    if (links.size) {
      const more = document.createElement('button');
      more.type = 'button';
      more.setAttribute('aria-haspopup','dialog');
      if (links.has(current)) more.className = 'is-current';
      tab(more,'more','更多');
      const dialog = document.createElement('dialog');
      dialog.className = 'app-more';
      dialog.setAttribute('aria-label','更多功能');
      for (const link of links.values()) dialog.append(link.cloneNode(true));
      const close = document.createElement('button');
      close.type = 'button';
      close.textContent = '关闭';
      close.addEventListener('click',()=>dialog.close());
      dialog.append(close);
      document.body.append(dialog);
      more.addEventListener('click',()=>dialog.showModal());
      dialog.addEventListener('click',e=>{if(e.target===dialog) dialog.close();});
    }
    document.body.append(bar);
    document.documentElement.classList.add('home-app');
  }
  if (standalone) makeAppTabs();

  const certificate = document.querySelector('.tls-config');
  if (certificate) {
    const update = () => {
      for (const group of certificate.querySelectorAll('[data-certificate]')) {
        group.hidden = group.dataset.certificate !== certificate.elements.mode.value;
        for (const input of group.querySelectorAll('input')) {
          input.disabled = group.hidden;
          if (input.type==='file') input.required = !group.hidden;
        }
      }
    };
    certificate.elements.mode.addEventListener('change',update);
    update();
  }

  const settings = document.querySelector('.site-address-form');
  if (settings) {
    const gateway = document.querySelector('[name="gateway_state"]')?.value;
    if (['waiting','pending','stopping'].includes(gateway)) {
      let checks = 0;
      const check = async () => {
        if (++checks > 60) return;
        if (!document.hidden) {
          try {
            const res = await fetch('index.php?view=site-settings&status=1',{cache:'no-store',redirect:'error'});
            if (res.ok && (await res.json()).status !== gateway) {
              location.replace('index.php?view=site-settings#local-ssl');
              return;
            }
          } catch { /* 网关正在切换，可在本地管理入口继续检查。 */ }
        }
        setTimeout(check,2500);
      };
      setTimeout(check,1600);
    }
    for (const cell of document.querySelectorAll('[data-location]')) {
      const key = cell.dataset.location;
      cell.textContent = key==='port' ? (base.port || (base.protocol==='https:'?'443':'80')) : base[key];
    }
    const {scheme,address} = settings.elements;
    if (!address.disabled) {
      const current = settings.querySelector('[data-use-current]');
      const auto = settings.querySelector('[data-auto-address]');
      const mode = settings.querySelector('[data-address-mode]');
      const follow = () => {
        address.value = '';
        scheme.value = base.protocol.slice(0,-1);
      };
      function describe() {
        mode.textContent = !address.value.trim() ? '留空时协议也随访问地址变化。' :
          scheme.value==='https' ? '外部 SSL · 由 Nginx 等服务提供 HTTPS，本站不启动证书服务。' : '使用 HTTP 访问。';
      }
      current.hidden = auto.hidden = false;
      current.addEventListener('click',()=>{
        scheme.value = base.protocol.slice(0,-1);
        address.value = base.host+base.pathname;
        describe();
      });
      auto.addEventListener('click',()=>{follow();describe();});
      if (!address.value) follow();
      address.addEventListener('input',()=>{
        const full = address.value.trim().match(/^(https?):\/\/(.+)/i);
        if (full) {
          scheme.value=full[1].toLowerCase();
          address.value=full[2];
        }
        describe();
      });
      scheme.addEventListener('change',describe);
      settings.addEventListener('submit',()=>{
        const input=address.value.trim();
        if (!input || /[\s\\@?#]/.test(input)) return;
        // 浏览器可将国际化域名转为 ASCII，服务器仍会独立校验。
        if (/[^\x00-\x7f]/.test(input.split('/')[0])) {
          try {
            const parsed=new URL(scheme.value+'://'+input);
            address.value=parsed.host+parsed.pathname;
          } catch { /* 由服务器提示无效地址。 */ }
        }
      });
    }
  }

  const anchor = document.querySelector('[data-install-url]');
  if (!anchor) return;
  const target = new URL(anchor.href);
  anchor.textContent = target.href;
  const different = new URL('./',target).href !== base.href;
  document.querySelector('[data-different-site]').hidden = !different;
  const local = /^(localhost\.?|127\..*|0\.0\.0\.0|\[::1?\])$/i.test(target.hostname);
  document.querySelector('[data-loopback]').hidden = !local;
  if (different && view==='install') {
    const guide = document.querySelector('.home-guide ol');
    const jump = document.createElement('a');
    jump.href = target.href;
    jump.className = 'button';
    jump.textContent = '先打开已设置的安装地址';
    guide.before(jump);
    guide.hidden = true;
  }
  const copy = document.querySelector('[data-copy-address]');
  copy.hidden = false;
  copy.addEventListener('click',async()=>{
    const result=document.querySelector('[data-copy-result]');
    try {
      await navigator.clipboard.writeText(target.href);
      result.textContent='已复制';
    } catch {
      const range=document.createRange();
      range.selectNodeContents(anchor);
      const selection=window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      result.textContent='请长按链接复制';
    }
  });
  if (local || !window.qrcode) return;
  const qr = window.qrcode(0,'M');
  qr.addData(target.href,'Byte');
  qr.make();
  const image = new Image();
  image.alt = '用 iPhone 相机扫描，打开安装指引';
  image.src = qr.createDataURL(5,20);
  const holder = document.querySelector('[data-home-qr]');
  holder.replaceChildren(image,'用 iPhone 相机扫描，在 Safari 打开');
  holder.hidden = false;
})();
