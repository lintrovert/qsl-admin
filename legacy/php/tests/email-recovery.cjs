const assert=require('node:assert/strict');
const {randomBytes}=require('node:crypto');
const {execFileSync}=require('node:child_process');
const path=require('node:path');
const {once}=require('node:events');
const net=require('node:net');

function localMailbox() {
  const messages=[];
  const server=net.createServer(socket=>{
    let input='',data=false,lines=[],to='';
    socket.setEncoding('utf8');socket.write('220 localhost fixture\r\n');
    socket.on('data',chunk=>{
      input+=chunk;
      for(let n;(n=input.indexOf('\r\n'))>=0;) {
        const line=input.slice(0,n);input=input.slice(n+2);
        if(data && line!=='.'){lines.push(line);continue;}
        if(data) {
          const body=lines.join('\r\n').split('\r\n\r\n').slice(1).join('\r\n\r\n');
          messages.push({to,body:Buffer.from(body,'base64').toString('utf8')});
          data=false;lines=[];socket.write('250 accepted\r\n');
        } else if(line.startsWith('DATA')) {data=true;socket.write('354 send\r\n');}
        else if(line.startsWith('QUIT')) {socket.end('221 bye\r\n');}
        else {
          if(line.startsWith('RCPT TO:')) to=line.match(/<([^>]+)>/)[1];
          socket.write('250 localhost\r\n');
        }
      }
    });
  });
  return {messages,server};
}

async function checkEmailRecovery({base,php,scratch,client,admin}) {
  const {messages,server}=localMailbox();server.listen(0,'127.0.0.1');await once(server,'listening');
  const member=client(base),guest=client(base);
  const password=randomBytes(16).toString('hex'),newPass=randomBytes(16).toString('hex');
  const username='mail-owner',email='owner@example.invalid',next='next@example.invalid';
  const sql=program=>execFileSync(php,['-r','require "lib/app.php"; $db=database(); '+program],{
    env:{...process.env,QSL_ADMIN_DATA_DIR:scratch},cwd:path.resolve(__dirname,'..'),encoding:'utf8'});
  const getCode=mail=>{const match=mail.body.match(/[A-F0-9]{4}(?:-[A-F0-9]{4}){7}/);assert.ok(match,'missing emailed token');return match[0];};
  const ask=address=>guest.post('member-recover',{action:'email-reset-request',username,email:address});
  const redeem=code=>guest.request('member-recover',{}, {action:'member-reset',username,code,new_password:newPass,confirm_password:newPass});
  try {
    const config={action:'smtp-save',host:'127.0.0.1',port:String(server.address().port),enabled:'1',auth:'0',encryption:'none',from_address:'sender@example.invalid',from_name:'测试站',reply_to:''};
    const credential=randomBytes(20).toString('hex');
    assert.match(await admin.page('mail-settings'),/name="from_name" value="73Desk · 电波有信"/);
    await admin.post('mail-settings',{...config,auth:'1',encryption:'tls',username:'dummy',password:credential});
    assert.ok(!(await admin.page('mail-settings')).includes(credential));
    const stored=sql("echo query($db,'SELECT value FROM settings WHERE name=?',['smtp'])->fetchColumn();");
    assert.ok(!stored.includes(credential) && !stored.includes(config.from_address));
    assert.equal((await admin.request('mail-settings',{}, {...config,host:'changed.example.invalid',auth:'1',encryption:'tls',username:'dummy'})).status,422);
    await admin.post('mail-settings',config);
    await admin.post('mail-settings',{action:'smtp-test',to:'test@example.invalid'});
    assert.equal(messages[0].to,'test@example.invalid');assert.match(messages[0].body,/73Desk · 电波有信/);
    await member.page('register');
    await member.post('register',{action:'register',username,password,callsign:'TEST8M',email});
    assert.equal(messages[1].to,email);assert.match(messages[1].body,/73Desk · 电波有信/);const bind=getCode(messages[1]);
    await guest.page('member-recover');await ask(email);assert.equal(messages.length,2);
    await member.page('member-email');
    assert.equal((await member.request('member-email',{}, {action:'email-confirm',code:'not-valid'})).status,422);
    await member.post('member-email',{action:'email-confirm',code:bind});
    assert.equal((await member.request('member-email',{}, {action:'email-confirm',code:bind})).status,422);
    await ask(next);assert.equal(messages.length,2);const response=await guest.page('member-recover');
    await ask(email);assert.equal(messages.length,3);assert.equal(messages[2].to,email);
    assert.match(response,/若账号与已验证邮箱匹配/);const first=getCode(messages[2]);
    assert.ok(!(await guest.page('member-recover')).includes(first));
    await ask(email);assert.equal(messages.length,3);
    // A failed re-send must not replace a still-valid code already delivered to the owner.
    sql("query($db,'UPDATE member_mail_challenges SET issued_at=? WHERE purpose=?',[time()-70,'reset']);");
    const previousHash=sql("echo query($db,'SELECT token_hash FROM member_mail_challenges WHERE purpose=?',['reset'])->fetchColumn();");
    await admin.post('mail-settings',{...config,enabled:'0'});await ask(email);
    assert.equal(sql("echo query($db,'SELECT token_hash FROM member_mail_challenges WHERE purpose=?',['reset'])->fetchColumn();"),previousHash);
    await admin.post('mail-settings',config);
    await member.page('member-email');
    assert.equal((await member.request('member-email',{}, {action:'email-bind',email:next,current_password:'wrong'})).status,422);
    await member.post('member-email',{action:'email-bind',email:next,current_password:password});
    assert.equal(messages[3].to,next);
    await member.post('member-email',{action:'email-confirm',code:getCode(messages[3])});
    assert.equal((await redeem(first)).status,422);
    await ask(email);assert.equal(messages.length,4);
    await ask(next);const expired=getCode(messages[4]);
    sql("query($db,'UPDATE member_mail_challenges SET expires_at=?,issued_at=? WHERE purpose=?',[time()-1,time()-1000,'reset']);");
    assert.equal((await redeem(expired)).status,422);
    await ask(next);const valid=getCode(messages[5]);assert.equal(messages[5].to,next);
    assert.equal((await redeem(valid)).status,303);
    assert.equal((await redeem(valid)).status,422);
    assert.equal((await member.request('mine')).next.get('view'),'member-login');
    await member.page('member-login');await member.post('member-login',{action:'member-login',username,password:newPass});
    assert.equal((await member.request('mine',{},config)).status,403);
    console.log('PASS: admin SMTP config/test, encrypted credential, verified email registration/rebinding, recipient isolation, expiry/replay and old-session revocation via loopback SMTP');
  } finally {await new Promise(resolve=>server.close(resolve));}
}
module.exports={checkEmailRecovery};
