const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const http = require('node:http');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {setTimeout: delay} = require('node:timers/promises');
const {crc32, deflateSync} = require('node:zlib');

const key = () => randomBytes(16).toString('hex');
const apiKey = key();
const badKey = key();
const php = process.env.QSL_ADMIN_PHP || 'php';
const probe = spawnSync(php,['-r','exit(extension_loaded("gd") ? 0 : 1);'],{windowsHide:true});
if (probe.error) throw probe.error;
const gd = probe.status===0 ? [] : ['-d','extension=gd'];
const qso = {station_call:'TEST1A', peer_call:'TEST3B', qso_date:'2024-01-15', qso_time:'03:45',
  frequency:'14.074', band:'20m', mode:'FT8', rst_sent:'-05', rst_received:'+01', reply:'PLS', uncertain:['rst_sent']};
const second = {...qso, qso_time:'05:35', frequency:'7.025', band:'40m', mode:'CW', rst_sent:'599', rst_received:'579', uncertain:[]};

// 不读取本机照片。每一面使用不同的合成灰度图，模拟模型只依据请求顺序返回通联。
function photo(seed) {
  const u32 = n => { const b = Buffer.alloc(4); b.writeUInt32BE(n); return b; };
  function chunk(type, bytes) {
    const body = Buffer.concat([Buffer.from(type), bytes]);
    return Buffer.concat([u32(bytes.length), body, u32(crc32(body))]);
  }
  const width = 640, height = 400;
  const pixels = Buffer.alloc((width+1)*height, 245);
  for (let y=0; y<height; y++) {
    const offset = y*(width+1);
    pixels[offset] = 0;
    if (y%40 < 4) pixels.fill(35*seed, offset+40, offset+width-40);
  }
  return new File([Buffer.from('89504e470d0a1a0a','hex'),
    chunk('IHDR',Buffer.concat([u32(width),u32(height),Buffer.from([8,0,0,0,0])])),
    chunk('tEXt',Buffer.from('Comment\0sensitive-fixture')),
    chunk('IDAT',deflateSync(pixels)),chunk('IEND',Buffer.alloc(0))], 'private-'+seed+'.png',{type:'image/png'});
}

const requests = [];
const mock = http.createServer(async (req,res) => {
  let body = '';
  for await (const data of req) body += data;
  requests.push({path:req.url, auth:req.headers.authorization, body:JSON.parse(body)});
  res.setHeader('Content-Type','application/json');
  if (requests.length===1) {
    res.writeHead(401);
    return res.end(JSON.stringify({error:{message:'secret upstream text '+apiKey}}));
  }
  const qsos = requests.length===2 ? [qso,second,{...second,qso_time:'08:55'}] : [{...qso,station_call:'TEST2A',peer_call:'TEST4C'}];
  res.end(JSON.stringify({choices:[{message:{content:JSON.stringify({qsos})}}]}));
});

function client(base) {
  let cookie='', csrf='';
  async function request(params, data, status) {
    const url = new URL('index.php',base);
    url.search = new URLSearchParams(typeof params==='string' ? {view:params} : params);
    const init = {redirect:'manual', headers:{cookie}, signal:AbortSignal.timeout(10000)};
    if (data) {
      const body = new FormData();
      for (const [name,value] of Object.entries({csrf,...data})) {
        for (const v of Array.isArray(value) ? value : [value]) body.append(name,v);
      }
      Object.assign(init,{method:'POST', body});
    }
    const res = await fetch(url,init);
    for (const c of res.headers.getSetCookie()) if (c.startsWith('qsl_admin_private=')) cookie=c.split(';')[0];
    const bytes = Buffer.from(await res.arrayBuffer());
    const html = bytes.toString();
    const token = html.match(/name="csrf" value="([^"]+)"/);
    if (token) csrf=token[1];
    assert.ok(!html.includes(apiKey) && !html.includes(badKey) && !html.includes('secret upstream text'), '模型凭据或原始报错出现在响应中');
    if (status) assert.equal(res.status,status,(data?.action||url.search)+' '+html.slice(-800));
    const location = res.headers.get('location');
    return {html, bytes, headers:res.headers, status:res.status,
      next:location && Object.fromEntries(new URL(location,base).searchParams)};
  }
  return {request, page:async p=>(await request(p,null,200)).html, post:async (p,d)=>(await request(p,d,303)).next};
}

async function listen(server) {
  server.listen(0,'127.0.0.1');
  await once(server,'listening');
  return 'http://127.0.0.1:'+server.address().port+'/';
}

