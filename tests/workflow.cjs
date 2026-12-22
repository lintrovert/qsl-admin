const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {randomBytes} = require('node:crypto');
const {setTimeout: delay} = require('node:timers/promises');
const {checkRecovery} = require('./recovery.cjs');
const {checkEmailRecovery} = require('./email-recovery.cjs');
const key=()=>randomBytes(16).toString('hex');

function client(base) {
  let cookie='', csrf='';
  async function request(view,params={},data) {
    const url=new URL('index.php',base);url.search=new URLSearchParams({view,...params});
    const init={redirect:'manual',headers:{cookie}};
    if (data) {
      init.method='POST';const fields={csrf,...data};
      if (Object.values(fields).some(v=>v instanceof Blob)) {
        const body=new FormData();for (const [k,v] of Object.entries(fields)) body.append(k,v);init.body=body;
      } else init.body=new URLSearchParams(fields);
    }
    const r=await fetch(url,init);const html=await r.text();
    for(const c of r.headers.getSetCookie()) if(c.startsWith('qsl_admin_private=')) cookie=c.split(';')[0];
    const token=html.match(/name="csrf" value="([^"]+)"/);
    if(token) csrf=token[1];
    const loc=r.headers.get('location');
    return {html,status:r.status,next:loc&&new URL(loc,base).searchParams};
  }
  return {request,async page(view,params={}){const r=await request(view,params);assert.equal(r.status,200,r.html.slice(-850));return r.html;},
    async post(view,data,params={}){const r=await request(view,params,data);assert.equal(r.status,303,r.html.slice(-1400));return r.next;}};
}

