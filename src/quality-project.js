import { MAX_SCAN_BYTES, MAX_SCAN_SET_BYTES } from './scan-limits.js'
import { checkAxis, identity, rigid, toScene } from './quality-frame.js'

const mesh=/\.(stl|ply|obj)$/i
const filename=value=>value.trim().split(/[\\/]/).at(-1)
const child=(node,key)=>Array.from(node?.children??[]).find(element=>element.localName===key)
const value=(node,key)=>child(node,key)?.textContent.trim()??''
const toothNumbers=node=>Array.from(child(node,'ToothNumbers')?.children??[],tooth=>tooth.textContent.trim())
  .filter(tooth=>/^[1-4][1-8]$/.test(tooth))

function matrix(node,key) {
  const block=child(node,key)
  if (!block) return null
  const transform=identity.map((_,i)=>Number(value(block,'_'+Math.floor(i/4)+i%4)||NaN))
  return rigid(transform)
}

const vector=node=>['x','y','z'].map(key=>Number(value(node,key)||NaN))

function scanRole(scan,name) {
  const type=value(scan,'PartType')
  if (type==='BiteRegister'||/bite|vestib/i.test(name)) return 'bite'
  if ((type&&!['UnsegmentedJaw','Antagonist'].includes(type))||/pre[-_ ]?op/i.test(name)) return 'scan'
  const arches=new Set(toothNumbers(scan).map(number=>Number(number)<30?'upper':'lower'))
  const fromName=/upper[-_ ]?jaw|maxill/i.test(name)?'upper':/lower[-_ ]?jaw|mandib/i.test(name)?'lower':null
  if (arches.size>1||(fromName&&arches.size&&!arches.has(fromName)))
    throw new Error('В описании челюсти и номерах зубов есть противоречие для «'+name+'». Проверьте проект в DentalCAD.')
  return fromName??[...arches][0]??(type==='Antagonist'?'antagonist':'scan')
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
  const exportedTeeth=new Set(matching.flatMap(toothNumbers))
  const absent=[...teeth].filter(n=>!exportedTeeth.has(n))
  if (absent.length) throw new Error('В составе реставраций не найдены зубы из позиции наряда · '+absent.join(', ')+'. Проверьте экспорт.')
  const scans=Array.from(child(root,'ScanFiles')?.children??[]).filter(entry=>entry.localName==='ScanFile')
  const mainMatrix=matrix(root,'MatrixToScanDataFiles')
  const toothData=Array.from(child(root,'Teeth')?.children??[])
  const rows=[]
  const missing=[]
  for (const [entries,restore] of [[matching,true],[scans,false]]) {
    for (const entry of entries) {
      const name=filename(value(entry,restore?'Filename':'FileName'))
      if (!name) continue
      if (!mesh.test(name)) { missing.push({name,role:'scan'});continue }
      const role=restore?'restoration':scanRole(entry,name)
      const source=matrix(entry,restore?'ZRotationMatrix':'TransformationMatrix')
      if (restore&&!source)
        throw new Error('В экспорте нет ZRotationMatrix для «'+name+'». Нельзя определить положение детали. Повторите экспорт в DentalCAD.')
      const transform=source&&toScene(role,source)
      const scanSpace=restore&&(matrix(entry,'MatrixToScanDataFiles')??mainMatrix)
      if (scanSpace&&value(entry,'ExportInformation').startsWith('RotateToAxisInsertion')) {
        for (const tooth of toothData.filter(t=>toothNumbers(entry).includes(value(t,'Number')))) {
          const axis=child(tooth,'Axis'), scanAxis=child(tooth,'AxisInsertionScanInfo')
          if (axis&&scanAxis) checkAxis(transform,vector(axis),scanSpace,vector(scanAxis))
        }
      }
      const hash=(value(entry,'FileHashSHA256')||value(entry,restore?'FileHashSHA1':'FileHash')).toLowerCase()
      rows.push({name,role,source,transform,hash:/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(hash)?hash:'',
        unregistered:value(entry,'IsUnregistered').toLowerCase()==='true',teeth:toothNumbers(entry)})
    }
  }
  const layers=[]
  const names=new Map()
  for (const row of rows) {
    const key=row.name.toLowerCase()
    const prior=names.get(key)
    if (prior) {
      if (row.role!=='scan'||prior.role!=='scan')
        throw new Error('Неоднозначная роль файла «'+row.name+'» в проекте.')
      // Repeated auxiliary meshes can carry distinct poses. Omit both
      // references instead of selecting whichever one appeared first.
      prior.unregistered=true
    } else names.set(key,row)
  }
  let bytes=0
  for (const [key,row] of names) {
    const file=candidates.get(key)
    if (!file||row.unregistered||!row.transform||!row.hash) {missing.push(row);continue}
    if (!file.size||file.size>MAX_SCAN_BYTES||bytes+file.size>MAX_SCAN_SET_BYTES||layers.length>=40)
      throw new Error('Комплект должен содержать до 40 моделей по 100 МБ, всего до 300 МБ.')
    if (!await verify(file,row))
      throw new Error('Файл «'+row.name+'» отличается от версии в метаданных exocad.')
    bytes+=file.size
    layers.push({...row,file,registered:true})
  }
  const missingRestorations=missing.filter(row=>row.role==='restoration')
  if (missingRestorations.length) {
    const names=[...new Set(missingRestorations.map(row=>row.name))]
    const listed=names.slice(0,3).join(', ')+(names.length>3?' и ещё '+(names.length-3):'')
    throw new Error('Проверьте файлы готовой реставрации: '+listed+
      '. Нужны оригинальные модели и .constructionInfo с контрольными суммами из одной папки.')
  }
  return {design,layers,bytes,missing}
}
