import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useQuery, useMutation } from './api'
import { Problem, Result } from './ui'
import { workFields } from './work-fields'
import { explicitQuantity } from './work-kinds'
import { inputLabels } from './samples'
import { draftLink } from './journal-draft'
import { officeDraftLink } from './office-draft'

const muted='block text-sm text-muted-foreground'
const fields=[['teeth','Зубы'],['shade','Оттенок'],['implant_system','Система импланта'],['material','Материал'],['work_content','Состав работы']]

export function RepeatWorks({order,csrf,office=false}) {
  const [open,setOpen]=useState(false)
  const [selection,setSelection]=useState(null)
  const mutation=useMutation(csrf)
  if (order.status==='canceled'||(office?order.handover_mode:!order.handover_mode)) return null
  if (!order.items.some(i=>(office||i.kind)&&!i.canceled_at)) return null
  return <Dialog open={open} onOpenChange={v=>{if (!mutation.pending) {setOpen(v);mutation.setError('')}}}>
    <DialogTrigger asChild><Button type="button" variant="outline" className="max-lg:min-h-11" size="sm">Повторить состав</Button></DialogTrigger>
    <DialogContent className="flex max-h-[92dvh] flex-col overflow-y-auto p-4 sm:max-w-xl sm:p-5 max-lg:[&>[data-slot=dialog-close]]:right-1 max-lg:[&>[data-slot=dialog-close]]:top-1 max-lg:[&>[data-slot=dialog-close]]:grid max-lg:[&>[data-slot=dialog-close]]:size-11 max-lg:[&>[data-slot=dialog-close]]:place-items-center">
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Повторить состав наряда № {order.number}</DialogTitle>
        <DialogDescription>{office?'Отметьте работы для нового черновика. Цены возьмём из текущего прайса. Срок, файлы и оплаты останутся в прежнем наряде.':
          'Выберите изделия и параметры. Стоимость пересчитается в новом наряде. Срок, заметки, файлы, образцы и оплаты останутся в прежнем.'}</DialogDescription>
      </DialogHeader>
      {open&&<RepeatReview office={office} key={order.id} id={order.id} mutation={mutation} selection={selection} setSelection={setSelection}/>}
    </DialogContent>
  </Dialog>
}

function RepeatReview({id,office,...props}) {
  const review=useQuery(office?'office-repeat-preview':'journal-repeat-preview',{id})
  return <Result state={review}>{data=>
    <RepeatSelection office={office} review={data} refresh={review.refresh} {...props}/>}
  </Result>
}

