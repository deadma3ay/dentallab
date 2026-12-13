import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, fields } from './ui'

const qty = amount => String(Number(amount)/1000).replace('.',',')
const stockName = m => m.name+' · '+m.sku+' ('+m.unit+')'
const lines = task => [task,...(task.extra_materials||[])]

export function MaterialRule({materials,line,onChange}) {
  const [query,search]=useState('')
  const current=materials.find(m=>m.id===line.material_id)
  if (!current) return null
  const allowed=line.replacement_ids
  const mode=!allowed?'manual':allowed.length?'list':'fixed'
  const choices=materials.filter(m=>m.unit===current.unit&&m.id!==current.id)
  const matching=choices.filter(m=>stockName(m).toLowerCase().includes(query.trim().toLowerCase()))
  return <details className="w-full min-w-0 rounded-lg border px-3 py-2 text-sm">
    <summary className="cursor-pointer break-words text-primary">
      Замены для {current.sku} · {mode==='manual'?'вручную':mode==='fixed'?'только этот артикул':'разрешено '+allowed.length}
    </summary>
    <div className="mt-3 space-y-3">
      <Choice label={'Правило замены для '+current.sku} value={allowed?'approved':'manual'}
        options={[[ 'approved','Только утверждённые материалы' ],['manual','Владелец выбирает вручную']]}
        onValueChange={v=>onChange(v==='approved'?[]:undefined)} />
      {allowed?<><p className="text-muted-foreground">Исходный материал разрешён всегда. Отметьте допустимые замены в той же единице учёта. Пустой список запрещает замену.</p>
        {choices.length>5&&<Field type="search" label="Поиск по названию или артикулу" value={query} onChange={e=>search(e.target.value)}/>}
        <div className="max-h-52 space-y-1 overflow-y-auto p-1">
          {matching.map(m=><Label key={m.id} className="flex items-start gap-2 py-1.5 leading-normal">
            <Checkbox className="mt-0.5" checked={allowed.includes(m.id)} onCheckedChange={v=>onChange(
              v===true?[...allowed,m.id]:allowed.filter(id=>id!==m.id))}/>
            <span className="min-w-0 break-words">{stockName(m)}</span>
          </Label>)}
          {!matching.length&&<p className="text-muted-foreground">{query?'Нет совпадений':'Других материалов с этой единицей пока нет.'}</p>}
        </div></>:<p className="text-muted-foreground">При замене владелец выбирает материал из общего списка склада.</p>}
    </div>
  </details>
}

export function asMaterialLine(task,line) {
  return {...task,...line,primary_id:task.material_id,material_options:line.material_options}
}

function eligible(row) {
  const used=[row.primary_id,...(row.extra_materials??[]).map(s=>s.material_id)]
  return (row.material_options||[]).filter(m=>m.id!==row.material_id&&!used.includes(m.id))
}

export function MaterialShortages({orderId,csrf,onSaved,grouped=false}) {
  const queue=useQuery('production-queue',{order:orderId})
  const [editing,edit]=useState(null)
  return <Result state={queue}>{tasks=>{
    const missing=tasks.filter(t=>!t.started_at&&!t.finished_at&&!t.order_paused&&!t.item_canceled_at)
      .flatMap(task=>lines(task).filter(s=>s.material_id&&Number(s.required_quantity)>Number(s.reserved_quantity))
        .map(s=>asMaterialLine(task,s)))
    if (!missing.length) return null
    const Block=grouped?'details':'section'
    return <Block className="panel space-y-3 p-3 text-sm [overflow-wrap:anywhere]" aria-label="Дефицит материалов">
      {grouped?<summary className="cursor-pointer font-semibold">Резерв и замены по заданиям</summary>:
        <h3 className="font-semibold">Дефицит материалов</h3>}
      {missing.map(row=>{
        const ready=eligible(row).filter(m=>Number(m.available)>=Number(row.required_quantity))
        return <div key={row.id+row.material_id} className="space-y-1.5 border-t pt-2">
          <p className="font-medium">{[row.name,row.item_teeth,row.material,row.material_sku].filter(Boolean).join(' · ')}</p>
          <p>Не хватает {qty(row.required_quantity-row.reserved_quantity)} {row.unit} · резерв {qty(row.reserved_quantity)} из {qty(row.required_quantity)} {row.unit}</p>
          {row.material_options&&<p className="text-muted-foreground">{ready.length
            ?'Хватает на всё задание · '+ready.map(m=>m.sku).join(', ')
            :eligible(row).length?'У разрешённых замен тоже есть дефицит.':'Других разрешённых материалов нет.'}</p>}
          <Button size="sm" type="button" variant="outline" onClick={()=>edit(row)}>
            {eligible(row).length?'Проверить замены':row.material_options?'Уточнить норму':'Изменить материал'}
          </Button>
        </div>
      })}
      <Dialog open={!!editing} onOpenChange={open=>{if (!open) edit(null)}}>
        {editing&&<ProductionMaterialForm orderId={orderId} task={editing} csrf={csrf}
          onSaved={()=>{edit(null);queue.refresh();onSaved()}} />}
      </Dialog>
    </Block>
  }}</Result>
}