async function serve(scratch,endpoint,enabled,check) {
  const listener = net.createServer();
  const base = await listen(listener);
  await new Promise(resolve=>listener.close(resolve));
  const env = {...process.env, QSL_ADMIN_DATA_DIR:scratch, QSL_ADMIN_SESSION_NAME:'qsl_admin_private', QSL_ADMIN_SCAN_ENDPOINT:endpoint,
    QSL_ADMIN_SCAN_MODEL:enabled?'fixture-vision':'local-sample-only', QSL_ADMIN_SCAN_API_KEY:apiKey, QSL_ADMIN_SCAN_TIMEOUT:'5',
    NO_PROXY:'127.0.0.1', no_proxy:'127.0.0.1'};
  if (enabled) env.QSL_ADMIN_SCAN_ENABLED='1';
  else delete env.QSL_ADMIN_SCAN_ENABLED;
  const flags=[...gd];
  if (endpoint==='') {
    // 既不读取真实服务密钥，也不允许进程发出真实 cURL 请求。
    Object.assign(env,{QSL_ADMIN_SCAN_API_KEY:'',QSL_ADMIN_SCAN_MODEL:'',QSL_BAILIAN_FIXTURE:apiKey});
    flags.push('-d','disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo,curl_errno',
      '-d','auto_prepend_file="'+path.resolve(__dirname,'bailian-fixture.php').replaceAll('\\','/')+'"');
  }
  const child = spawn(php, [...flags,'-S',new URL(base).host,
    '-t',path.resolve(__dirname,'../public')],{windowsHide:true,env,stdio:['ignore','ignore','pipe']});
  let logs = '';
  child.stderr.on('data',v=>logs+=v);
  const closed = once(child,'close');
  try {
    for (let i=0; i<50; i++) {
      try { await fetch(base,{redirect:'manual'}); break; } catch { await delay(100); }
    }
    await check(base,scratch);
    assert.ok(!logs.includes(apiKey) && !logs.includes(badKey) && !logs.includes('secret upstream text'));
    assert.doesNotMatch(logs,/PHP (Fatal|Warning|Notice)|73Desk (Error|PDOException)/);
  } finally {
    child.kill();
    await closed;
  }
}

const adminPassword=key(), operatorPassword=key();
const upload = (images,layout='single')=>({action:'scan-upload',request_key:key(),layout,'photos[]':images});
async function state(user,p) {
  const page = await user.page(p);
  const version = page.match(/name="version" value="(\d+)"/);
  assert.ok(version, '缺少版本号');
  return {batch:p.batch,version:version[1]};
}
function row(card,index,record,station='1') {
  const {station_call,uncertain,...fields} = record;
  return Object.fromEntries(Object.entries({...fields,station_id:station,selected:'1'}).map(([k,v])=>[`rows[${card}][${index}][${k}]`,v]));
}
const read = {action:'scan-read',consent:'1',item:'0'};
const review = {action:'scan-review',card_date:'2024-01-20',complete:'1'};

async function setup(base) {
  const admin = client(base);
  await admin.page('setup');
  await admin.post('setup',{action:'setup',username:'scan-admin',password:adminPassword,display_name:'测试管理员'});
  await admin.page('home');
  for (const callsign of ['TEST1A','TEST2A']) await admin.post('stations',{action:'station-add',callsign,name:'仅本地台站'});
  await admin.post('accounts',{action:'new-user',username:'scan-operator',password:operatorPassword,display_name:'测试工作人员'});
  assert.doesNotMatch(await admin.page('scan-settings'),/name="api_key"/);
  await admin.request('scan-settings',{action:'ai-config',operation:'test-scan',provider:'bailian',api_key:badKey},422);

  // 即使其余参数齐备，未显式启用时也不许外发。
  const p = await admin.post('scan',upload([photo(1)]));
  const draft = await state(admin,p);
  await admin.request(p,{...draft,...read},422);
  assert.equal(requests.length,0);
  await admin.post(p,{...await state(admin,p),action:'scan-discard'});
  assert.equal((await admin.request({view:'scan-image',batch:p.batch,photo:'0'})).status,404);
}

