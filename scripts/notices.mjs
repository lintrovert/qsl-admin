import {execFileSync} from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import {fileURLToPath} from 'node:url'
const root=fileURLToPath(new URL('../',import.meta.url)),server=path.join(root,'server')
const output=['73Desk 第三方组件声明','以下许可来自构建使用的 Go 和前端依赖，按相同许可正文合并展示。'],licenses=new Map()
function record(name,dir){
 const files=fs.readdirSync(dir).filter(n=>/^(LICENSE|LICENCE|COPYING|OFL|NOTICE)(\.txt|\.md)?$/i.test(n))
 output.push(name)
 for(const f of files){
  const file=path.join(dir,f);if(!fs.statSync(file).isFile())continue
  const s=fs.readFileSync(file,'utf8').replaceAll('\r','').split('\n').map(l=>l.trimEnd()).join('\n').trim()
  if(!s)continue
  if(!licenses.has(s))licenses.set(s,[])
  licenses.get(s).push(name)
 }
}
const go=(...args)=>execFileSync('go',args,{cwd:server,encoding:'utf8',windowsHide:true}).trim()
record(go('version').split(' ')[2],go('env','GOROOT'))
const deps=go('list','-deps','-f','{{with .Module}}{{if not .Main}}{{.Path}}|{{.Version}}|{{.Dir}}{{end}}{{end}}','.')
for (const key of [...new Set(deps.split(/\r?\n/))].filter(Boolean).sort()){
 const [n,v,dir]=key.split('|');record(n+' '+v,dir)
}
const manifest=JSON.parse(fs.readFileSync(path.join(root,'web/package-lock.json'),'utf8'))
for(const key of Object.keys(manifest.packages).sort()){
 const entry=manifest.packages[key],dir=path.join(root,'web',key)
 if(key===''||entry.dev||!fs.existsSync(dir))continue
 record(key.replace(/^node_modules\//,'')+' '+entry.version+' ('+(entry.license||'见包内许可')+')',dir)
}
for(const [license,names]of licenses)output.push('\n'+names.join(', ')+'\n\n'+license)
fs.writeFileSync(path.join(root,'NOTICES.txt'),output.join('\n')+'\n')