function ManualPlan(props) {
  const stock=useQuery('stock',{options:'1'})
  return <Result state={stock}>{materials=><PlanFields {...props} materials={materials}/>}</Result>
}

export function ProductionMaterialForm(props) {
  const {task}=props
  return <DialogContent className="max-h-[92dvh] grid-cols-1 overflow-y-auto [overflow-wrap:anywhere]">
    <DialogHeader><DialogTitle>План материала</DialogTitle>
      <DialogDescription>{[task.name,task.item_name,task.item_teeth].filter(Boolean).join(' · ')}</DialogDescription>
    </DialogHeader>
    {task.material_options?<PlanFields {...props} materials={task.material_options}/>:<ManualPlan {...props}/>}
  </DialogContent>
}

function PlanFields({orderId,task,csrf,onSaved,materials}) {
  const mutation=useMutation(csrf)
  const [materialId,setMaterialId]=useState(task.material_id||'none')
  const [quantity,setQuantity]=useState(qty(task.required_quantity))
  const [accept,confirm]=useState(false)
  const extra=task.adding||!!task.ordinal
  const byUsage=!extra&&['gram','ml'].includes(task.billing_unit)
  const used=[task.primary_id,...(task.extra_materials??[]).map(s=>s.material_id)]
  const options=materials.filter(row=>(row.id===task.material_id||!used.includes(row.id))&&
    (!byUsage||row.unit===(task.billing_unit==='gram'?'г':'мл')))
  const selected=options.find(row=>row.id===materialId)
  const restricted=!!task.material_options
  const swap=restricted&&materialId!==task.material_id
  const required=/^\d{1,7}([.,]\d{1,3})?$/.test(quantity.trim())?Math.round(Number(quantity.replace(',','.'))*1000):0
  const expected=swap&&selected?Math.min(required,Number(selected.available)):0
  const partial=swap&&expected<required
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    if (partial&&!accept) return
    mutation.send('production-material-change',{order_id:orderId,id:task.id,
      add_supply:!!task.adding,previous_material_id:task.material_id||undefined,
      material_id:materialId==='none'?'':materialId,material_revision:Number(task.material_revision),
      ...(swap?{expected_reserve:expected,accept_shortage:partial&&accept}:{}),
      quantity,reason:fields(event.currentTarget).reason},onSaved)
  }}>
    {restricted&&<div className="space-y-1 rounded-lg border p-3 text-sm">
      <p className="font-medium">{task.material} · {task.material_sku}</p>
      <p>В резерве {qty(task.reserved_quantity)} из {qty(task.required_quantity)} {task.unit}</p>
      <p className="text-muted-foreground">{options.length===1?'Для этой операции доступен только текущий артикул.':'Выберите разрешённую замену. Свободный запас указан без чужих резервов, карантина и заблокированных партий.'}</p>
    </div>}
    <Choice className="grid-cols-1 [&_button]:h-auto! [&_button]:min-w-0 [&_button_span]:min-w-0" label="Складской материал" name="material" value={materialId} onValueChange={value=>{
      setMaterialId(value)
      confirm(false)
      setQuantity(restricted||value===task.material_id?qty(task.required_quantity):'')
    }} options={[...(restricted||byUsage||task.adding||(!extra&&task.extra_materials?.length)?[]:[['none',extra?'Убрать материал':'Без материала']]),
      ...options.map(m=>[m.id,<span key={m.id} className="max-w-[min(24rem,70vw)] text-left whitespace-normal [overflow-wrap:anywhere]">
        {restricted&&m.id!==task.material_id?m.name+' · '+m.sku+' · свободно '+qty(m.available)+' '+m.unit:stockName(m)}
      </span>])]} />
    {selected&&<Field label={'Норма на всё задание, '+selected.unit} value={quantity}
      inputMode="decimal" required onChange={event=>{setQuantity(event.target.value);confirm(false)}} />}
    {swap&&required>0&&<div className="space-y-2 text-sm" aria-live="polite">
      <p>Освободится {qty(task.reserved_quantity)} {task.unit} · {task.material_sku}</p>
      <p className="font-medium">В новый резерв попадёт {qty(expected)} из {qty(required)} {task.unit} · {selected?.sku}</p>
      {partial&&<Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={accept} onCheckedChange={v=>confirm(v===true)}/>
        Подтверждаю замену с дефицитом {qty(required-expected)} {task.unit}. Задание будет ждать материал.
      </Label>}
    </div>}
    <Field label="Причина изменения" name="reason" maxLength={300} required />
    <Problem>{mutation.error}</Problem>
    <DialogFooter><Button type="submit" disabled={mutation.pending||(task.adding||materialId!=='none')&&!selected||
      (partial&&!accept)||(restricted&&(!required||(!swap&&required===Number(task.required_quantity))))}>
      {swap?'Подтвердить замену':'Сохранить'}
    </Button></DialogFooter>
  </form>
}