async function checkSettings(base,scratch) {
  const admin=client(base), staff=client(base), view={view:'scan-settings',provider:'bailian'};
  const common={action:'ai-config',provider:'bailian',agent_model:'qwen3.5-flash',scan_model:'qwen3.5-flash'};
  const save={...common,operation:'save',scan_enabled:'1',api_key:apiKey};
  const test={...common,operation:'test-scan',ajax:'1'};
  const clear={...common,operation:'clear',confirm_clear:'1'};
  assert.equal((await staff.request(view,null,303)).next.view,'login');
  for (const [user,username,password] of [[admin,'scan-admin',adminPassword],[staff,'scan-operator',operatorPassword]]) {
    await user.page('login');
    await user.post('login',{action:'login',username,password});
    await user.page('home');
  }
  assert.match(await admin.page('accounts'),/view=scan-settings/);
  assert.match(await admin.page('scan'),/view=scan-settings/);
  assert.doesNotMatch(await staff.page('scan'),/view=scan-settings/);
  await staff.request(view,null,403);
  for (const d of [save,test,clear]) await staff.request('home',d,403);
  const initial=await admin.page(view);
  assert.match(initial,/type="password" name="api_key"/);
  await admin.request(view,{...save,csrf:'invalid'},403);
  await admin.request(view,{...save,api_key:''},422);
  await admin.request(view,{...save,api_key:apiKey+'\r\nX: test'},422);
  const unsaved=await admin.request(view,{...test,api_key:apiKey,endpoint:'http://127.0.0.1:1/'},200);
  assert.match(JSON.parse(unsaved.html).message,/连接成功.*尚未保存/);
  assert.match(await admin.page(view),/尚未填写/);
  await admin.post(view,{...save,scan_enabled:'0'});
  assert.match(await admin.page(view),/已加密保存/);
  assert.match(await staff.page('scan'),/尚未启用/);
  assert.equal((await fs.stat(path.join(scratch,'bailian.key'))).size,32);
  const rejected=await admin.request(view,{...test,api_key:badKey},422);
  assert.match(JSON.parse(rejected.html).message,/拒绝访问/);
  const saved=await admin.request(view,test,200);
  assert.match(JSON.parse(saved.html).message,/连接成功/);
  assert.doesNotMatch(await admin.page('cards'),/TEST3B/);
  assert.doesNotMatch(await admin.page('scan'),/我的待处理批次/);
  await admin.post(view,{...save,api_key:''});
  assert.match(await staff.page('scan'),/qwen3\.5-flash/);
  const batch=await staff.post('scan',upload([photo(1)]));
  const target=(await staff.page(batch)).match(/name="target" value="([a-f0-9]{64})"/)[1];
  await staff.post(batch,{...await state(staff,batch),...read,target});
  assert.match(await staff.page(batch),/TEST3B/);
  await staff.post(batch,{...await state(staff,batch),action:'scan-discard'});
  // 新输入的密钥只有保存后才会替换。测试结果、数据库和会话均不得含有明文。
  await admin.post(view,{...save,api_key:badKey});
  await admin.request(view,test,422);
  await admin.post(view,save);
  await admin.request(view,test,200);
  assert.match(JSON.parse((await admin.request(view,test,422)).html).message,/频繁/);
  for (const name of await fs.readdir(scratch,{recursive:true})) {
    const file=path.join(scratch,name);
    if ((await fs.stat(file)).isFile()) {
      const bytes=await fs.readFile(file);
      assert.ok(!bytes.includes(apiKey) && !bytes.includes(badKey),'凭据出现在持久文件中');
    }
  }
  await admin.request(view,{...clear,confirm_clear:''},422);
  await admin.post(view,clear);
  assert.match(await admin.page(view),/尚未填写/);
  assert.match(await staff.page('scan'),/尚未启用/);
  console.log('PASS: 百炼管理员权限、测试新旧密钥、失败不覆盖、加密保存、启停与清除、测试限流');
  await checkProviders(admin,staff,scratch);
}

