const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {randomBytes} = require('node:crypto');
const {setTimeout: delay} = require('node:timers/promises');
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

async function check(base) {
  const adminPassword=key(), memberPassword=key(), otherPassword=key();
  const admin=client(base),member=client(base),guest=client(base),other=client(base);
  await admin.page('setup');await admin.post('setup',{action:'setup',username:'test-admin',password:adminPassword,display_name:'测试管理员'});
  await admin.page('home');
  for(const callsign of ['TEST1A','TEST2A']) await admin.post('stations',{action:'station-add',callsign,name:'测试托管台站'});
  await admin.post('new-card',{action:'card-add',request_key:key(),station_id:'2',peer_call:'B5/TEST3A/P',direction:'in',card_date:'2024-01-15',quantity:'3',notes:'private-internal-note'});
  await admin.post('new-card',{action:'card-add',request_key:key(),station_id:'1',peer_call:'TEST3B',direction:'out',card_date:'2024-01-15',quantity:'1'});
  assert.match(await admin.page('cards',{station_id:'2'}),/B5\/TEST3A\/P/);
  assert.doesNotMatch(await admin.page('cards',{station_id:'1'}),/B5\/TEST3A\/P/);
  assert.match(await admin.page('print',{type:'card',id:'1'}),/TEST3A/);
  await admin.post('card',{action:'card-send',id:'2',version:'1',sent_date:'2024-01-15',carrier:'测试邮寄'},{id:'2'});
  assert.match(await admin.page('card',{id:'2'}),/已寄出/);
  assert.equal((await guest.request('cards')).next.get('view'),'login');
  console.log('PASS: managed stations, card registration, printing, shipping and staff access');
}

(async()=>{
  const scratch=await fs.mkdtemp(path.join(os.tmpdir(),'qsl-manager-check-'));
  const listener=net.createServer().listen(0,'127.0.0.1');await once(listener,'listening');const port=listener.address().port;await new Promise(r=>listener.close(r));
  const child=spawn(process.env.QSL_ADMIN_PHP||'php',['-S','127.0.0.1:'+port,'-t',path.resolve(__dirname,'../public')],{windowsHide:true,env:{...process.env,QSL_ADMIN_DATA_DIR:scratch},stdio:['ignore','ignore','pipe']});
  let logs='';child.stderr.on('data',v=>logs+=v);const closed=once(child,'close');const url='http://127.0.0.1:'+port+'/';
  try {
    for(let i=0;i<50;i++){try{await fetch(url);break;}catch{await delay(100);}}
    await check(url);assert.doesNotMatch(logs,/PHP (Fatal|Warning|Notice)|QSL管理员控制系统 (Error|PDOException)/);
  }finally{
    child.kill();await closed;
    if(path.dirname(scratch)===path.resolve(os.tmpdir())&&path.basename(scratch).startsWith('qsl-manager-check-')) await fs.rm(scratch,{recursive:true,force:true});
  }
})().catch(e=>{console.error(e);process.exitCode=1;});
