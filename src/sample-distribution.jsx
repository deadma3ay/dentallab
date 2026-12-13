import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date } from './ui'

const short=id=>id.slice(0,8).toUpperCase()
const status={origin:'В клинике',courier:'У курьера',received:'В лаборатории'}
const itemTitle=i=>[i.teeth,i.name,i.sku,i.input_kind==='both'&&'нужен также скан'].filter(Boolean).join(' · ')
const orderTitle=o=>['№ '+o.number,o.doctor,o.case_code].filter(Boolean).join(' · ')

export function LinkPickup({row,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const action=useMutation(csrf)
  return <Dialog open={open} onOpenChange={v=>{
    if (!action.pending) { action.setError('');setOpen(v) }
  }}>
    <DialogTrigger asChild><Button variant="outline">Связать с нарядом</Button></DialogTrigger>
    <DialogContent className="flex max-h-[92dvh] flex-col gap-3 overflow-hidden p-4 sm:max-w-2xl sm:p-6">
      <DialogHeader className="shrink-0 pr-6">
        <DialogTitle>Распределить места</DialogTitle>
        <DialogDescription className="line-clamp-2 [overflow-wrap:anywhere]">{[row.clinic,row.branch?.name,'Заявка '+short(row.id)].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      {open&&<Distribution pickup={row.id} action={action} done={()=>{setOpen(false);refresh()}}/>}
    </DialogContent>
  </Dialog>
}

function Distribution({pickup,action,done}) {
  const [term,search]=useState('')
  const [query,filter]=useState('')
  const [assign,setAssign]=useState({})
  const [stale,conflict]=useState(false)
  const [version,setVersion]=useState('')
  const state=useQuery('journal-sample-distribution',{pickup,q:query})
  useEffect(()=>{
    const timer=setTimeout(()=>filter(term.trim()),240)
    return ()=>clearTimeout(timer)
  },[term])
  function reset(){
    setAssign({})
    setVersion('')
    conflict(false)
    action.setError('')
    search('')
    filter('')
    state.refresh()
  }
  const dirty=term.trim()!==query
  const chosen=Object.entries(assign)
  const cases=[...new Map(chosen.map(([,v])=>[v.order.id,v.order])).values()]
  const missing=cases.flatMap(order=>order.items.filter(item=>!chosen.some(([,v])=>
    v.order.id===order.id&&v.items.includes(item.id))).map(i=>'№ '+order.number+' · '+(i.teeth||i.name)))
  const links=chosen.map(([shipment_id,v])=>({shipment_id,order_id:v.order.id,order_version:v.order.version,item_ids:v.items}))
  const changed=stale||!!(version&&state.data&&version!==state.data.version)
  const blocked=dirty||changed||action.pending||state.loading||!state.data||state.dataKey!==JSON.stringify({pickup,q:query})
  function update(box,order,items) {
    if (blocked) return
    const next={...assign}
    if (!order) delete next[box.id]
    else next[box.id]={order,items}
    action.setError('')
    setAssign(next)
    setVersion(Object.keys(next).length?state.data.version:'')
  }
  return <>
    <div data-sample-places="" className="min-h-0 space-y-3 overflow-y-auto p-1 text-sm">
      <p className="text-muted-foreground">Выберите наряд для каждого места, которое удалось опознать. Остальные можно связать позже.</p>
      <Field label="Найти наряд" type="search" autoComplete="off" maxLength={100} value={term}
        placeholder="Номер, код случая или врач" disabled={action.pending||changed} onChange={e=>search(e.target.value)}/>
      <Result state={state}>{data=>{
        if (!data.places.length) return <p>Свободных мест нет. Проверьте уже связанные места и отметки о проблемах.</p>
        if (!query&&!data.orders.length) return <p>Нет нарядов, ожидающих привязки. Можно создать наряд по заявке.</p>
        return <>
          {data.more&&<p>Показаны первые 50 нарядов. Уточните поиск или укажите точный номер со знаком №.</p>}
          {!data.orders.length&&<p>По запросу ничего не найдено. Проверьте номер, код или врача.</p>}
          {data.places.map(box=>{
            const selected=assign[box.id]
            const order=selected?.order
            const rows=order&&!data.orders.some(o=>o.id===order.id)?[order,...data.orders]:data.orders
            const all=order&&selected.items.length===order.items.length
            return <section key={box.id} className="grid min-w-0 grid-cols-1 items-center gap-3 rounded-lg border bg-card p-3 [overflow-wrap:anywhere] sm:grid-cols-2">
              <div>
                <h3 className="font-semibold">Место {box.number} · {box.contents}</h3>
                <p className="text-xs text-muted-foreground">{short(box.id)} · {status[box.state]}</p>
              </div>
              <Choice label={'Наряд для места '+box.number} value={order?.id||'later'} disabled={blocked}
                className="min-w-0 grid-cols-1 [&_button]:min-w-0 [&_button>span]:min-w-0 [&_button>span]:overflow-hidden [&_button_span_span]:truncate"
                options={[['later','Связать позже'],...rows.map(o=>[o.id,
                  <span className="block min-w-0 max-w-[min(26rem,calc(100vw-6rem))] whitespace-normal [overflow-wrap:anywhere]">{orderTitle(o)}</span>])]}
                onValueChange={id=>{
                  const next=rows.find(o=>o.id===id)
                  update(box,next,next?.items.length===1?[next.items[0].id]:[])
                }}/>
              {order&&<div className="space-y-2 sm:col-span-2">
                <p className="text-xs text-muted-foreground">{order.case_code} · {order.title} · срок {date(order.due_on)}</p>
                {order.items.length===1?<p>{itemTitle(order.items[0])}</p>:<div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                  <Button size="sm" type="button" variant="outline" disabled={blocked}
                    onClick={()=>update(box,order,all?[]:order.items.map(i=>i.id))}>
                    {all?'Снять выбор':'Все изделия наряда'}
                  </Button>
                  {order.items.map(i=><Label key={i.id} className="min-h-9 min-w-0 items-center leading-normal">
                    <Checkbox disabled={blocked} checked={selected.items.includes(i.id)}
                      aria-label={'Место '+box.number+' · '+itemTitle(i)}
                      onCheckedChange={on=>update(box,order,on?[...selected.items,i.id]:selected.items.filter(id=>id!==i.id))}/>
                    {itemTitle(i)}
                  </Label>)}
                </div>}
              </div>}
            </section>
          })}
        </>
      }}</Result>
    </div>
    <div className="max-h-[42dvh] shrink-0 space-y-2 overflow-auto border-t pt-3 text-sm">
      <Problem>{action.error||changed&&'Состав заявки изменился. Обновите список мест и проверьте распределение.'}</Problem>
      {changed?<Button variant="outline" onClick={reset}>Обновить список мест</Button>:<>
        {links.length>0&&<p role="status" className="break-words">
          {links.some(l=>!l.item_ids.length)?'Отметьте изделия для каждого выбранного места.':
            missing.length?'Нужны образцы для изделий '+missing.slice(0,3).join(', ')+(missing.length>3?'…':''):
            'Выбрано мест '+links.length+' из '+(state.data?.places.length??'…')+' · нарядов '+cases.length}
        </p>}
        <div className="flex flex-wrap items-center justify-between gap-2">
          <span className="text-xs text-muted-foreground">Приёмку и проверку подтвердите отдельно.</span>
          <Button type="button" disabled={blocked||!links.length||!!missing.length||links.some(l=>!l.item_ids.length)}
            onClick={()=>action.send('journal-sample-distribute',{pickup,version,links},done,e=>conflict(e.status===409))}>
            Подтвердить привязку
          </Button>
        </div>
      </>}
    </div>
  </>
}
