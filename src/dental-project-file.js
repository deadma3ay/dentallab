// Read a single technical manifest locally. No original file, archive path,
// patient block, free-form note or geometry is included in the projection.
const limit=1024*1024
const stop=message=>{throw new Error(message)}
const required=(ok,message)=>{if (!ok) stop(message)}
const fileName=/\.dentalproject$/i
const crc32=bytes=>{
  let value=-1
  for (const byte of bytes) {
    value^=byte
    for (let bit=0;bit<8;bit++) value=(value>>>1)^((value&1)?0xedb88320:0)
  }
  return (value^-1)>>>0
}

// Read only the ZIP directory and selected member. Never extract paths or
// decompress other members. Bound even an incorrect declared output size.
async function zipProject(file) {
  const valid=ok=>required(ok,'Проверьте ZIP. Для зашифрованного или нестандартного архива выберите сам .dentalProject.')
  valid(file.size>=22&&file.size<=512*limit)
  async function part(offset,size) {
    valid(offset>=0&&size>=0&&offset+size<=file.size)
    return new DataView(await file.slice(offset,offset+size).arrayBuffer())
  }
  const size=Math.min(file.size,65557)
  const tail=await part(file.size-size,size)
  let pos=size-22
  while (pos>=0&&(tail.getUint32(pos,true)!==0x06054b50||pos+22+tail.getUint16(pos+20,true)!==size)) pos--
  valid(pos>=0&&tail.getUint32(pos+4,true)===0)
  const count=tail.getUint16(pos+10,true)
  const length=tail.getUint32(pos+12,true),offset=tail.getUint32(pos+16,true)
  valid(count>0&&count<=1000&&count===tail.getUint16(pos+8,true)&&length<=2*limit&&offset+length===file.size-size+pos)
  const dir=await part(offset,length)
  const projects=[]
  let at=0
  for (let i=0;i<count;i++) {
    valid(at+46<=length&&dir.getUint32(at,true)===0x02014b50)
    const n=dir.getUint16(at+28,true)
    const next=at+46+n+dir.getUint16(at+30,true)+dir.getUint16(at+32,true)
    valid(next<=length&&n>0&&n<=2048)
    const name=new Uint8Array(dir.buffer,at+46,n)
    const path=new TextDecoder().decode(name).replaceAll('\\','/')
    valid(!path.includes('\0')&&!/^\/|^[a-z]:/i.test(path)&&!path.split('/').includes('..'))
    if (fileName.test(path)&&!path.startsWith('__MACOSX/')&&!path.split('/').pop().startsWith('._')) {
      valid(!(dir.getUint16(at+8,true)&1))
      projects.push({name,method:dir.getUint16(at+10,true),crc:dir.getUint32(at+16,true),
        compressed:dir.getUint32(at+20,true),bytes:dir.getUint32(at+24,true),start:dir.getUint32(at+42,true)})
    }
    at=next
  }
  valid(at===length)
  required(projects.length===1,'В ZIP должен быть один файл .dentalProject. Выберите нужный проект отдельно.')
  const {name,method,crc,compressed,bytes,start}=projects[0]
  valid([0,8].includes(method)&&bytes>0&&bytes<=limit&&compressed<=2*limit)
  const head=await part(start,30+name.length)
  valid(head.getUint32(0,true)===0x04034b50&&!(head.getUint16(6,true)&1)&&head.getUint16(8,true)===method
    &&head.getUint16(26,true)===name.length&&name.every((b,i)=>head.getUint8(30+i)===b))
  const begin=start+30+name.length+head.getUint16(28,true)
  valid(begin+compressed<=offset)
  const member=file.slice(begin,begin+compressed)
  const stream=method===0?member.stream():member.stream().pipeThrough(new DecompressionStream('deflate-raw'))
  const reader=stream.getReader(),out=new Uint8Array(bytes)
  let written=0
  try {
    while (true) {
      const {done,value}=await reader.read()
      if (done) break
      valid(written+value.length<=bytes)
      out.set(value,written)
      written+=value.length
    }
  } finally {await reader.cancel().catch(()=>{})}
  valid(written===bytes&&crc32(out)===crc)
  return out
}

