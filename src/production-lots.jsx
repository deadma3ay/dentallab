import { useRef, useState } from 'react'
import { Plus, X } from 'lucide-react'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { ScanTag, lotTag } from './labels'
import { Choice, Field, date, rub } from './ui'
import { usageLabel, VersionEstimate } from './consumption-source'

const qty=n=>String(Number(n)/1000).replace('.',',')
const milli=s=>/^\d{1,7}([.,]\d{1,3})?$/.test(s.trim())?Math.round(Number(s.replace(',','.'))*1000):null
const title=lot=>[lot.label||(lot.opening_balance?'Начальный остаток':'Партия'),lotTag(lot.id)].join(' · ')
const option=(lot,unit)=>[title(lot),(lot.maximum!=null?'до ':'')+qty(lot.remaining)+' '+unit,lot.quarantined?'карантин':lot.expires_on&&'до '+date(lot.expires_on)].filter(Boolean).join(' · ')

export function UsedLots({lots=[]}) {
  if (!lots.length) return null
  return <ul className="my-1 space-y-1 text-sm text-muted-foreground" aria-label="Фактические партии">
    {lots.map(lot=><li key={lot.task_id+'-'+lot.id} className="break-words">
      {lot.rework&&'Доработка · '}{lot.operation} · {lot.material} · {title(lot)} · {qty(lot.quantity)} {lot.unit}
      {'cost' in lot&&(' · '+(lot.cost==null?'Стоимость неизвестна':rub(lot.cost)))}
    </li>)}
  </ul>
}

export function useConsumption(task,correction=false) {
  const [values,setValues]=useState({})
  function line(row) {
    const key=row.material_id
    const patch=changes=>setValues(prev=>({...prev,[key]:{...prev[key],...changes}}))
    return consumptionLine(row,correction,values[key]||{},patch)
  }
  const latest=task.outputs?.[0]
  const last=task.runs?.[0]
  const canFinish=last?.outcome==='done'&&last.output_id===latest?.id
  const primary=!correction&&latest?{
    ready:canFinish,data:{run_id:last?.id},
    input:<div className="min-w-0 basis-full space-y-1 whitespace-normal rounded-lg border p-3 text-sm">
      <p className="font-medium">{task.material} · версия {latest.revision}</p>
      <VersionEstimate model={latest} task={task}/>
      <p>Списано по запускам {qty(task.run_quantity)} {task.unit} · в резерве {qty(task.reserved_quantity)} {task.unit}</p>
      {canFinish?<p className="text-muted-foreground">При завершении остаток резерва освободится.</p>:
        <p className="text-amber-800">Для завершения нужен успешный запуск с этой версией.</p>}
    </div>
  }:line(task)
  if (correction||!task.extra_materials?.length) return primary
  const extra=task.extra_materials.map(s=>({...line(s),material_id:s.material_id}))
  return {input:<div className="grid max-w-4xl min-w-0 basis-full items-start gap-3 lg:grid-cols-2">
      {primary.input}{extra.map(row=><div className="min-w-0" key={row.material_id}>{row.input}</div>)}
    </div>,ready:primary.ready&&extra.every(row=>row.ready),
    data:{...primary.data,extra_materials:extra.map(row=>({material_id:row.material_id,...row.data}))}}
}

function LotLookup({scan,code,setCode,children}) {
  const field=useRef(null)
  return <>
    <div className="flex flex-wrap gap-2">
      {children}
      <ScanTag lot onRead={scan} manualRef={field} fallback="Ввести код партии"/>
    </div>
    <details>
      <summary className="cursor-pointer text-primary">Ввести код партии</summary>
      <div className="mt-2 flex flex-wrap items-end gap-2">
        <Field ref={field} label="Код бирки или партии" className="min-w-0 flex-auto sm:flex-1" autoComplete="off" maxLength={80}
          value={code} onChange={event=>setCode(event.target.value)} onKeyDown={event=>{
            if(event.key==='Enter'){event.preventDefault();scan(code)}
          }} />
        <Button type="button" variant="outline" disabled={!code.trim()} onClick={()=>scan(code)}>Выбрать</Button>
      </div>
    </details>
  </>
}

