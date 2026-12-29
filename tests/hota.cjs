const assert=require('node:assert/strict');
const {spawn,execFileSync}=require('node:child_process');
const {once}=require('node:events');
const {randomBytes,createHash,sign,verify}=require('node:crypto');
const {gunzipSync,gzipSync}=require('node:zlib');
const fs=require('node:fs/promises'),path=require('node:path'),os=require('node:os'),net=require('node:net');
const {setTimeout:delay}=require('node:timers/promises');
const key=()=>randomBytes(16).toString('hex');
const php=process.env.QSL_ADMIN_PHP||'php';
const root=path.resolve(__dirname,'..');
const flags=['-d','disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo',
  '-d','auto_prepend_file="'+path.resolve(__dirname,'hota-fixture.php').replaceAll('\\','/')+'"'];

async function main() {
  const scratch=await fs.mkdtemp(path.join(os.tmpdir(),'73desk-hota-'));
  const site=path.join(scratch,'site'),publisher=path.join(scratch,'keys'),feed=path.join(scratch,'feed');
  const env={...process.env,QSL_ADMIN_DATA_DIR:site,QSL_ADMIN_SESSION_NAME:'test_hota',QSL_ADMIN_SCAN_ENABLED:'0',
    QSL_ADMIN_SCAN_MODEL:'',QSL_ADMIN_SCAN_ENDPOINT:'',QSL_ADMIN_SCAN_API_KEY:'',QSL_ADMIN_HOTA_PUBLIC_KEY:path.join(site,'trusted-publisher.pub'),DESK_HOTA_FIXTURE:feed};
  const options={cwd:root,env,windowsHide:true};
  const run=(...args)=>execFileSync(php,args,{...options,encoding:'utf8'});
  const edition=run('-r','require "lib/runtime.php"; echo DESK_EDITION;');
  const sql=code=>run('-r','require "lib/app.php";$db=database();'+code);
  const state=()=>JSON.parse(sql('echo json_encode(hotaRead($db));'));
  const active=()=>JSON.parse(sql('echo json_encode(deskActive($db));'));
  const tick=()=>run(...flags,'bin/hota.php');
  async function viaGateway() {
    const ini=path.join(scratch,'ini');
    await fs.mkdir(ini);
    // 此处使用已校验的本地缓存。子进程也禁止发出真实网络请求。
    await fs.writeFile(path.join(ini,'offline.ini'),'disable_functions=curl_exec\n');
    const isolated={...options,env:{...env,PHP_INI_SCAN_DIR:ini}};
    const worker=spawn(php,['bin/gateway.php'],{...isolated,stdio:['ignore','ignore','pipe']});
    const closed=once(worker,'exit');
    try {
      for (let i=0;i<45 && state().queue;i++) await delay(300);
      assert.equal(state().queue,'','网关没有完成手动任务');
    } finally {
      execFileSync(php,['bin/gateway.php','--stop'],isolated);
      const timer=setTimeout(()=>worker.kill(),7000);
      await closed;
      clearTimeout(timer);
    }
  }
  const due=()=>sql('$s=hotaRead($db);$s["checked"]=0;hotaSave($db,$s);');
  const folder=channel=>path.join(feed,'73desk','v1',edition,channel);
  const notes=path.join(scratch,'notes.txt');
  const priv=path.join(publisher,'publisher.pem');
  const launch=net.createServer().listen(0,'127.0.0.1');await once(launch,'listening');
  const addr='127.0.0.1:'+launch.address().port;
  await new Promise(r=>launch.close(r));
  const base='http://'+addr+'/';
  const server=spawn(php,[...flags,'-S',addr,'-t','public'],{...options,stdio:['ignore','ignore','pipe']});
  const closed=once(server,'close');
  let logs='';server.stderr.on('data',v=>logs+=v);
  function client() {
    let cookie='',csrf='';
    return async (view,data,expected=200)=>{
      const init={headers:{cookie},redirect:'manual'};
      if (data) Object.assign(init,{method:'POST',body:new URLSearchParams({csrf,...data})});
      const res=await fetch(base+'index.php?view='+view,init);const html=await res.text();
      for(const c of res.headers.getSetCookie()) if(c.startsWith('test_hota='))cookie=c.split(';')[0];
      csrf=html.match(/name="csrf" value="([^"]+)"/)?.[1]||csrf;
      assert.equal(res.status,expected,view+' '+html.slice(-800));
      return html;
    };
  }
  const admin=client(),operator=client();
  const action=(task,data={},status=303)=>admin('updates',{action:'hota',task,...data},status);
  const push=async (body,status,type='application/json')=>{
    const r=await fetch(base+'api/hota/push',{method:'POST',headers:{'Content-Type':type},body,redirect:'manual'});
    assert.equal(r.status,status);
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.has('set-cookie'),false);
    assert.equal(await r.text(),'');
  };
  const checkRemovedRoute=async body=>{
    const r=await fetch(base+'index.php?view=hota-push',{method:'POST',headers:{'Content-Type':'application/json'},body,redirect:'manual'});
    assert.equal(r.status,404);
    await r.body.cancel();
  };
  const hashFrom=html=>html.match(/name="hash" value="([0-9a-f]{64})"/)?.[1];
  const publish=async (channel,version,edit)=>{
    run('bin/release.php','pack',channel,version,notes,priv,feed);
    const latest=path.join(folder(channel),'latest.json');
    const signed=JSON.parse(await fs.readFile(latest));
    const payload=Buffer.from(signed.payload,'base64');
    const meta=JSON.parse(payload);
    const bytes=await fs.readFile(path.join(folder(channel),meta.sha256+'.73desk'));
    // 用独立实现验证发布工具的原始签名字节、固定字段和程序包。
    assert.deepEqual(Object.keys(signed).sort(),['payload','signature']);
    assert.equal(verify('sha256',payload,await fs.readFile(path.join(publisher,'hota-publisher.pub')),Buffer.from(signed.signature,'base64')),true);
    assert.deepEqual(Object.keys(meta).sort(),['app','bytes','channel','domain','edition','expires','format','notes','published','schema','sha256','version']);
    assert.deepEqual([meta.format,meta.app,meta.domain,meta.edition,meta.channel,meta.version],[1,'73desk','otahelp.npcteam.com',edition,channel,version]);
    assert.equal(meta.bytes,bytes.length);
    assert.equal(meta.sha256,createHash('sha256').update(bytes).digest('hex'));
    assert.equal(meta.notes,await fs.readFile(notes,'utf8'));
    const files=JSON.parse(gunzipSync(bytes));
    assert.ok(!Object.keys(files).some(f=>/^(?:var|tests|bin|\.git)\/|\.(pem|key|sqlite)$/.test(f)));
    if (!edit) return {latest,meta,bytes};
    edit(meta,files);
    const changed=gzipSync(JSON.stringify(files));
    meta.bytes=changed.length;
    meta.sha256=createHash('sha256').update(changed).digest('hex');
    const msg=Buffer.from(JSON.stringify(meta));
    const envelope={payload:msg.toString('base64'),signature:sign('sha256',msg,await fs.readFile(priv)).toString('base64')};
    await fs.writeFile(path.join(folder(channel),meta.sha256+'.73desk'),changed);
    await fs.writeFile(latest,JSON.stringify(envelope));
    return {latest,meta,bytes:changed};
  };
  try {
    for(let i=0;i<60;i++) {try {if((await fetch(base+'73desk.svg')).ok)break;}catch{}await delay(100);}
    const password=key();
    await admin('setup');await admin('setup',{action:'setup',username:'admin1',display_name:'测试管理员',password},303);
    await admin('accounts');
    await admin('accounts',{action:'new-user',username:'testuser',display_name:'测试操作员',password},303);
    await operator('login');await operator('login',{action:'login',username:'testuser',password},303);
    await operator('home');await operator('updates',null,403);
    await operator('home',{action:'hota',task:'check'},403);
    await admin('stations',{action:'station-add',callsign:'TEST1A'},303);
    await action('check',{csrf:'bad'},403);
    await action('check',{},422);
    assert.equal(state().channel,'release');assert.equal(state().policy,'manual');
    run('bin/release.php','keys',publisher);
    await fs.copyFile(path.join(publisher,'hota-publisher.pub'),path.join(site,'trusted-publisher.pub'));
    await fs.writeFile(notes,'新增站点入口\n<script>not-html</script>');
    const first=await publish('release','1.0.0');
    const original=await fs.readFile(first.latest);
    const bad=JSON.parse(original);bad.signature=Buffer.alloc(384).toString('base64');
    await push(original,404);
    await action('settings',{channel:'release',policy:'manual',accept_push:1});
    assert.match(await admin('updates'),/api\/hota\/push/);
    await checkRemovedRoute(original);
    const wrongMethod=await fetch(base+'api/hota/push',{redirect:'manual'});
    assert.equal(wrongMethod.status,405);
    assert.equal(wrongMethod.headers.get('allow'),'POST');
    await push(original,415,'text/plain');
    await push('',400);
    await push(Buffer.alloc(65537),400);
    for (const other of [{app:'postmark-ledger',domain:'otahelp.npcteam.com'},{domain:'not-a-publisher.example.invalid'},{channel:'beta'},{edition:'unknown'},{url:'https://untrusted.example.invalid'},
      {format:2},{schema:undefined},{version:'1.0.0 '},{sha256:' '+first.meta.sha256},{platform:'linux-amd64'}]) {
      const message=Buffer.from(JSON.stringify({...first.meta,...other}));
      const signed={payload:message.toString('base64'),signature:sign('sha256',message,await fs.readFile(priv)).toString('base64')};
      await push(JSON.stringify(signed),403);
    }
    assert.equal(state().envelope,'');
    await push('{"payload":"duplicate",'+original.toString().slice(1),403);
    await push(JSON.stringify(bad),403);
    const wrapped=JSON.parse(original);
    await push(JSON.stringify({...wrapped,payload:wrapped.payload+'\n'}),403);
    assert.equal(state().envelope,'');
    await push(original,204);
    await push(original,204,'application/json; charset=utf-8');
    await push(Buffer.concat([original,Buffer.alloc(65536-original.length,32)]),204);
    for (const conflict of [{version:'1.0.1'},{sha256:'b'.repeat(64)},{version:'1.0.1',sha256:'c'.repeat(64),published:first.meta.published-1}]) {
      const message=Buffer.from(JSON.stringify({...first.meta,...conflict}));
      await push(JSON.stringify({payload:message.toString('base64'),signature:sign('sha256',message,await fs.readFile(priv)).toString('base64')}),403);
    }
    assert.equal(state().envelope,original.toString());
    assert.equal(state().queue,'');
    assert.match(JSON.parse(await admin('updates&status=1')).notice,/新增站点入口/);
    await fs.writeFile(first.latest,JSON.stringify(bad));
    await action('check',{},422);
    await fs.writeFile(first.latest,original);
    await action('check');
    assert.equal(state().envelope,original.toString());
    const page=await admin('updates');
    assert.match(page,/&lt;script&gt;not-html/);
    assert.match(JSON.parse(await admin('updates&status=1')).notice,/新增站点入口/);
    const hash=hashFrom(page);
    assert.equal(hash,first.meta.sha256);
    await action('skip',{hash});await push(original,204);
    assert.equal(JSON.parse(await admin('updates&status=1')).notice,'');
    const packageName=path.join(folder('release'),hash+'.73desk');
    await fs.writeFile(packageName,'tampered');await action('download',{hash},422);
    await fs.writeFile(packageName,first.bytes);await action('download',{hash});
    assert.match(await admin('updates'),/更新包已校验/);
    await action('upgrade',{hash},422);
    await action('upgrade',{hash:key(),confirm:1},422);
    await action('upgrade',{hash,confirm:1});await viaGateway();
    assert.equal(active().version,'1.0.0',state().message);
    const home=await admin('home');
    assert.match(home,/TEST1A/);assert.match(home,/index\.php\?asset=app\.css/);
    const css=await fetch(base+'index.php?asset=app.css');
    assert.ok(css.ok);assert.match(await css.text(),/brand-mark/);
    assert.equal((await fetch(base+'index.php?asset=..%2Flib%2Fapp.php')).status,404);
    await action('revert',{hash,confirm:1});tick();
    assert.equal(active().sha256,'');assert.match(await admin('home'),/TEST1A/);
    await action('settings',{channel:'beta',policy:'auto'},422);
    await action('settings',{channel:'beta',policy:'notify',accept_push:1});
    await push(original,403);
    const beta=await publish('beta','1.1.0-beta.1');
    due();tick();
    assert.equal(active().sha256,'');
    assert.match(JSON.parse(await admin('updates&status=1')).notice,/1\.1\.0-beta\.1/);
    await action('settings',{channel:'beta',policy:'auto',consent:1,accept_push:1});due();tick();
    assert.equal(active().version,beta.meta.version,state().message);
    await publish('beta','1.1.0-beta.2',(meta,files)=>{files['../site.key']='bm8=';});
    due();tick();assert.match(state().message,/回滚/);assert.equal(active().version,beta.meta.version);
    await publish('beta','1.1.0-beta.3',(meta,files)=>{files['lib/web.php']=Buffer.from('<?php throw new RuntimeException("fixture");').toString('base64');});
    due();tick();assert.match(state().message,/启动检查失败/);assert.equal(active().version,beta.meta.version);
    await publish('beta','1.1.0-beta.4',(meta,files)=>{meta.edition='other';});
    await action('check',{},422);
    await publish('beta','1.1.0-beta.5',(meta,files)=>{meta.expires=1;});
    await action('check',{},422);
    await publish('beta','1.1.0-beta.6',(meta,files)=>{
      meta.schema=5;
      const build=JSON.parse(Buffer.from(files['data/hota-build.json'],'base64'));
      files['data/hota-build.json']=Buffer.from(JSON.stringify({...build,schema:5})).toString('base64');
      files['migrations/005-fixture.sql']=Buffer.from('CREATE TABLE staged_test(id); INVALID;').toString('base64');
    });
    due();tick();assert.equal(active().version,beta.meta.version);assert.match(state().message,/回滚/);
    assert.equal(sql('echo $db->query("PRAGMA user_version")->fetchColumn();'),'4');
    const finalBeta=await publish('beta','1.1.0-beta.7');
    const finalEnvelope=await fs.readFile(finalBeta.latest);
    await checkRemovedRoute(finalEnvelope);
    assert.equal(state().queue,'');
    await push(finalEnvelope,204);
    assert.equal(state().queue,finalBeta.meta.sha256);
    tick();
    const broken=active();
    assert.equal(broken.version,'1.1.0-beta.7');
    await fs.unlink(path.join(site,'hota',edition,'versions',broken.sha256,'lib','web.php'));
    assert.match(await admin('home'),/TEST1A/);
    assert.equal(active().version,beta.meta.version);
    await fs.writeFile(first.latest,original);
    await action('settings',{channel:'release',policy:'manual'});
    await action('check');assert.doesNotMatch(await admin('updates'),/name="task" value="upgrade"/);
    assert.match(await admin('home'),/TEST1A/);
    assert.doesNotMatch(logs,/PHP (Warning|Notice|Fatal)|73Desk (Error|PDOException)/);
    console.log('PASS: HOTA '+edition+' 隔离签名、版本通道、站内日志、自动与手动升级、拒绝篡改、启动和迁移失败回滚、保留数据');
  } finally {
    server.kill();await closed;
    if(path.dirname(scratch)===path.resolve(os.tmpdir()) && path.basename(scratch).startsWith('73desk-hota-'))await fs.rm(scratch,{recursive:true,force:true});
  }
}
main().catch(e=>{console.error(e);process.exitCode=1;});
