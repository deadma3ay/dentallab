import { MAX_SCAN_BYTES, MAX_SCAN_SET_BYTES } from './scan-limits'

const mesh=/\.(stl|ply|obj)$/i
const filename=value=>value.trim().split(/[\\/]/).at(-1)
const child=(node,key)=>Array.from(node?.children??[]).find(element=>element.localName===key)
const value=(node,key)=>child(node,key)?.textContent.trim()??''
const toothNumbers=node=>Array.from(child(node,'ToothNumbers')?.children??[],tooth=>tooth.textContent.trim())
  .filter(tooth=>/^[1-4][1-8]$/.test(tooth))
const identity=[1,0,0,0,0,1,0,0,0,0,1,0,0,0,0,1]

function matrix(node,key) {
  const block=child(node,key)
  if (!block) return null
  const transform=identity.map((_,i)=>Number(value(block,'_'+Math.floor(i/4)+i%4)||NaN))
  // DentalCAD exports row-vector matrices, with translation in _30/_31/_32.
  // Three.js accepts the equivalent column-vector matrix in column-major order.
  if (!transform.every(Number.isFinite)||[3,7,11,15].some(i=>Math.abs(transform[i]-identity[i])>1e-5))
    throw new Error('В комплекте есть неподдерживаемая матрица совмещения.')
  const [a,b,c,,d,e,f,,g,h,k]=transform
  const determinant=a*(e*k-f*h)-d*(b*k-c*h)+g*(b*f-c*e)
  if (Math.abs(determinant-1)>.02||[[a,b,c],[d,e,f],[g,h,k]].some(axis=>Math.abs(Math.hypot(...axis)-1)>.02))
    throw new Error('В комплекте есть преобразование с неподдерживаемым масштабом.')
  return transform
}

function scanRole(scan,name) {
  const type=value(scan,'PartType')
  if (type==='BiteRegister'||/bite|vestib/i.test(name)) return 'bite'
  if (/upper[-_ ]?jaw|maxill/i.test(name)) return 'upper'
  if (/lower[-_ ]?jaw|mandib/i.test(name)) return 'lower'
  if (type==='Antagonist') return 'antagonist'
  return 'scan'
}

export const modelLabels={restoration:'Реставрация',upper:'Верхняя челюсть',lower:'Нижняя челюсть',
  antagonist:'Антагонист',bite:'Скан смыкания',scan:'Исходный скан'}

async function verify(file,row) {
  if (!row.hash) return false
  const algorithm=row.hash.length===64?'SHA-256':'SHA-1'
  const digest=await crypto.subtle.digest(algorithm,await file.arrayBuffer())
  const actual=Array.from(new Uint8Array(digest),n=>n.toString(16).padStart(2,'0')).join('')
  return actual===row.hash
}

export async function readQualityProject(files,itemTeeth) {
  const metadata=files.filter(file=>/\.constructioninfo$/i.test(file.name))
  if (metadata.length!==1||metadata[0].size>8388608)
    throw new Error('Выберите один .constructionInfo до 8 МБ вместе с файлами этого проекта.')
  const xml=await metadata[0].text()
  if (/<!DOCTYPE|<!ENTITY/i.test(xml)) throw new Error('Объявления XML в комплекте не поддерживаются.')
  const document=new DOMParser().parseFromString(xml,'application/xml')
  const root=document.documentElement
  if (document.querySelector('parsererror')||!['ConstructionInfo','ConstuctionInfo'].includes(root.localName))
    throw new Error('Не удалось открыть метаданные exocad.')
  const design=value(root,'DesignGUID').toLowerCase().replace(/^\{|\}$/g,'')
  if (!/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(design))
    throw new Error('Укажите экспорт с идентификатором конструкции.')
  const teeth=new Set(String(itemTeeth??'').match(/[1-4][1-8]/g)??[])
  const candidates=new Map()
  for (const file of files.filter(file=>mesh.test(file.name))) {
    const key=file.name.toLowerCase()
    candidates.set(key,candidates.has(key)?null:file)
  }
  const construction=Array.from(child(root,'ConstructionFileList')?.children??[])
    .filter(entry=>['ConstructionFile','ConstructedFile'].includes(entry.localName)&&mesh.test(filename(value(entry,'Filename'))))
  if (!construction.length)
    throw new Error('В .constructionInfo нет ссылок на готовую реставрацию. Выберите папку с результатом Merge and Save.')
  const matching=construction.filter(entry=>{
    const numbers=toothNumbers(entry)
    return !teeth.size||!numbers.length||numbers.some(tooth=>teeth.has(tooth))
  })
  if (!matching.length) {
    const exported=[...new Set(construction.flatMap(toothNumbers))].sort().join(', ')
    throw new Error('Зубы в наряде: '+[...teeth].join(', ')+'. Зубы в экспорте exocad: '+exported+
      '. Выберите экспорт для этой позиции.')
  }
  const scans=Array.from(child(root,'ScanFiles')?.children??[]).filter(entry=>entry.localName==='ScanFile')
  const mainMatrix=matrix(root,'MatrixToScanDataFiles')
  const rows=[]
  for (const [entries,restore] of [[matching,true],[scans,false]]) {
    for (const entry of entries) {
      const name=filename(value(entry,restore?'Filename':'FileName'))
      if (!name||!mesh.test(name)) continue
      const role=restore?'restoration':scanRole(entry,name)
      const transform=restore?(matrix(entry,'MatrixToScanDataFiles')??mainMatrix):matrix(entry,'TransformationMatrix')
      const hash=(value(entry,'FileHashSHA256')||value(entry,restore?'FileHashSHA1':'FileHash')).toLowerCase()
      rows.push({name,role,transform,hash:/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(hash)?hash:'',
        unregistered:value(entry,'IsUnregistered').toLowerCase()==='true',teeth:toothNumbers(entry)})
    }
  }
  const missing=[]
  const layers=[]
  const used=new Set()
  let bytes=0
  for (const row of rows) {
    const key=row.name.toLowerCase()
    if (used.has(key)) continue
    const file=candidates.get(key)
    if (!file||row.unregistered) {missing.push(row);continue}
    if (!file.size||file.size>MAX_SCAN_BYTES||bytes+file.size>MAX_SCAN_SET_BYTES||layers.length===20)
      throw new Error('Комплект должен содержать до 20 моделей по 100 МБ, всего до 300 МБ.')
    if (row.hash&&!await verify(file,row))
      throw new Error('Файл «'+row.name+'» отличается от версии в метаданных exocad.')
    used.add(key)
    bytes+=file.size
    layers.push({...row,file,transform:row.transform??identity,registered:Boolean(row.transform&&row.hash)})
  }
  const missingRestorations=missing.filter(row=>row.role==='restoration')
  if (missingRestorations.length) {
    const names=[...new Set(missingRestorations.map(row=>row.name))]
    const listed=names.slice(0,3).join(', ')+(names.length>3?' и ещё '+(names.length-3):'')
    throw new Error('Проверьте файлы готовой реставрации: '+listed+
      '. Выберите папку, где они лежат вместе с .constructionInfo.')
  }
  return {design,layers,bytes,missing}
}