async function checkProviders(admin,staff,scratch) {
  const view=provider=>({view:'scan-settings',provider});
  const token=html=>html.match(/name="target" value="([a-f0-9]{64})"/)[1];
  const agentKey=html=>html.match(/name="request_key" value="([a-f0-9]{32})"/)[1];
  const config=(provider,model)=>({action:'ai-config',provider,operation:'save',api_key:apiKey+'-'+provider,
    agent_model:model,scan_model:model,agent_enabled:'1',scan_enabled:'1'});
  const ds=config('deepseek','deepseek-flash');
  const mi=config('mimo','mimo-v2.6-flash');
  const initial=await admin.page('scan-settings');
  assert.match(initial,/用于 73 Copilot/);
  assert.equal((initial.match(/value="deepseek-flash" selected/g)||[]).length,2);
  assert.match(initial,/DeepSeek V4\.1 Flash 1214/);
  await admin.request(view('mimo'),{...mi,api_key:'tp-fixture'},422);
  await admin.request(view('deepseek'),{...ds,scan_model:'deepseek-v4-pro'},422);
  await admin.request(view('deepseek'),{...ds,agent_model:'missing'},422);
  await admin.request(view('deepseek'),{...ds,provider:'mimo'},422);
  assert.match(await admin.page('scan-settings'),/DeepSeek V4\.1 Flash 1214/);
  for (const entry of [ds,mi]) {
    const target=view(entry.provider);
    for (const operation of ['test-agent','test-scan']) {
      const res=await admin.request(target,{...entry,operation,ajax:'1',endpoint:'https://invalid.example'},200);
      assert.match(JSON.parse(res.html).message,/连接成功/);
    }
    await admin.post(target,{...entry,agent_enabled:'0',scan_enabled:'0'});
    assert.equal((await fs.stat(path.join(scratch,entry.provider+'.key'))).size,32);
    assert.match(await admin.page(target),/已加密保存/);
    assert.match(await staff.page('agent'),/尚未启用/);
  }
  await admin.post(view('deepseek'),{...ds,api_key:''});
  const draft=await staff.post('scan',upload([photo(2)]));
  const details=await staff.page(draft);
  assert.match(details,/DeepSeek 官方.*DeepSeek V4\.1 Flash 1214/);
  const submit={...await state(staff,draft),...read,target:token(details)};
  const page=await staff.page('agent');
  const ask={action:'agent-ask',request_key:agentKey(page),target:token(page),question:'帮我查 TEST3B 的台账'};
  await staff.request('agent',{...ask,csrf:'bad'},403);
  await staff.post('agent',ask);
  await staff.post('agent',ask);
  const result=await staff.page('agent');
  assert.match(result,/view=cards&amp;q=TEST3B/);
  assert.match(result,/&lt;em&gt;模拟回答/);
  assert.equal((result.match(/模拟回答/g)||[]).length,1);
  assert.doesNotMatch(await admin.page('agent'),/模拟回答/);
  await admin.post(view('mimo'),{...mi,api_key:'',scan_enabled:'0'});
  await staff.request('agent',{...ask,request_key:key()},422);
  const switched=await staff.page('agent');
  assert.doesNotMatch(switched,/模拟回答/);
  assert.match(switched,/小米 MiMo/);
  assert.match(await staff.page(draft),/DeepSeek 官方/);
  await admin.post(view('mimo'),{...mi,api_key:''});
  await staff.request(draft,submit,422);
  const active=await staff.page(draft);
  assert.match(active,/小米 MiMo/);
  await staff.post(draft,{...submit,target:token(active)});
  assert.match(await staff.page(draft),/TEST3B/);
  await staff.post(draft,{...await state(staff,draft),action:'scan-discard'});
  for(const entry of [mi,ds]) await admin.post(view(entry.provider),{action:'ai-config',provider:entry.provider,operation:'clear',confirm_clear:'1'});
  assert.match(await staff.page('agent'),/尚未启用/);
  assert.match(await staff.page('scan'),/尚未启用/);
  console.log('PASS: 三服务商隔离、独立对话与识卡选择、跨模型会话隔离、变更后重新授权');
}