async function check(base,php,scratch) {
  const adminPassword=key(), memberPassword=key(), otherPassword=key();
  const admin=client(base),member=client(base),guest=client(base),other=client(base);
  const welcome=await admin.page('setup');
  for (const text of ['73Desk · 电波有信','73Desk – Intelligent QSL Management System','让每一次通联，都有回音。','Every Contact, A Lasting Memory.','73desk.svg']) assert.ok(welcome.includes(text),text);
  await admin.post('setup',{action:'setup',username:'test-admin',password:adminPassword,display_name:'测试管理员'});
  assert.match(await admin.page('home'),/>73 Copilot<\/a>/);
  assert.match(await admin.page('agent'),/<title>73 Copilot · 73Desk · 电波有信<\/title>/);
  for(const callsign of ['TEST1A','TEST2A']) await admin.post('stations',{action:'station-add',callsign,name:'测试托管台站'});
  await admin.post('new-card',{action:'card-add',request_key:key(),station_id:'2',peer_call:'B5/TEST3A/P',direction:'in',card_date:'2024-01-15',quantity:'3',notes:'private-internal-note'});
  await admin.post('new-card',{action:'card-add',request_key:key(),station_id:'1',peer_call:'TEST3B',direction:'out',card_date:'2024-01-15',quantity:'1'});
  assert.match(await admin.page('cards',{station_id:'2'}),/B5\/TEST3A\/P/);
  assert.doesNotMatch(await admin.page('cards',{station_id:'1'}),/B5\/TEST3A\/P/);
  assert.equal((await guest.request('apply')).next.get('view'),'member-login');
  await member.page('register');await member.post('register',{action:'register',username:'member-one',password:memberPassword,callsign:'TEST3A'});
  await member.page('apply');
  const payload={action:'apply',request_key:key(),station_id:'1',quantity:'1',recipient:'测试收件人',address:'测试地址',qso_date:'2024-01-15',mode:'CW'};
  assert.equal((await member.request('apply',{},payload)).status,422);
  const proof=new Blob([Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1kAAAAASUVORK5CYII=','base64')],{type:'image/png'});
  await member.post('apply',{...payload,proof});await member.post('apply',payload);
  assert.doesNotMatch(await member.page('mine'),/B5\/TEST3A\/P-20240115/);
  assert.equal((await admin.request('review',{id:'1'},{action:'approve',id:'1'})).status,422);
  assert.equal((await member.request('proof-file',{id:'1'})).next.get('view'),'login');
  await admin.post('verify',{action:'verify',id:'1',decision:'approved'},{id:'1'});
  assert.equal((await admin.request('review',{id:'1'},{action:'approve',id:'1',card_id:'2'})).status,422);
  const card=(await admin.post('review',{action:'approve',id:'1'},{id:'1'})).get('id');
  assert.equal((await admin.post('review',{action:'approve',id:'1'},{id:'1'})).get('id'),card);
  assert.match(await admin.page('print',{type:'address',id:card}),/测试地址/);
  await admin.post('card',{action:'card-send',id:card,version:'1',sent_date:'2024-01-15',carrier:'测试邮寄',tracking:'TEST-123'},{id:card});
  const own=await member.page('mine');assert.match(own,/我的 QSL · 73Desk · 电波有信/);assert.match(own,/TEST-123/);assert.match(own,/B5\/TEST3A\/P/);
  assert.doesNotMatch(own,/TEST3B|private-internal-note/);
  await other.page('register');await other.post('register',{action:'register',username:'member-two',password:otherPassword,callsign:'TEST3B',proof});
  await admin.post('verify',{action:'verify',id:'2',decision:'approved'},{id:'2'});await other.page('mine');
  assert.equal((await other.request('mine',{}, {action:'member-sign',id:card})).status,422);
  await other.post('apply',{...payload,request_key:key(),recipient:'测试收件人乙',address:'收件地址乙'});
  const linked=await admin.post('review',{action:'approve',id:'2',card_id:'2'},{id:'2'});
  assert.equal(linked.get('id'),'2');
  assert.match(await admin.page('print',{type:'address',id:'2'}),/收件地址乙/);
  await member.post('mine',{action:'member-sign',id:card});assert.match(await member.page('mine'),/已签收/);
  await member.post('mine',{action:'logout'});assert.equal((await member.request('apply')).next.get('view'),'member-login');
  await member.page('member-login');assert.equal((await member.post('member-login',{action:'member-login',username:'member-one',password:memberPassword})).get('view'),'apply');
  assert.match(await guest.page('reference',{q:'JARL'}),/Matsue/i);
  const ranges=await guest.page('reference',{zone:'0',province:'西藏',series:'H'});
  assert.match(ranges,/BH0GA – BH0LZ/);assert.match(ranges,/BH0GAA – BH0LZZ/);
  assert.equal((await guest.request('unknown-page')).status,404);
  await checkRecovery({base,php,scratch,client,admin,member,other,adminPassword,memberPassword});
  await checkEmailRecovery({base,php,scratch,client,admin});
  console.log('PASS: managed stations, isolated ledgers, login and application, license review, private member history, approval replay, direct shipping, signature, reference lookup and unknown-page handling');
}

(async()=>{
  const scratch=await fs.mkdtemp(path.join(os.tmpdir(),'73desk-check-'));
  const listener=net.createServer().listen(0,'127.0.0.1');await once(listener,'listening');const port=listener.address().port;await new Promise(r=>listener.close(r));
  const php=process.env.QSL_ADMIN_PHP||'php';
  const child=spawn(php,['-S','127.0.0.1:'+port,'-t',path.resolve(__dirname,'../public')],{windowsHide:true,env:{...process.env,QSL_ADMIN_DATA_DIR:scratch,QSL_ADMIN_SESSION_NAME:'qsl_admin_private'},stdio:['ignore','ignore','pipe']});
  let logs='';child.stderr.on('data',v=>logs+=v);const closed=once(child,'close');const url='http://127.0.0.1:'+port+'/';
  try {
    for(let i=0;i<50;i++){try{await fetch(url);break;}catch{await delay(100);}}
    for(const version of ['1','2','3']) {
      const migrationDir=path.join(scratch,'upgrade-'+version);await fs.mkdir(migrationDir);
      const migration=spawn(php,[path.resolve(__dirname,'recovery-migration.php'),version],{windowsHide:true,env:{...process.env,QSL_ADMIN_DATA_DIR:migrationDir},stdio:['ignore','inherit','inherit']});
      assert.equal((await once(migration,'exit'))[0],0,'recovery migration');
    }
    await check(url,php,scratch);assert.doesNotMatch(logs,/PHP (Fatal|Warning|Notice)|73Desk (Error|PDOException)/);
  }finally{
    child.kill();await closed;
    if(path.dirname(scratch)===path.resolve(os.tmpdir())&&path.basename(scratch).startsWith('73desk-check-')) await fs.rm(scratch,{recursive:true,force:true});
  }
})().catch(e=>{console.error(e);process.exitCode=1;});
