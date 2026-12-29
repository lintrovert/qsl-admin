const assert=require('node:assert/strict');
const {spawn,execFileSync}=require('node:child_process');
const {randomBytes}=require('node:crypto');
const {once}=require('node:events');
const fs=require('node:fs/promises');
const path=require('node:path');
const os=require('node:os');
const net=require('node:net');
const https=require('node:https');
const {setTimeout:delay}=require('node:timers/promises');

const root=path.resolve(__dirname,'..');
const php=process.env.QSL_ADMIN_PHP||'php';
async function listen() {
  const server=net.createServer().listen(0,'127.0.0.1');await once(server,'listening');
  return server;
}
async function port() {
  const server=await listen(), number=server.address().port;
  await new Promise(resolve=>server.close(resolve));
  return number;
}
async function eventually(work,why,timeout=18000) {
  const deadline=Date.now()+timeout;
  while(Date.now()<deadline) {
    const result=await work();
    if (result) return result;
    await delay(250);
  }
  throw new Error(why);
}
function client(base) {
  let cookie='',csrf='';
  return async (view,fields,status=200,headers={})=>{
    const options={redirect:'manual',headers:{cookie,...headers},signal:AbortSignal.timeout(6000)};
    if(fields) {
      options.method='POST';
      const data=new FormData();
      for(const [key,value] of Object.entries({csrf,...fields})) data.append(key,value);
      options.body=data;
    }
    const r=await fetch(base+'index.php'+(view?'?view='+view:''),options);
    for(const c of r.headers.getSetCookie()) if(c.startsWith('desk_site_check='))cookie=c.split(';')[0];
    const html=await r.text();
    csrf=html.match(/name="csrf" value="([^"]+)"/)?.[1]||csrf;
    assert.ok(!html.includes('BEGIN PRIVATE KEY'),'页面不应显示私钥');
    assert.equal(r.status,status,view+' '+html.slice(-500));
    return {html,headers:r.headers,location:r.headers.get('location')};
  };
}
function viaTls(url,cert) {
  return new Promise((resolve,reject)=>{
    const r=https.get(url,{ca:cert,timeout:4000,agent:false},res=>{
      let data='';res.setEncoding('utf8');res.on('data',b=>data+=b);res.on('end',()=>resolve({data,headers:res.headers,status:res.statusCode}));
    });
    r.on('error',reject);r.on('timeout',()=>r.destroy(new Error('HTTPS timeout')));
  });
}
async function main() {
  const data=await fs.mkdtemp(path.join(os.tmpdir(),'73desk-site-'));
  const httpPort=await port(),base='http://127.0.0.1:'+httpPort+'/';
  const env={...process.env,QSL_ADMIN_DATA_DIR:data,QSL_ADMIN_PORT:String(httpPort),QSL_ADMIN_SESSION_NAME:'desk_site_check',
    QSL_ADMIN_TRUSTED_PROXIES:'',QSL_ADMIN_SCAN_API_KEY:'',QSL_ADMIN_SCAN_ENDPOINT:'',QSL_ADMIN_SCAN_MODEL:'',QSL_ADMIN_SCAN_ENABLED:'0'};
  const options={cwd:root,env,windowsHide:true};
  const run=(...args)=>execFileSync(php,args,{...options,encoding:'utf8'});
  const hasCaddy=run('-r','require "lib/app.php"; require "lib/gateway.php"; echo gatewayBinary()!==""?"yes":"no";')==='yes';
  const server=spawn(php,['bin/gateway.php','--serve'],{...options,stdio:['ignore','pipe','pipe']});
  let logs='';server.stderr.on('data',v=>logs+=v);server.stdout.on('data',v=>logs+=v);
  const done=once(server,'close');let busy;
  try {
    await eventually(async()=>{try{return (await fetch(base+'73desk.svg')).ok;}catch{return false;}},'无法启动本地测试服务器',7000);
    const admin=client(base),guest=client(base),operator=client(base);
    const entry=await admin('setup');
    for (const text of ['apple-mobile-web-app-capable','apple-mobile-web-app-title','apple-touch-icon.png','manifest.webmanifest','viewport-fit=cover']) assert.ok(entry.html.includes(text),text);
    const file=await fetch(base+'manifest.webmanifest');
    assert.match(file.headers.get('content-type'),/application\/manifest\+json|application\/json/);
    const manifest=await file.json();
    assert.equal(manifest.short_name,'73Desk');assert.equal(manifest.display,'standalone');
    assert.equal(manifest.scope,'./');assert.equal(manifest.start_url,'./index.php?view=launch');
    for (const icon of [...manifest.icons,{src:'apple-touch-icon.png',sizes:'180x180'}]) {
      const r=await fetch(new URL(icon.src,file.url));
      const bytes=Buffer.from(await r.arrayBuffer());
      assert.equal(r.status,200);assert.match(r.headers.get('content-type'),/image\/png/);
      assert.equal(bytes.readUInt32BE(16)+'x'+bytes.readUInt32BE(20),icon.sizes);
      assert.equal(bytes[25],2,'应使用不透明的 RGB 图标');
    }
    const password=randomBytes(20).toString('hex');
    await admin('setup',{action:'setup',username:'site-admin',display_name:'临时测试',password},303);
    assert.match((await admin('accounts')).html,/view=site-settings/);
    await admin('accounts',{action:'new-user',username:'site-staff',display_name:'测试',password},303);
    await operator('login');await operator('login',{action:'login',username:'site-staff',password},303);
    await operator('home');await operator('site-settings',null,403);
    const save={action:'site-save',scheme:'https',address:'RADIO.example.org:8443/desk/'};
    await operator('home',save,403);
    await guest('site-settings',null,303);
    const launch=async()=>await guest('launch',null,303,{'X-Forwarded-Host':'spoof.invalid'});
    assert.equal((await launch()).location,'index.php');
    assert.match((await guest('install')).html,/添加到主屏幕/);
    assert.match((await admin('')).html,/管理工作台/);
    assert.match((await guest('')).html,/管理员登录/);
    await admin('site-settings',{...save,csrf:'bad'},403);
    await admin('site-settings',{...save,address:'user:password@example.org'},422);
    await admin('site-settings',save,303);
    const configured='https://radio.example.org:8443/desk/';
    assert.equal((await launch()).location,configured+'index.php');
    assert.match((await guest('install')).html,/https:\/\/radio\.example\.org:8443\/desk\/index\.php\?view=install/);
    const proxy=await client(base)('login',null,200,{'X-Forwarded-Proto':'https'});
    assert.match(proxy.headers.get('set-cookie'),/;\s*secure/i);
    assert.match(proxy.headers.get('cache-control'),/no-store/);
    assert.match((await admin('site-settings')).html,/外部 SSL/);
    await admin('site-settings',{...save,address:''},303);
    assert.equal((await launch()).location,'index.php');
    const origin='http://127.0.0.1:'+httpPort+'/radio/';
    await admin('site-settings',{...save,scheme:'http',address:origin},303);
    const target=async()=> (await admin('site-settings')).html;
    const initial=await target();
    const base_id=initial.match(/name="base_id" value="([0-9a-f]+)"/)[1];
    const enable={action:'site-tls',task:'enable',mode:'upload',base_id,confirm:'1',port:await port()};
    const pair=JSON.parse(run('tests/site-tls.php','--fixture'));
    const cert={certificate:new Blob([pair.certificate]),private_key:new Blob([pair.key])};
    await admin('site-settings',{...enable,...cert,confirm:''},422);
    await admin('site-settings',{...enable,mode:'auto'},422); // 回环地址禁止请求公网证书
    await admin('site-settings',{...enable,...cert,private_key:new Blob(['broken'])},422);
    assert.equal((await launch()).location,origin+'index.php');
    assert.doesNotMatch(await target(),/name="scheme"[^>]*disabled/);
    console.log('PASS: manifest, icons, public launch, admin permissions, URL precedence, Nginx and certificate rejection');
    if (!hasCaddy) {console.log('SKIP: set QSL_ADMIN_CADDY for the real local HTTPS checks');return;}
    const stop=async html=>{
      const revision=html.match(/name="revision" value="([a-f0-9]+)"/)[1];
      await admin('site-settings',{action:'site-tls',task:'disable',revision},303);
      await eventually(async()=>!/name="scheme"[^>]*disabled/.test(await target()),'关闭后未解除锁定');
      assert.equal((await launch()).location,origin+'index.php');
    };
    busy=await listen();
    await admin('site-settings',{...enable,...cert,port:busy.address().port},303);
    const occupied=await eventually(async()=>{const html=await target();return html.includes('端口已被占用')&&html;},'未发现端口冲突');
    assert.equal((await launch()).location,origin+'index.php');
    await stop(occupied);
    await admin('site-settings',{...enable,...cert},303);
    let state='';
    const ready=await eventually(async()=>{
      const html=await target();
      state=html.match(/<div class="notice [^"]+" role="status">([^<>]*)/g)?.at(-1)||'';
      return html.includes('HTTPS 已验证并启用')&&html;
    },'HTTPS 未生效').catch(e=>{throw new Error(e.message+' '+state);});
    const tls='https://127.0.0.1:'+enable.port+'/radio/';
    assert.equal((await launch()).location,tls+'index.php');
    assert.match(ready,/name="scheme"[^>]*disabled/);
    assert.match(ready,/value="https" selected/);
    assert.match(ready,/name="address"[^>]*disabled/);
    await admin('site-settings',{...save,scheme:'http',address:'127.0.0.1'},422);
    assert.equal((await launch()).location,tls+'index.php');
    const reply=await viaTls(tls+'index.php?view=login',pair.certificate);
    assert.equal(reply.status,200);
    assert.match(reply.data,/73Desk · 电波有信/);
    assert.match(reply.headers['set-cookie'][0],/;\s*secure/i);
    assert.equal((await viaTls(tls+'manifest.webmanifest',pair.certificate)).status,200);
    const checkEncrypted=run('-r','require "lib/app.php";echo str_contains(query(database(),"SELECT value FROM settings WHERE name=?",["site_tls"])->fetchColumn(),"BEGIN") ? "plaintext":"protected";');
    assert.equal(checkEncrypted,'protected');
    await stop(ready);
    assert.match(await target(),/value="http" selected/);
    await assert.rejects(viaTls(tls+'73desk.svg',pair.certificate));
    assert.doesNotMatch(logs,/PHP (Fatal|Warning|Notice)|BEGIN PRIVATE KEY/);
    console.log('PASS: local Caddy TLS on loopback, subpath, occupied port, forced HTTPS, server lock and HTTP restoration');
  } catch (e) {
    console.error(logs.split('\n').filter(v=>/Fatal|Warning|Exception|失败|未启动|错误/.test(v)).slice(-6));
    throw e;
  } finally {
    if(busy)busy.close();
    if(server.exitCode===null) run('bin/gateway.php','--stop');
    const timeout=setTimeout(()=>server.kill(),9000);
    await done;clearTimeout(timeout);
    for(const f of await fs.readdir(data,{recursive:true})) {
      const pathName=path.join(data,f);
      if((await fs.stat(pathName)).isFile()) assert.ok(!(await fs.readFile(pathName)).includes('BEGIN PRIVATE KEY'),'私钥未被保护');
    }
    if(path.dirname(data)===path.resolve(os.tmpdir()) && path.basename(data).startsWith('73desk-site-')) await fs.rm(data,{recursive:true,force:true});
  }
}
main().catch(e=>{console.error(e);process.exitCode=1;});