export async function readDentalProject(file) {
  required(fileName.test(file.name)||/\.zip$/i.test(file.name),'Выберите .dentalProject или ZIP одного случая.')
  if (fileName.test(file.name)) required(file.size>0&&file.size<=limit,'Размер .dentalProject должен быть от 1 байта до 1 МБ.')
  const data=fileName.test(file.name)?new Uint8Array(await file.arrayBuffer()):await zipProject(file)
  const encoding=data[0]===255&&data[1]===254?'utf-16le':data[0]===254&&data[1]===255?'utf-16be':'utf-8'
  let xml
  try {xml=new TextDecoder(encoding,{fatal:true}).decode(data)} catch {stop('Сохраните проект в UTF-8 или UTF-16 с меткой порядка байтов.')}
  required(!/<!\s*(doctype|entity)|<\?(?!xml\s)/i.test(xml)&&(xml.match(/</g)||[]).length<=16000,
    'Поддерживается XML без внешних ссылок и дополнительных объявлений.')
  const doc=new DOMParser().parseFromString(xml,'application/xml')
  const root=doc.documentElement
  required(root?.localName==='Treatment'&&!doc.querySelector('parsererror')&&!doc.doctype,'Не удалось прочитать Treatment. Проверьте формат проекта.')
  function node(parent,name,must=false) {
    const found=Array.from(parent.children).filter(n=>n.localName===name)
    required(found.length<2&&(!must||found.length===1),'Проверьте поле '+name+' в проекте.')
    return found[0]
  }
  function field(parent,name,must=false,max=80) {
    const element=node(parent,name,must)
    const value=element?.textContent.trim()||''
    required(!element?.children.length&&value.length<=max&&!/[<>\p{C}]/u.test(value)&&(!must||value),'Проверьте поле '+name+' в проекте.')
    return value
  }
  function flag(t,name) {
    const v=field(t,name).toLowerCase()
    required(['','true','false','1','0'].includes(v),'Проверьте поле '+name+'.')
    return v==='1'||v==='true'
  }
  const guid=field(root,'ProjectGUID',true).toLowerCase()
  required(/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(guid)&&/[1-9a-f]/.test(guid),
    'Нужен корректный ProjectGUID. Совпадения по имени файла не используются.')
  const entries=Array.from(node(root,'Teeth',true).children).filter(n=>n.localName==='Tooth')
  required(entries.length&&entries.length<=32,'Проверьте состав работ. В проекте должно быть от 1 до 32 зубов.')
  const seen=new Set()
  const teeth=entries.map(t=>{
    const tooth=field(t,'Number',true),type=field(t,'ReconstructionType',true,60)
    required(/^[1-4][1-8]$/.test(tooth)&&!seen.has(tooth),'Неверный или повторяющийся номер зуба FDI.')
    seen.add(tooth)
    required(/^[a-z][a-z0-9_]*$/i.test(type),'Проверьте тип работы для зуба '+tooth+'.')
    const active=!/^(antagonist|missingtooth|healthytooth|healthy|adjacent|neighbor|neighbour)$/i.test(type)
    return {tooth,type,active,material:field(t,'Material'),shade:field(t,'ToothShade',false,40),
      incisal:field(t,'ToothShadeIncisal',false,40),gingival:field(t,'ToothShadeGingival',false,40),
      implant:field(t,'ImplantType',false,60),abutment:field(t,'MaterialAbutment'),connector:flag(t,'MesialConnector'),situ:flag(t,'SituScan')}
  }).sort((a,b)=>a.tooth-b.tooth)
  required(teeth.some(t=>t.active),'В проекте отсутствуют работы для наряда.')
  const digest=new Uint8Array(await crypto.subtle.digest('SHA-256',data))
  return {guid,teeth,source_hash:Array.from(digest,b=>b.toString(16).padStart(2,'0')).join('')}
}
