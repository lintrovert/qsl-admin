// 仅在回环地址运行临时 Pebble 和 Caddy，验证 TLS-ALPN-01、签发及自动续期。
const assert=require('node:assert/strict');
const {spawn,execFileSync}=require('node:child_process');
const {once}=require('node:events');
const fs=require('node:fs/promises');
const net=require('node:net');
const tls=require('node:tls');
const path=require('node:path');
const os=require('node:os');
const {setTimeout:delay}=require('node:timers/promises');
const host='127.0.0.1';
const domain='radio.desk.test';
const php=process.env.QSL_ADMIN_PHP||'php';
const binaries=[process.env.QSL_ADMIN_CADDY,process.env.DESK_PEBBLE];
if(!binaries.every(Boolean)) {
  console.log('SKIP: set QSL_ADMIN_CADDY and DESK_PEBBLE for local issuance and renewal checks');
  process.exit(0);
}
async function port() {
  const server=net.createServer().listen(0,host);await once(server,'listening');
  const assigned=server.address().port;await new Promise(r=>server.close(r));return assigned;
}
async function run() {
  const dir=await fs.mkdtemp(path.join(os.tmpdir(),'73desk-acme-'));
  const services=[];
  let messages='';
  // Pebble 的验证请求从这个小型 DNS 测试服务器获取回环地址。
  function resolveTestName(packet) {
    let offset=12;
    while(offset<packet.length && packet[offset])offset+=1+packet[offset];
    if(offset+5>packet.length)return;
    const out=Buffer.from(packet.subarray(0,offset+5));
    const isA=packet.readUInt16BE(offset+1)===1;
    out.writeUInt16BE(0x8180,2);
    out.writeUInt16BE(isA?1:0,6);out.writeUInt32BE(0,8);
    const answer=Buffer.from('c00c000100010000000100047f000001','hex');
    return isA?Buffer.concat([out,answer]):out;
  }
  const dns=net.createServer(socket=>{
    let buffer=Buffer.alloc(0);
    socket.on('error',()=>{});
    socket.on('data',chunk=>{
      buffer=Buffer.concat([buffer,chunk]);
      while (buffer.length>=2 && buffer.length>=2+buffer.readUInt16BE(0)) {
        const end=buffer.readUInt16BE(0)+2;
        const packet=resolveTestName(buffer.subarray(2,end));
        if(!packet) return socket.destroy();
        const length=Buffer.alloc(2);length.writeUInt16BE(packet.length);
        socket.write(Buffer.concat([length,packet]));
        buffer=buffer.subarray(end);
      }
    });
  }).listen(0,host);
  await once(dns,'listening');
  const start=(executable,args,vars={})=>{
    const child=spawn(executable,args,{cwd:dir,windowsHide:true,env:{...process.env,...vars,NO_PROXY:host,no_proxy:host},
      stdio:['pipe','pipe','pipe']});
    services.push([child,once(child,'close')]);
    for(const stream of [child.stdout,child.stderr]) stream.on('data',b=>{
      messages+=b;
      if(process.env.DESK_ACME_DEBUG) console.log(b.toString().slice(0,800));
    });
    return child;
  };
  try {
    const caPort=await port(),admin=await port(),httpsPort=await port(),backend=await port();
    const root=path.resolve(__dirname,'..');
    const script=code=>execFileSync(php,['-r',code],{cwd:root,windowsHide:true,encoding:'utf8'});
    const pair=JSON.parse(execFileSync(php,['tests/site-tls.php','--fixture'],{cwd:root,windowsHide:true,encoding:'utf8'}));
    const pem=path.join(dir,'pebble.pem');
    await fs.writeFile(pem,pair.certificate);
    await fs.writeFile(path.join(dir,'pebble.key'),pair.key,{mode:0o600});
    const pebble={listenAddress:host+':'+caPort,managementListenAddress:host+':'+admin,certificate:'pebble.pem',
      privateKey:'pebble.key',httpPort:backend,tlsPort:httpsPort,keyAlgorithm:'ecdsa',
      profiles:{default:{description:'short fixture',validityPeriod:65}}};
    await fs.writeFile(path.join(dir,'pebble.json'),JSON.stringify({pebble}));
    const ca=start(binaries[1],['-config','pebble.json','-dnsserver',host+':'+dns.address().port],
      {PEBBLE_VA_NOSLEEP:'1',PEBBLE_VA_ALWAYS_VALID:'0',PEBBLE_WFE_NONCEREJECT:'0',PEBBLE_AUTHZREUSE:'0'});
    for(let tries=0;tries<40&&!messages.includes('/dir');tries++) await delay(125);
    assert.equal(ca.exitCode,null,'本地测试 CA 启动失败');
    const config=JSON.parse(script('require "lib/app.php"; require "lib/gateway.php";echo json_encode(gatewayConfig(["mode"=>"auto","host"=>"'+domain+'","port"=>443,"email"=>"","path"=>"/"],'+backend+',"storage"));'));
    const http=config.apps.http,automation=config.apps.tls.automation;
    const issuer=automation.policies[0].issuers[0];
    assert.equal(issuer.ca,'https://acme-v02.api.letsencrypt.org/directory');
    // 只改测试进程的内存副本。生产代码无自定义 CA 入口。
    issuer.ca='https://'+host+':'+caPort+'/dir';
    issuer.test_ca=issuer.ca;
    issuer.trusted_roots_pem_files=[pem];
    issuer.challenges={http:{disabled:true}};
    http.servers.desk.listen=[host+':'+httpsPort];
    http.servers.desk.automatic_https={disable_redirects:true};
    http.https_port=httpsPort;
    http.http_port=backend;
    automation.renew_interval='2s';
    automation.policies[0].renewal_window_ratio=0.7;
    assert.ok(!JSON.stringify(config).includes('letsencrypt.org'));
    const child=start(binaries[0],['run','--config','-']);
    child.stdin.end(JSON.stringify(config));
    const serial=()=>new Promise(resolve=>{
      const socket=tls.connect({host,port:httpsPort,servername:domain,rejectUnauthorized:false,timeout:1500});
      socket.on('secureConnect',()=>{
        const c=socket.getPeerCertificate();
        resolve(c.subjectaltname?.includes('DNS:'+domain) && c.serialNumber);socket.destroy();
      });
      socket.on('timeout',()=>{socket.destroy();resolve(null);});
      socket.on('error',()=>resolve(null));
    });
    let first,second;
    for(let i=0;i<115 && child.exitCode===null;i++) {
      await delay(1000);
      if (!first && i>18 && /authorization failed|challenge failed|could not get certificate/i.test(messages)) break;
      const id=await serial();
      if(id && !first) {first=id;console.log('PASS: 本地 ACME 已通过域名验证并签发首张证书。');}
      else if(id && id!==first){second=id;break;}
    }
    assert.ok(first && second,'未观察到新证书');
    console.log('PASS: Caddy 自动续期，新连接已使用不同序列号的证书。');
  } catch (e) {
    console.error(messages.split('\n').filter(line=>/error|fail|invalid|renew|validat/i.test(line)).slice(-9).map(line=>line.slice(0,410)));
    throw e;
  } finally {
    dns.close();
    for(const [child,done] of services.reverse()){if(child.exitCode===null)child.kill();await done;}
    if(path.dirname(dir)===path.resolve(os.tmpdir())&&path.basename(dir).startsWith('73desk-acme-')) await fs.rm(dir,{recursive:true,force:true});
  }
}
run().catch(e=>{console.error(e);process.exitCode=1;});
