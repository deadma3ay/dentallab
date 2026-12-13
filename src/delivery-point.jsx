import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useQuery } from './api'
import { Choice, Field, Problem, Result } from './ui'

const modes={self:'Самовывоз',delivery:'Доставка в филиал',branch:'Другой филиал клиники',custom:'Разовый адрес'}
export const pointLabel=point=>[point?.name,point?.address,point?.contact,point?.phone].filter(Boolean).join(' · ')

export function useDelivery(saved={},initial='') {
  const [mode,setMode]=useState(saved.mode||initial)
  const [to,setTo]=useState(()=>saved.delivery_to?{...saved.delivery_to,confirmed:false}:null)
  function change(key) {
    setMode(['custom','branch'].includes(key)?'delivery':key)
    setTo(key==='custom'?{kind:key,address:'',contact:''}:key==='branch'?{kind:key}:null)
  }
  function ready(origin,rows) {
    if (!mode) return false
    if (!to) return mode==='self'||!!origin
    if (!to.confirmed) return false
    if (to.kind==='custom') return !!(to.address.trim()&&to.contact.trim())
    return !!to.id&&to.id!==origin&&(!rows||rows.some(r=>r.id===to.id&&r.revision===to.revision))
  }
  return {mode,to,change,setTo,ready,payload:to?{delivery_to:to}:{}}
}

function BranchTarget({state,origin,rows}) {
  const {to,setTo}=state
  const options=rows.filter(b=>b.id!==origin)
  const selected=options.find(b=>b.id===to.id)
  const stale=!!to.id&&(!selected||selected.revision!==to.revision)
  return <>
    {!!options.length&&<Choice label="Филиал доставки" options={options.map(b=>[b.id,b.name])}
      value={stale?'':to.id||''} onValueChange={id=>{
        const target=options.find(b=>b.id===id)
        if (target) setTo({kind:'branch',id,revision:target.revision,confirmed:false})
      }}/>}
    {!options.length?<Problem>Других действующих филиалов нет. Выберите другой способ выдачи.</Problem>:
      stale?<Problem>Данные филиала изменились. Выберите точку заново и проверьте адрес.</Problem>:
      selected&&<><p>{pointLabel(selected)}</p><ConfirmPoint state={state}/></>}
  </>
}

function BranchList({clinic,...props}) {
  const branches=useQuery('clinic-branches',{clinic})
  return <Result state={branches}>{rows=><BranchTarget {...props} rows={rows}/>}</Result>
}

function ConfirmPoint({state}) {
  const {to,setTo}=state
  return <Label className="flex items-start gap-2 leading-5">
    <Checkbox className="mt-0.5" checked={!!to.confirmed} onCheckedChange={v=>setTo({...to,confirmed:v===true})}/>
    Точка выдачи согласована с клиникой
  </Label>
}

export function DeliveryChoice({state,origin,rows,clinic}) {
  const {mode,to,change,setTo}=state
  const previous=rows?.find(b=>b.id===origin?.id)?.previous_mode
  const options=Object.entries(modes).filter(([key])=>key==='branch'?to?.kind===key||!rows||
    rows.some(b=>b.id!==origin?.id):key!=='delivery'||origin?.id||mode==='delivery'&&!to)
  const edit=key=>e=>setTo({...to,[key]:e.target.value,confirmed:false})
  return <div className="min-w-0 space-y-2 text-sm [overflow-wrap:anywhere]">
    <Choice label="Способ выдачи" value={to?.kind||mode} onValueChange={change} options={options}/>
    {previous&&!to&&previous!==mode&&<Button type="button" className="h-auto whitespace-normal p-0 text-left" variant="link"
      onClick={()=>change(previous)}>Как в прошлый раз · {modes[previous]}</Button>}
    {!to&&mode==='delivery'&&(origin?.address?<p className="text-muted-foreground">{pointLabel(origin)}</p>:
      <Problem>Выберите филиал с адресом.</Problem>)}
    {to&&<section aria-label="Точка выдачи" className="space-y-3 rounded-lg border bg-muted/30 p-3">
      {to.kind==='branch'?(rows?<BranchTarget state={state} origin={origin?.id} rows={rows}/>:
        <BranchList state={state} origin={origin?.id} clinic={clinic}/>):<>
        <Field label="Адрес доставки" value={to.address} onChange={edit('address')} maxLength={240}/>
        <Field label="Контакт получателя" value={to.contact} onChange={edit('contact')} maxLength={200}/>
        {to.address.trim()&&to.contact.trim()&&<ConfirmPoint state={state}/>}
      </>}
      <p className="text-muted-foreground">Только для готовых изделий этого наряда. Адрес забора и примерки остаётся прежним.</p>
    </section>}
  </div>
}