function RepeatSelection({office,review,mutation,refresh,selection,setSelection}) {
  const {doctor,branch,items}=review
  const allowed=items.filter(i=>!i.reason)
  const state=selection?.version===review.version?selection:{version:review.version,selected:{},keepDoctor:!!doctor?.active}
  const {selected,keepDoctor}=state
  const select=value=>setSelection({...state,selected:value})
  const ids=Object.keys(selected)
  const all=ids.length===allowed.length
  const presets=office?allowed.filter(i=>selected[i.id]).map(i=>[i.id,i.options.filter(key=>key==='material'||key==='shade')])
    .filter(([,keys])=>keys.length):[]
  const included=presets.every(([id,keys])=>keys.every(key=>selected[id].includes(key)))
  function applyPresets(include) {
    const next={...selected}
    for (const [id,keys] of presets) {
      const rest=selected[id].filter(key=>!keys.includes(key))
      next[id]=include?[...rest,...keys]:rest
    }
    select(next)
  }
  const change=(id,fields)=>{
    const next={...selected}
    if (fields) next[id]=fields
    else delete next[id]
    select(next)
  }
  return <>
    <div className="min-h-36 min-w-0 space-y-3 overflow-y-auto px-1 text-sm [overflow-wrap:anywhere]">
      <div>
        <p className="font-medium">{[review.clinic_name,branch?.active&&branch.name].filter(Boolean).join(' · ')}</p>
        {branch&&!branch.active&&<p className={muted}>Филиал в архиве. Проверьте филиал в новом наряде.</p>}
        {doctor?.active?<Label className="flex min-h-11 cursor-pointer gap-2 leading-5">
          <Checkbox checked={keepDoctor} disabled={mutation.pending} onCheckedChange={v=>setSelection({...state,keepDoctor:v===true})}/>
          Врач · {doctor.name}
        </Label>:<p className={muted}>Выберите действующего врача в новом наряде.</p>}
      </div>
      {presets.length>1&&<Label className="flex min-h-11 cursor-pointer gap-2 leading-5">
        <Checkbox disabled={mutation.pending} checked={included} onCheckedChange={v=>applyPresets(v===true)}/>
        Перенести материалы и оттенки всех выбранных работ
      </Label>}
      <div className="divide-y rounded-lg border bg-card px-3">{items.map(item=>{
        const chosen=selected[item.id]
        const options=fields.filter(([key])=>office?item.options.includes(key):
          key!=='teeth'&&item[key]&&workFields(item,item.kind)[key]!=='hidden'&&(key!=='material'||!item.current_material))
        return <div key={item.id} className="py-2">
          <Label className="flex min-h-11 cursor-pointer gap-3 leading-5">
            <Checkbox disabled={!!item.reason||mutation.pending} checked={!!chosen}
              onCheckedChange={v=>change(item.id,v?[]:null)}/>
            <span>{[item.name,item.teeth].filter(Boolean).join(' · ')}
              <span className={muted}>{[item.kind==='bridge'&&'Мост целиком',(office||explicitQuantity(item.kind))&&item.quantity+' '+item.original_unit,!office&&inputLabels[item.input_kind]].filter(Boolean).join(' · ')}</span>
            </span>
          </Label>
          {item.reason?<p className="ml-7 text-destructive">{item.reason}</p>:<>
            {office&&!item.catalog_item_id&&<p className="ml-7 text-muted-foreground">Вне прайса. Укажите новую цену в черновике.</p>}
            {item.current_name&&item.current_name!==item.name&&<p className="ml-7">В каталоге теперь «{item.current_name}»</p>}
            {item.current_material&&<p className="ml-7 text-muted-foreground">По каталогу · {item.current_material}
              {item.material&&item.material!==item.current_material&&' (было «'+item.material+'»)'}</p>}
            {chosen&&<div className="ml-7 flex flex-wrap gap-x-4">
              {options.map(([key,title])=><Label key={key} className="flex min-h-11 cursor-pointer gap-2 leading-5">
                <Checkbox disabled={mutation.pending} checked={chosen.includes(key)}
                  onCheckedChange={v=>change(item.id,v?[...chosen,key]:chosen.filter(k=>k!==key))}/>
                {title} · {item[key]}
              </Label>)}
              {item.implant_required&&!chosen.includes('implant_system')&&
                <p className="w-full text-muted-foreground">В новом наряде потребуется система импланта.</p>}
            </div>}
          </>}
        </div>
      })}</div>
    </div>
    {mutation.error&&<div><Problem>{mutation.error}</Problem>
      <Button type="button" variant="link" className="min-h-11" onClick={()=>{mutation.setError('');refresh()}}>Обновить состав</Button>
      <a href={office?"#/orders":"#/journal/new"} className="table-link inline-flex min-h-11 items-center text-sm">{office?'К списку нарядов':'Открыть черновик'}</a></div>}
    <DialogFooter className="border-t pt-3 max-lg:[&_button]:min-h-11">
      <Button type="button" variant="outline" disabled={!allowed.length||mutation.pending}
        onClick={()=>select(all?{}:Object.fromEntries(allowed.map(i=>[i.id,selected[i.id]||[]])))}>
        {all&&allowed.length?'Снять выбор':'Выбрать все'}</Button>
      <Button type="button" disabled={!ids.length||mutation.pending} onClick={()=>{
        mutation.send(office?'office-repeat':'journal-repeat',{id:review.id,item_ids:ids,version:review.version,parameters:selected,keep_doctor:keepDoctor,...(office?{}:{separate:true})},
          result=>{window.location.hash=(office?officeDraftLink:draftLink)(result.draft_id)})
      }}>{office?'Создать черновик':'В новый наряд'} · {ids.length}</Button>
    </DialogFooter>
  </>
}
