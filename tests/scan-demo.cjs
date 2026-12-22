// 只在本机演示。新建独立数据库，模拟服务仅接受本次生成的合成卡面。
const {spawn,spawnSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const {mkdtempSync,mkdirSync}=require('node:fs');
const http=require('node:http');
const path=require('node:path');

const php=process.env.QSL_ADMIN_PHP||'php';
const cwd=path.resolve(__dirname,'..');
mkdirSync(path.join(cwd,'var'),{recursive:true});
const data=mkdtempSync(path.join(cwd,'var','scan-demo-'));
const env={...process.env,QSL_ADMIN_DATA_DIR:data,QSL_ADMIN_SESSION_NAME:'qsl_admin_sample',QSL_ADMIN_SCAN_ENABLED:'0',QSL_ADMIN_SCAN_API_KEY:'',
  QSL_ADMIN_SCAN_ENDPOINT:'',QSL_ADMIN_SCAN_MODEL:'local-sample-only',QSL_ADMIN_SCAN_TIMEOUT:'10'};
const options={cwd,env,windowsHide:true};
const gd=spawnSync(php,['-r','exit(extension_loaded("gd")?0:1);'],options).status===0?[]:['-d','extension=gd'];
function run(...args) {
  const r=spawnSync(php,[...gd,...args],{...options,encoding:'utf8'});
  if (r.error || r.status!==0) throw r.error||new Error(r.stderr||r.stdout);
  return r.stdout;
}
console.log(run('tests/scan-sample.php',data));
const hashes=JSON.parse(run('-r',`
  require 'lib/app.php';
  if (file_exists(dataDirectory().'/manager.sqlite')) exit(1);
  query(database(),'INSERT INTO stations(callsign,name,created_at) VALUES(?,?,?)',['TEST1A','SAMPLE',timestamp()]);
  echo json_encode(array_map(fn($face)=>hash('sha256',scanEncodeImage(dataDirectory().'/sample-'.$face.'.jpg')),['front','back']));
`));
const row={station_call:'TEST1A',peer_call:'TEST3B',qso_date:'2024-01-15',reply:'PLS',uncertain:[]};
const qsos=[
  {...row,qso_time:'03:45',frequency:'14.074',mode:'FT8',rst_sent:'-05',rst_received:'+01'},
  {...row,qso_time:'05:35',frequency:'7.025',mode:'CW',rst_sent:'599',rst_received:'579'}
];
const mock=http.createServer(async(req,res)=>{
  try {
    if (req.method!=='POST' || req.url!=='/v1/chat/completions') throw new Error();
    let raw='';
    for await (const part of req) {
      raw+=part;
      if (raw.length>1024*1024) throw new Error();
    }
    const images=JSON.parse(raw).messages[1].content.filter(v=>v.type==='image_url');
    const received=images.map(v=>createHash('sha256').update(Buffer.from(v.image_url.url.split(',')[1],'base64')).digest('hex'));
    if (received.length!==2 || !hashes.every(h=>received.includes(h))) throw new Error();
    res.setHeader('Content-Type','application/json');
    res.end(JSON.stringify({choices:[{message:{content:JSON.stringify({qsos})}}]}));
  } catch {res.writeHead(422).end();}
});
mock.listen(0,'127.0.0.1',()=>{
  env.QSL_ADMIN_SCAN_ENDPOINT='http://127.0.0.1:'+mock.address().port+'/v1/chat/completions';
  env.QSL_ADMIN_SCAN_ENABLED='1';
  const child=spawn(php,[...gd,'-S','127.0.0.1:8096','-t','public'],{...options,stdio:'inherit'});
  console.log('73Desk · 电波有信 本机演示 http://127.0.0.1:8096/index.php?view=scan');
  console.log('首次创建管理员后进入 AI 智能识卡，选择正反面并上传上面两幅样图。按 Ctrl+C 结束。');
  child.on('exit',code=>{mock.close();process.exitCode=code||0;});
  if (process.argv.includes('--temporary')) setTimeout(()=>child.kill(),2*60*60*1000).unref();
  process.on('exit',()=>child.kill());
  process.on('SIGINT',()=>child.kill());
  process.on('SIGTERM',()=>child.kill());
});