async function check(base) {
  const admin=client(base), staff=client(base), member=client(base);
  assert.equal((await staff.request('scan')).next.view,'login');
  await member.page('register');
  await member.post('register',{action:'register',username:'scan-member',password:key(),callsign:'TEST3B'});
  await member.page('mine');
  assert.equal((await member.request('scan')).next.view,'login');
  assert.equal((await member.request('agent')).next.view,'login');
  assert.equal((await member.request('scan-settings')).next.view,'login');
  for (const [user,username,password] of [[admin,'scan-admin',adminPassword],[staff,'scan-operator',operatorPassword]]) {
    await user.page('login');
    await user.post('login',{action:'login',username,password});
    await user.page('scan');
  }

  await staff.request('scan',upload([new File(['invalid'],'fake.png',{type:'image/png'})]),422);
  await staff.request('scan',upload([photo(1)],'paired'),422);
  const batchUpload = upload([1,2,3,4].map(photo),'paired');
  const p = await staff.post('scan',batchUpload);
  assert.deepEqual(await staff.post('scan',batchUpload),p);
  assert.match(p.batch,/^[a-f0-9]{32}$/);
  const image = {view:'scan-image',batch:p.batch,photo:'0'};
  const file = await staff.request(image,null,200);
  assert.match(file.headers.get('content-type'),/^image\/jpeg/);
  assert.match(file.headers.get('cache-control'),/no-store/);
  assert.ok(file.bytes.length>100);
  assert.ok(!file.bytes.includes('sensitive-fixture'));
  await admin.request(image,null,404);
  await admin.request(p,null,404);
  const initial = await state(staff,p);
  read.target=(await staff.page(p)).match(/name="target" value="([a-f0-9]{64})"/)[1];
  await staff.request(p,{...initial,...read,csrf:'bad'},403);
  await staff.request(p,{...initial,...read,consent:''},422);
  await staff.request(p,{...initial,...read,target:'different'},422);
  assert.equal(requests.length,0);

  await staff.post(p,{...initial,...read});
  assert.match(await staff.page(p),/拒绝访问/);
  await staff.request(p,{...initial,...read},422);
  assert.equal(requests.length,1);
  await staff.post(p,{...await state(staff,p),...read});
  const before = await state(staff,p);
  const progress = await staff.request(p,{...before,...read,item:'1',progress:'1'},200);
  assert.match(progress.headers.get('content-type'),/^application\/json/);
  assert.deepEqual(JSON.parse(progress.html),{success:true,version:Number(before.version)+1});
  assert.equal(requests.length,3);
  for (const req of requests) {
    assert.equal(req.path,'/v1/chat/completions');
    assert.ok(req.auth==='Bearer '+apiKey);
    assert.equal(req.body.model,'fixture-vision');
    const images = req.body.messages.flatMap(m=>m.content).filter(v=>v.type==='image_url');
    assert.equal(images.length,2);
    assert.ok(images[0].image_url.url!==images[1].image_url.url);
    for (const img of images) {
      assert.match(img.image_url.url,/^data:image\/jpeg;base64,/);
      assert.ok(!Buffer.from(img.image_url.url.split(',')[1],'base64').includes('sensitive-fixture'));
    }
    assert.doesNotMatch(JSON.stringify(req.body),/仅本地台站|private-\d+\.png/);
  }
  const preview = await staff.page(p);
  for (const value of ['TEST3B','TEST4C','03:45','05:35','08:55']) assert.ok(preview.includes(value),value);
  assert.doesNotMatch(preview,/\[selected\]"[^>]+checked/);
  for (const i of [0,1]) {
    const select = preview.split(`name="rows[${i}][0][station_id]"`)[1]?.split('</select>')[0];
    assert.ok(select?.includes(`value="${i+1}" selected`),'应匹配在管台站');
  }

  const data = {...review,...row(0,0,{...qso,rst_sent:'-09'}),...row(0,1,second),
    ...row(1,0,{...qso,peer_call:'TEST4C'},'2')};
  await staff.request(p,{...await state(staff,p),...data,complete:''},422);
  const draft = await staff.post(p,{...await state(staff,p),...data,save_only:'1'});
  assert.match(await staff.page(draft),/草稿已保存/);
  assert.match(await staff.page(p),/value="-09"/);
  await staff.request(p,{...await state(staff,p),...data,action:'scan-confirm',checked:'1'},422);
  await staff.request(p,{...await state(staff,p),...data,'rows[0][1][station_id]':'2'},422);
  const confirm = await staff.post(p,{...await state(staff,p),...data});
  assert.equal(confirm.confirm,'1');
  assert.match(await staff.page(confirm),/核实发出报告/);
  assert.doesNotMatch(await staff.page('cards'),/TEST3B|TEST4C/);
  const save = {...await state(staff,confirm),action:'scan-confirm',checked:'1'};
  await staff.request(confirm,{...save,checked:''},422);

  // 校对后另一名管理员停用第二个台站，不能只写进第一张。
  const toggle = active=>admin.post('stations',{action:'station-edit',id:'2',active,name:'仅本地台站'});
  await toggle('0');
  await staff.request(confirm,save,422);
  assert.doesNotMatch(await staff.page('cards'),/TEST3B|TEST4C/);
  await toggle('1');
  const done = await staff.post(confirm,save);
  assert.deepEqual(await staff.post(confirm,save),done);
  assert.match(await staff.page(done),/view=print/);
  const batchPrint = {view:'print',type:'scan',id:p.batch};
  const sheet = await staff.page(batchPrint);
  assert.deepEqual(Array.from(sheet.matchAll(/data-code="([^"]+)"/g),m=>m[1]).sort(),
    ['TEST3B-20240120-0001','TEST4C-20240120-0001']);
  await admin.request(batchPrint,null,404);
  await staff.request(image,null,404);
  assert.match(await staff.page('cards'),/2 条记录 · 2 张卡片/);
  const detail = {view:'card',id:'1'};
  const card = await staff.page(detail);
  for (const value of ['TEST3B','03:45','-09','05:35','7.025']) assert.ok(card.includes(value),value);
  assert.doesNotMatch(card,/08:55/);
  assert.match(await staff.page({view:'print',type:'card',id:'1'}),/TEST3B-20240120-0001/);

  // 旧的联系人表单不能覆盖通联。两条通联可在卡片详情中一起修订。
  await staff.post(detail,{action:'card-edit',id:'1',version:'1',notes:'本地备注',mode:'AM'});
  assert.match(await staff.page(detail),/value="FT8"/);
  const edits = {action:'scan-details',id:'1',version:'2'};
  for (const [i,record] of [qso,second].entries()) {
    for (const k of ['qso_date','qso_time','frequency','band','mode','rst_sent','rst_received','reply']) {
      edits[`qsos[${i}][${k}]`]=record[k];
    }
  }
  edits['qsos[1][rst_received]']='559';
  await staff.post(detail,edits);
  await staff.request(detail,edits,422);
  const updated = await staff.page(detail);
  for (const value of ['-05','559','本地备注']) assert.ok(updated.includes(value),value);

  // 单面人工录入命中同卡第二条通联，未经单独确认不能入账。
  const single = await staff.post('scan',upload([photo(5)]));
  const duplicate = await staff.post(single,{...await state(staff,single),...review,...row(0,0,second)});
  assert.match(await staff.page(duplicate),/allow_duplicate/);
  const duplicateSave = {...await state(staff,duplicate),action:'scan-confirm',checked:'1'};
  await staff.request(duplicate,duplicateSave,422);
  assert.match(await staff.page('cards'),/2 条记录 · 2 张卡片/);
  await staff.post(duplicate,{...duplicateSave,allow_duplicate:'1'});
  assert.match(await staff.page('cards'),/3 条记录 · 3 张卡片/);

  // 校对后别人在台账补录了相同通联，旧确认页勾选放行也必须先重新查重。
  const pending = await staff.post('scan',upload([photo(6)]));
  const changes = {...review,...row(0,0,{...qso,peer_call:'TEST5D'})};
  const old = await staff.post(pending,{...await state(staff,pending),...changes});
  assert.doesNotMatch(await staff.page(old),/allow_duplicate/);
  const approve = {action:'scan-confirm',checked:'1',allow_duplicate:'1'};
  const stale = {...await state(staff,old),...approve};
  await admin.post('new-card',{action:'card-add',request_key:key(),station_id:'1',peer_call:'TEST5D',
    direction:'in',quantity:'1',card_date:review.card_date,qso_date:qso.qso_date,band:qso.band,mode:qso.mode});
  await staff.request(old,stale,422);
  assert.match(await staff.page('cards'),/4 条记录 · 4 张卡片/);
  const fresh = await staff.post(pending,{...await state(staff,pending),...changes});
  assert.match(await staff.page(fresh),/TEST5D-20240120-0001/);
  await staff.post(fresh,{...await state(staff,fresh),...approve});
  assert.match(await staff.page('cards'),/5 条记录 · 5 张卡片/);
  assert.equal(requests.length,3);
}

(async()=>{
  const scratch=await fs.mkdtemp(path.join(os.tmpdir(),'qsl-scan-check-'));
  try {
    const endpoint=(await listen(mock))+'v1/chat/completions';
    await serve(scratch,endpoint,false,setup);
    await serve(scratch,'',false,checkSettings);
    await serve(scratch,endpoint,true,check);
    console.log('PASS: 识卡授权、私有图片、模拟服务与重试、多卡多通联、校对、确认、重放、重复及原有卡签');
  } finally {
    mock.close();
    if (path.dirname(scratch)===path.resolve(os.tmpdir()) && path.basename(scratch).startsWith('qsl-scan-check-')) {
      await fs.rm(scratch,{recursive:true,force:true});
    }
  }
})().catch(e=>{ console.error(e); process.exitCode=1; });
