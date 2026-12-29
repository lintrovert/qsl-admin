// 可选浏览器回归。只访问本机随机端口，模拟从主屏幕打开时的 navigator.standalone。
const {webkit,chromium,devices}=require('playwright');
const {randomBytes}=require('node:crypto');
const {spawn,spawnSync}=require('node:child_process');
const {once}=require('node:events');
const {setTimeout:delay}=require('node:timers/promises');
const fs=require('node:fs/promises');
const path=require('node:path');
const os=require('node:os');
const net=require('node:net');
const http=require('node:http');
const assert=require('node:assert/strict');

const php=process.env.QSL_ADMIN_PHP||'php';
const root=path.resolve(__dirname,'..');
const browserType=process.argv.includes('--chromium')?chromium:webkit;
const output=process.env.DESK_SCREENSHOTS;
async function check() {
  const reserve=net.createServer().listen(0,'127.0.0.1');
  await once(reserve,'listening');
  const port=reserve.address().port;
  await new Promise(resolve=>reserve.close(resolve));
  const scratch=await fs.mkdtemp(path.join(os.tmpdir(),'73desk-ios-'));
  const gd=spawnSync(php,['-r','exit(extension_loaded("gd") ? 0 : 1);'],{windowsHide:true}).status===0?[]:['-d','extension=gd'];
  const env={...process.env,QSL_ADMIN_DATA_DIR:scratch,QSL_ADMIN_SESSION_NAME:'desk_home_test',QSL_ADMIN_SCAN_ENABLED:'0',
    QSL_ADMIN_SCAN_ENDPOINT:'',QSL_ADMIN_SCAN_MODEL:'',QSL_ADMIN_SCAN_API_KEY:''};
  const server=spawn(php,[...gd,'-S','127.0.0.1:'+port,'-t','public'],{cwd:root,env,windowsHide:true,stdio:['ignore','ignore','pipe']});
  let logs='',browser;
  server.stderr.on('data',v=>logs+=v);
  const done=once(server,'close');
  const proxy=http.createServer((req,res)=>{
    if(!req.url.startsWith('/radio/')){res.writeHead(404).end();return;}
    const upstream=http.request({hostname:'127.0.0.1',port,path:req.url.slice(6),method:req.method,
      headers:{...req.headers,'x-forwarded-proto':'http','x-forwarded-for':'127.0.0.1'}},reply=>{
        res.writeHead(reply.statusCode,reply.headers);reply.pipe(res);
      });
    upstream.on('error',()=>res.writeHead(502).end());
    req.pipe(upstream);
  });
  proxy.listen(0,'127.0.0.1');await once(proxy,'listening');
  const base='http://127.0.0.1:'+proxy.address().port+'/radio/',direct='http://127.0.0.1:'+port+'/';
  const pw=randomBytes(18).toString('hex');
  const errors=[];
  async function page(standalone,device='iPhone 14') {
    const options={...devices[device],locale:'zh-CN',deviceScaleFactor:1};
    const p=await browser.newPage(options);
    p.setDefaultTimeout(16000);
    if (standalone) await p.addInitScript(()=>Object.defineProperty(navigator,'standalone',{value:true}));
    await p.route('**/*',r=>[base,direct].some(prefix=>r.request().url().startsWith(prefix))?r.continue():r.abort());
    p.on('pageerror',e=>errors.push(e.message));
    return p;
  }
  const shot=async(p,name)=>{
    assert.ok(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'横向溢出 '+name);
    if(output) await p.screenshot({path:path.join(output,'ios-'+name+'.png'),fullPage:false});
  };
  const press=(p,name)=>p.getByRole('button',{name,exact:true}).click();
  const link=(p,name)=>p.getByRole('link',{name,exact:true}).click();
  const login=async p=>{
    await p.locator('[name=username]').fill('fixture');
    await p.locator('[name=password]').fill(pw);
    await press(p,'登录');
    await p.locator('h1').filter({hasText:'管理工作台'}).waitFor();
  };
  try {
    browser=await browserType.launch({headless:true,...(browserType===chromium&&process.env.DESK_CHROME?{executablePath:process.env.DESK_CHROME}:{})});
    for(let i=0;i<30;i++) {try {if((await fetch(direct+'73desk.svg')).ok)break;}catch{}await delay(100);}
    const p=await page(false);
    await p.goto(direct);
    await p.locator('[name=username]').fill('fixture');
    await p.locator('[name=display_name]').fill('TEST1A');
    await p.locator('[name=password]').fill(pw);
    await press(p,'创建管理员');await p.locator('h1').filter({hasText:'管理工作台'}).waitFor();
    await p.goto(base+'index.php?view=home');
    await p.locator('.page-title .home-install-link').waitFor();
    assert.equal(await p.locator('link[rel=manifest]').evaluate(el=>el.href),base+'manifest.webmanifest');
    await link(p,'添加到主屏幕');
    await p.locator('.home-guide ol').waitFor();
    await shot(p,'install');
    assert.equal(await p.locator('[data-install-url]').innerText(),base+'index.php?view=install');
    await link(p,'站点设置');
    const addr=p.locator('[name=address]'),scheme=p.locator('[name=scheme]');
    await press(p,'使用当前地址');
    assert.equal(await addr.inputValue(),new URL(base).host+'/radio/');
    assert.equal(await p.locator('[data-location=host]').innerText(),new URL(base).host);
    await addr.fill('https://radio.example.org:8443/desk/');
    assert.equal(await scheme.inputValue(),'https');
    await press(p,'保存地址');await p.getByText('站点地址已保存。').waitFor();
    const expected='https://radio.example.org:8443/desk/index.php?view=install';
    assert.equal(await p.locator('[data-install-url]').innerText(),expected);
    assert.ok(await p.locator('[data-home-qr] img').evaluate(e=>e.complete && e.naturalWidth>0));
    assert.ok(await p.getByText('外部 SSL',{exact:false}).isVisible());
    await shot(p,'settings');
    await p.goto(direct+'index.php?view=install');
    assert.equal(await p.locator('[data-install-url]').innerText(),expected);
    assert.ok(await p.getByText('先打开已设置的安装地址').isVisible());
    await p.goto(base+'index.php?view=site-settings');
    await p.setViewportSize({width:1280,height:930});await shot(p,'settings-wide');
    await press(p,'留空跟随访问');await press(p,'保存地址');
    await p.getByText('站点地址已保存。').waitFor();
    assert.equal(await p.locator('[data-install-url]').innerText(),base+'index.php?view=install');

    const app=await page(true);
    await app.goto(base+'index.php?view=launch');
    await app.locator('.app-tabs').waitFor();
    assert.equal(app.url(),base+'index.php');
    assert.equal(await app.locator('.home-install-link').isVisible(),false);
    await login(app);
    await shot(app,'standalone');
    assert.equal(await app.locator('.app-tabs [aria-current]').innerText(),'总览');
    await press(app,'更多');await app.locator('.app-more[open]').waitFor();
    await shot(app,'more');
    await link(app,'托管台站');
    await app.locator('[name=callsign]').fill('TEST1A');await press(app,'添加台站');
    await link(app,'识卡');
    await app.locator('input[type=file]').setInputFiles(path.join(root,'public/apple-touch-icon.png'));
    await press(app,'上传并预览');
    await app.locator('.scan-bar').waitFor();
    await app.evaluate(()=>scrollTo(0,document.body.scrollHeight/3));
    const bar=await app.locator('.scan-bar').boundingBox(),tabs=await app.locator('.app-tabs').boundingBox();
    assert.ok(bar.y+bar.height<=tabs.y+1,'底部导航遮挡批次操作');
    await shot(app,'scan');
    await app.goto(base+'index.php?view=install');
    await app.waitForURL(base+'index.php');
    assert.match(await app.title(),/管理工作台/);
    await press(app,'退出');
    await app.locator('.app-tabs').getByRole('link',{name:'注册',exact:true}).click();
    await app.locator('[name=username]').fill('fixture-member');
    await app.locator('[name=password]').fill(pw);
    await app.locator('[name=callsign]').fill('TEST2B');
    await app.locator('form[action*="register"] button').click();
    await app.locator('.app-tabs').getByText('我的 QSL').waitFor();
    assert.equal(await app.locator('.app-tabs a').count(),3);
    assert.equal(await app.locator('.app-tabs button').count(),0);
    await app.goto(base+'index.php?view=launch');
    assert.match(await app.title(),/我的 QSL/);
    await shot(app,'member');
    const ipad=await page(false,'iPad Pro 11');
    await ipad.goto(base+'index.php?view=login');
    await ipad.locator('.page-title .home-install-link').waitFor();
    await shot(ipad,'tablet');
    assert.deepEqual(errors,[]);
    assert.doesNotMatch(logs,/PHP (Fatal|Warning|Notice)|73Desk (Error|PDOException)/);
    console.log('PASS: '+browserType.name()+' '+browser.version()+', Safari guide, saved and current Host, subpath, QR, standalone admin + member, scan toolbar and tablet');
  } catch(error) {
    for (const context of browser?.contexts()||[]) {
      for (const p of context.pages()) {
        console.error(p.url(),(await p.locator('body').innerText({timeout:2000}).catch(()=>'' )).slice(0,370));
      }
    }
    console.error(logs.split('\n').filter(l=>/Warning|Notice|Fatal|Exception|\[[45]\d\d\]/.test(l)).slice(-5),errors);
    throw error;
  } finally {
    await browser?.close();proxy.close();server.kill();await done;
    if(path.dirname(scratch)===path.resolve(os.tmpdir())&&path.basename(scratch).startsWith('73desk-ios-')) await fs.rm(scratch,{recursive:true,force:true});
  }
}
check().catch(e=>{console.error(e);process.exitCode=1;});
