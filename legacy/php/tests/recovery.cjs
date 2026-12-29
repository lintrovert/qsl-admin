const assert = require('node:assert/strict');
const {createHash, randomBytes} = require('node:crypto');
const {execFileSync, spawn} = require('node:child_process');
const {once} = require('node:events');
const net = require('node:net');
const path = require('node:path');
const {setTimeout: delay} = require('node:timers/promises');

const password = () => randomBytes(16).toString('hex');
function issueForm(html) {
  const m=html.match(/name="request_key" value="([0-9a-f]{32})"/);
  assert.ok(m,'missing recovery issuance form');
  return m[1];
}
function issued(response) {
  assert.equal(response.status,200);
  const m=response.html.match(/data-recovery-code>([0-9A-F-]+)</);
  assert.ok(m,'expected a one-time display');
  return m[1];
}

async function checkRecovery({base, php, scratch, client, admin, member, other, adminPassword, memberPassword}) {
  const env={...process.env,QSL_ADMIN_DATA_DIR:scratch};
  const sqlPrefix='require "lib/app.php"; $db=database(); ';
  const sql=program=>execFileSync(php,['-r',sqlPrefix+program],{cwd:path.resolve(__dirname,'..'),env,encoding:'utf8'});
  const inspect=()=>JSON.parse(sql('echo json_encode(one($db,"SELECT token_hash,expires_at,revision FROM members LEFT JOIN member_recovery ON members.id=member_id WHERE members.id=1"));'));
  function checkStored(code,seconds) {
    const row=inspect();
    assert.equal(row.token_hash,createHash('sha256').update(code.replaceAll('-','')).digest('hex'));
    const remaining=row.expires_at-Math.floor(Date.now()/1000);
    assert.ok(remaining>seconds-30 && remaining<=seconds+1,'unexpected expiration');
  }
  const secondDevice=client(base), guest=client(base),operator=client(base),pending=client(base);
  const reset=(who,code,pw,extra={})=>who.request('member-recover',{},{
    action:'member-reset',username:'member-one',code,new_password:pw,confirm_password:pw,...extra
  });
  assert.match(await guest.page('member-login'),/忘记密码/);
  await guest.page('member-recover');
  assert.equal((await guest.request('member-key')).next.get('view'),'member-login');
  await secondDevice.page('member-login');
  await secondDevice.post('member-login',{action:'member-login',username:'member-one',password:memberPassword});
  await secondDevice.page('mine');
  let form=issueForm(await member.page('member-key'));
  const issue=pass=>member.request('member-key',{}, {action:'member-key-issue',current_password:pass,request_key:form});
  assert.equal((await issue('incorrect')).status,422);
  const first=issued(await issue(memberPassword));checkStored(first,90*86400);
  assert.equal((await issue(memberPassword)).status,422);
  assert.doesNotMatch(await member.page('member-key'),/data-recovery-code/);
  form=issueForm(await member.page('member-key'));
  const second=issued(await issue(memberPassword));assert.notEqual(first,second);
  const pw=password();
  for (const [code,extra] of [[first,{}],[second,{username:'member-two'}],[second,{username:'missing-member'}]]) {
    const r=await reset(guest,code,pw,extra);
    assert.equal(r.status,422);assert.match(r.html,/登录名或恢复码无效，或恢复码已过期/);
    assert.ok(!r.html.includes(code),'code reflected on error');
  }
  assert.equal((await reset(guest,second,pw,{csrf:'invalid'})).status,403);
  assert.equal((await reset(guest,second,'short')).status,422);
  assert.equal((await reset(guest,second,pw,{confirm_password:'different'})).status,422);
  checkStored(second,90*86400);
  sql('query($db,"UPDATE member_recovery SET expires_at=? WHERE member_id=1",[time()]);');
  assert.equal((await reset(guest,second,pw)).status,422);

  const operatorPassword=password();
  await admin.post('accounts',{action:'new-user',username:'operator-test',display_name:'测试工作人员',password:operatorPassword});
  await operator.page('login');await operator.post('login',{action:'login',username:'operator-test',password:operatorPassword});
  await operator.page('home');
  assert.equal((await operator.request('member-assist')).status,403);
  assert.equal((await operator.request('home',{}, {action:'member-key-assist',member_id:'1'})).status,403);
  await pending.page('register');const pendingPassword=password();
  // A staff login and a personal login may legitimately have the same username.
  await pending.post('register',{action:'register',username:'test-admin',callsign:'TEST7Z',password:pendingPassword});
  assert.doesNotMatch(await admin.page('member-assist',{username:'test-admin'}),/name="member_id"/);
  const personal=issued(await pending.request('member-key',{},{
    action:'member-key-issue',request_key:issueForm(await pending.page('member-key')),current_password:pendingPassword
  }));
  assert.equal((await reset(guest,personal,password(),{username:'test-admin'})).status,303);
  const verifyAdmin=client(base);await verifyAdmin.page('login');
  await verifyAdmin.post('login',{action:'login',username:'test-admin',password:adminPassword});
  const adminForm=issueForm(await admin.page('member-assist',{username:'member-one'}));
  const help={action:'member-key-assist',request_key:adminForm,member_id:'1',verified:'1',current_password:adminPassword};
  const assist=data=>admin.request('member-assist',{username:'member-one'},data);
  for (const change of [{current_password:'incorrect'},{verified:'0'},{member_id:'2'}]) assert.equal((await assist({...help,...change})).status,422);
  const shortCode=issued(await assist(help));checkStored(shortCode,900);
  assert.equal((await assist(help)).status,422);

  // Two independent PHP processes and two guest sessions contend for the same SQLite row.
  const listener=net.createServer().listen(0,'127.0.0.1');await once(listener,'listening');
  const port=listener.address().port;await new Promise(resolve=>listener.close(resolve));
  const server=spawn(php,['-S','127.0.0.1:'+port,'-t',path.resolve(__dirname,'../public')],{env,windowsHide:true,stdio:'ignore'});
  const closed=once(server,'close');
  let winnersPassword;
  try {
    const anotherBase='http://127.0.0.1:'+port+'/';
    const rival=client(anotherBase);
    for (let i=0;i<50;i++) {try {await rival.page('member-recover');break;}catch(e){if(i===49)throw e;await delay(100);}}
    await guest.page('member-recover');
    const alternative=password();
    const replies=await Promise.all([reset(guest,shortCode,pw),reset(rival,shortCode,alternative)]);
    assert.deepEqual(replies.map(r=>r.status).sort(),[303,422]);
    winnersPassword=replies[0].status===303?pw:alternative;
    assert.equal(replies.find(r=>r.status===303).next.get('view'),'member-login');
  } finally {server.kill();await closed;}
  assert.equal(inspect().token_hash,null);assert.equal(inspect().revision,2);
  assert.equal((await reset(guest,shortCode,password())).status,422);
  assert.equal((await guest.request('mine')).next.get('view'),'member-login');
  assert.equal((await member.request('mine')).next.get('view'),'member-login');
  assert.equal((await secondDevice.request('apply',{}, {action:'apply'})).next.get('view'),'member-login');
  assert.match(await other.page('mine'),/TEST3B/);await admin.page('accounts');
  await member.page('member-login');
  assert.equal((await member.request('member-login',{}, {action:'member-login',username:'member-one',password:memberPassword})).status,422);
  await member.post('member-login',{action:'member-login',username:'member-one',password:winnersPassword});
  assert.match(await member.page('mine'),/TEST-123/);
  console.log('PASS: personal recovery ownership, expiry, single display, reissue, CSRF, concurrent redemption, two-session revocation, staff/member isolation and assisted recovery');
}
module.exports={checkRecovery};