function consumptionLine(task,correction,state,patch) {
  if (!task.material_id) return {ready:true,data:{}}
  const lots=task.available_lots||[]
  const single=lots.length===1
  const norm=Number(task.base_material_quantity??task.required_quantity)
  const lines=state.lines??(correction&&task.before.length
    ?task.before.map(row=>({lot_id:row.id,quantity:qty(row.quantity)}))
    :[{lot_id:single?lots[0].id:'',quantity:qty(correction?0:Math.min(norm,Number(task.reserved_quantity)))}])
  const {code='',error=''}=state
  const setLines=lines=>patch({lines,measured:false})
  const setError=error=>patch({error})
  const setCode=code=>patch({code})
  const unit=task.unit
  const selected=new Set(lines.map(row=>row.lot_id))
  const total=lines.reduce((n,row)=>n+(milli(row.quantity)||0),0)
  const left=correction?Number(task.available)+lots.reduce((sum,lot)=>sum+(lot.blocked?0:lot.retained),0)
    -lines.reduce((sum,row)=>sum+(lots.find(l=>l.id===row.lot_id)?.blocked?0:milli(row.quantity)||0),0)
    :Number(task.reserved_quantity)-total
  const valid=lines.every(row=>{
    const amount=milli(row.quantity)
    const lot=lots.find(l=>l.id===row.lot_id)
    return amount===0&&lines.length===1||amount>0&&lot&&amount<=Number(lot.remaining)
  })
  function update(index,values) {
    setLines(lines.map((row,i)=>i===index?{...row,...values}:row))
    setError('')
  }
  function scan(raw) {
    const value=raw.trim().toUpperCase()
    const matches=lots.filter(l=>lotTag(l.id)===value)
    const candidates=matches.length?matches:lots.filter(l=>l.label&&l.label.toUpperCase()===value)
    if (candidates.length!==1) {
      setError(candidates.length?'Такой номер есть у нескольких партий. Уточните код DLL на бирке.':'Код не найден среди доступных партий этого материала.')
      return
    }
    const lot_id=candidates[0].id
    const index=lines.findIndex(row=>!row.lot_id)
    if (selected.has(lot_id)) {
      if (index!==-1) setError('Эта партия уже выбрана. Для пустой строки выберите другую партию.')
      else {setError('');setCode('')}
      return
    }
    if (index!==-1) update(index,{lot_id})
    else if (lines.length===1) update(0,{lot_id})
    else {setError('Сначала добавьте строку партии.');return}
    setCode('')
  }
  const measured=!!state.measured&&state.measurement===JSON.stringify(lines)
  const origin=measured?'measured':total===norm?'norm':'declared'
  const input=<div className="w-full min-w-0 space-y-2 whitespace-normal rounded-lg border p-3 text-sm sm:max-w-md">
    <p className="font-medium">{task.material} · {correction?'свободно '+qty(task.available):'резерв '+qty(task.reserved_quantity)} {unit}</p>
    {!lots.length&&<p className="text-amber-800">Нет доступных партий. Обновите задание или укажите нулевой расход, если материал не использовался.</p>}
    {lines.map((row,index)=>{
      const lot=lots.find(l=>l.id===row.lot_id)
      const amount=milli(row.quantity)
      const choices=lots.filter(l=>l===lot||!selected.has(l.id))
      return <div key={index} className="space-y-2">
        {single?<p className="break-words">{option(lots[0],unit)}</p>:lots.length>1&&
          <Choice label={'Партия '+(index+1)} value={row.lot_id} onValueChange={v=>update(index,{lot_id:v})}
            options={choices.map(l=>[l.id,option(l,unit)])} />}
        {lot?.expired&&<p className="text-amber-800">Срок годности партии истёк.</p>}
        {lot?.blocked&&<p className="text-amber-800">Расход из этой партии можно только уменьшить.</p>}
        <div className="flex items-end gap-2">
          <Field className="min-w-0 flex-1" label={'Фактический расход, '+unit} required inputMode="decimal" value={row.quantity}
            onChange={event=>update(index,{quantity:event.target.value})} />
          {lines.length>1&&<Button type="button" variant="outline" size="icon" aria-label={'Убрать партию '+(index+1)}
            onClick={()=>{setLines(lines.filter((_,i)=>i!==index));setError('')}}><X /></Button>}
        </div>
        {amount===null&&row.quantity&&<p className="text-destructive">Укажите до трёх знаков после запятой.</p>}
        {amount===0&&lines.length>1&&<p className="text-destructive">Укажите расход или уберите строку.</p>}
        {lot&&amount>Number(lot.remaining)&&<p className="text-destructive">В партии осталось {qty(lot.remaining)} {unit}.</p>}
      </div>
    })}
    {lots.length>1&&<LotLookup scan={scan} code={code} setCode={setCode}>
      {lines.length<lots.length&&<Button variant="outline" type="button" size="sm" disabled={selected.has('')}
        onClick={()=>{setLines([...lines,{lot_id:'',quantity:left>0?qty(left):''}]);setError('')}}><Plus />Ещё партия</Button>}
    </LotLookup>}
    {!correction&&<>
      <Label className="min-h-8 leading-5"><Checkbox checked={measured} aria-label={'Расход измерен · '+task.material}
        onCheckedChange={v=>patch({measured:v===true,measurement:JSON.stringify(lines)})}/>Расход измерен</Label>
      <p className="text-muted-foreground">{usageLabel(origin)} · норма {qty(norm)} {unit}</p>
    </>}
    {error&&<p role="alert" className="text-destructive">{error}</p>}
    {correction?<p className={left<0?'text-destructive':'text-muted-foreground'}>
      {left<0?'Недостаточно свободного материала. Проверьте резервы.':'Было '+qty(task.actual_quantity)+' '+unit+' · станет '+qty(total)+' '+unit}
    </p>:left<0?<p className="text-destructive">Сверх резерва {qty(-left)} {unit}. Сначала согласуйте дополнительный расход.</p>:
      <p className="text-muted-foreground">К списанию {qty(total)} {unit}{left>0?' · Снять резерв '+qty(left)+' '+unit:''}</p>}
  </div>
  return {input,total,ready:valid&&left>=0&&selected.size===lines.length&&!error,
    data:{quantity:qty(total),lot_usage:total===0?[]:lines,...(correction?{}:{usage_origin:origin})}}
}
