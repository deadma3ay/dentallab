import { useState } from 'react'
import { createPortal } from 'react-dom'
import { ListChecks, PackageCheck, Printer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Field, Heading, Problem, Result, date } from './ui'
import { placeTag, PrintLabels, ScanTag } from './labels'
import { ActionHint } from './workspace-help'
import { WorkOrderPaper } from './work-order'

const packing='#/journal/packing'
const href=id=>packing+'?list='+id
const title=row=>'Наряд № '+row.number
const product=i=>[i.name,i.teeth,i.shade].filter(Boolean).join(' · ')
const destination=row=>[row.clinic,row.branch].filter(Boolean).join(' · ')
const muted='text-sm text-muted-foreground'

export function useAssembly() {
  const [picked,set]=useState(null)
  const ids=picked||[]
  function toggle(rows,add) {
    set(add?[...new Set([...ids,...rows])]:ids.filter(id=>!rows.includes(id)))
  }
  return {active:!!picked,ids,set,toggle,box:(row,className)=>
    <Checkbox className={className} aria-label={'Выбрать наряд № '+row.number} checked={ids.includes(row.id)}
      disabled={ids.length>=60&&!ids.includes(row.id)} onCheckedChange={v=>toggle([row.id],v===true)}/>}
}

export function AssemblyTools({selection,rows,csrf}) {
  const [mode,open]=useState('')
  const {active,ids,set,toggle}=selection
  const page=rows.map(r=>r.id)
  const all=page.length>0&&page.every(id=>ids.includes(id))
  const n=ids.length
  if (!active) return <div className="ml-auto flex flex-wrap items-center gap-2">
    <Button asChild size="sm" variant="ghost"><a href={packing}>Листы сборки</a></Button>
    <Button type="button" size="sm" variant="outline" onClick={()=>set([])}><ListChecks/>Выбрать наряды</Button>
  </div>
  return <div className="flex w-full flex-wrap items-center gap-2">
    <Label className="mr-auto text-sm text-foreground">
      <Checkbox checked={all} disabled={!page.length||new Set([...ids,...page]).size>60}
        onCheckedChange={v=>toggle(page,v===true)}/>На странице · выбрано всего {n} из 60
    </Label>
    <Button type="button" size="sm" variant="ghost" onClick={()=>set(null)}>Отмена</Button>
    <Button type="button" size="sm" variant="outline" disabled={!n} onClick={()=>open('print')}><Printer/>Печать нарядов</Button>
    <Button type="button" size="sm" disabled={!n} onClick={()=>open('pack')}><PackageCheck/>Собрать к передаче</Button>
    <ActionHint label="Как печатать и собирать наряды?">
      Выбор сохраняется на других страницах журнала. Печать даёт рабочие копии без цен. При сборке проверьте готовность и места. Саму выдачу подтвердите отдельно.
    </ActionHint>
    {mode&&<BatchDialog mode={mode} ids={ids} csrf={csrf} close={()=>open('')}/>}
  </div>
}

function BatchDialog({mode,ids,csrf,close}) {
  const printing=mode==='print'
  const source=useQuery('journal-batch',{orders:ids.join(','),...(printing&&{papers:1})})
  const save=useMutation(csrf)
  return <Dialog open onOpenChange={v=>{if(!v&&!save.pending) close()}}>
    <DialogContent className="max-h-[92dvh] gap-0 overflow-y-auto p-0 sm:max-w-4xl">
      <DialogHeader className="border-b p-4 pr-9 sm:p-5 sm:pr-10">
        <DialogTitle>{printing?'Печать нарядов':'Сборка к передаче'}</DialogTitle>
        <DialogDescription>{printing?'Текущие технические задания без цен. Печать не выпускает новую редакцию.':
          'Одно изделие — одно место. Для доставки будет создана заявка по каждому наряду. Вручение подтверждается отдельно.'}</DialogDescription>
      </DialogHeader>
      <Result state={source}>{data=>printing?<PaperSelection rows={data.orders}/>:
        <PackingSelection key={data.version} source={data} save={save}
          reload={()=>{save.setError('');source.refresh()}}/>}</Result>
    </DialogContent>
  </Dialog>
}

function PaperSelection({rows}) {
  const [omit,hide]=useState([])
  const included=rows.filter(r=>r.paper&&!omit.includes(r.id))
  const sheets=included.map(r=><article key={r.id} className="min-w-0">
    <WorkOrderPaper title={'Технический наряд № '+r.number} snapshot={r.paper}/>
  </article>)
  return <div className="min-w-0">
    <div className="divide-y border-b bg-card px-4 sm:px-5">
      {rows.map(r=><Label key={r.id} className="break-words py-3 leading-normal">
        <Checkbox disabled={!r.paper} checked={!!r.paper&&!omit.includes(r.id)}
          onCheckedChange={v=>hide(v?omit.filter(x=>x!==r.id):[...omit,r.id])}/>
        {title(r)} · {r.clinic}{r.paper?' · изделий '+r.paper.items.length:r.status==='canceled'?' · отменён':' · ожидает приёмки'}
      </Label>)}
    </div>
    <div className="min-w-0 space-y-4 overflow-x-auto bg-muted/50 p-3 sm:p-5">{sheets}</div>
    <DialogFooter className="sticky bottom-0 gap-3 border-t bg-card p-4 sm:flex-wrap sm:items-center sm:px-5">
      <Button disabled={!sheets.length} onClick={()=>window.print()}><Printer/>Распечатать</Button>
      <span className={muted}>Нарядов {included.length} из {rows.length} · изделий {included.reduce((n,r)=>n+r.paper.items.length,0)}</span>
    </DialogFooter>
    {createPortal(<div aria-hidden="true" className="batch-paper">{sheets}</div>,document.body)}
  </div>
}

function Totals({orders,items}) {
  return <p className="text-sm font-semibold">Нарядов {orders} · изделий {items} · мест {items}</p>
}

function PackingSelection({source,save,reload}) {
  const rows=source.orders
  const [picked,select]=useState(()=>rows.flatMap(row=>row.items.filter(i=>!i.block).map(i=>i.id)))
  const [windows,change]=useState({})
  const [review,show]=useState(null)
  const [confirmed,check]=useState(false)
  const inOrder=row=>row.items.filter(i=>picked.includes(i.id))
  const chosen=rows.filter(r=>inOrder(r).length)
  function pick(row,item,enabled) {
    const ids=row.partial?[item.id]:row.items.map(i=>i.id)
    select(enabled?[...new Set([...picked,...ids])]:picked.filter(id=>!ids.includes(id)))
    save.setError('')
  }
  function windowFor(row) {
    return windows[row.id]||{visit_date:'',window_from:'',window_to:'',contact:row.contact}
  }
  function reviewSelection(event) {
    event.preventDefault()
    const input={orders:rows.map(r=>r.id),items:picked,version:source.version,
      windows:Object.fromEntries(chosen.filter(r=>r.mode==='delivery').map(r=>[r.id,windowFor(r)]))}
    save.send('journal-batch-review',input,data=>{show({input,data});event.target.closest('[role="dialog"]')?.scrollTo(0,0)})
  }
  const alert=<>{save.error&&<div className="w-full space-y-2">
    <Problem>{save.error}</Problem><Button type="button" variant="outline" onClick={reload}>Обновить список</Button>
  </div>}</>
  if (review) {
    const {input,data}=review
    return <div className="min-w-0 space-y-4 p-4 sm:p-5">
      <h3 className="font-semibold">Предпросмотр сборки</h3>
      <Totals orders={data.count} items={data.items}/>
      <div className="divide-y rounded-lg border bg-card">{data.rows.map(r=><section key={r.id} className="space-y-2 break-words p-4 text-sm">
        <h4 className="font-semibold">{title(r)} · {destination(r)}</h4>
        <p className={muted}>{r.window?'Доставка · '+date(r.window.visit_date)+' · '+r.window.window_from+'–'+r.window.window_to+
          ' · '+r.address+' · '+r.contact:'Самовывоз'}</p>
        {r.items.map(i=><p key={i.id}>{product(i)} · 1 место</p>)}
      </section>)}</div>
      {data.excluded.length>0&&<div className="space-y-1 break-words text-sm">
        <h4 className="font-semibold">Не войдут в сборку · {data.excluded.length}</h4>
        {data.excluded.map(i=><p key={i.id} className={muted}>№ {i.order} · {product(i)} · {i.reason}</p>)}
      </div>}
      <Label className="items-start leading-normal"><Checkbox checked={confirmed} onCheckedChange={v=>check(v===true)}/>
        Проверены состав, упаковка и назначение каждого места</Label>
      {alert}
      <DialogFooter className="sm:flex-wrap">
        <Button type="button" variant="outline" disabled={save.pending} onClick={()=>{check(false);save.setError('');show(null)}}>К выбору</Button>
        <Button disabled={!confirmed||save.pending} onClick={()=>save.send('journal-batch-create',
          {...input,preview_hash:data.preview_hash,checked:confirmed},r=>{window.location.hash=href(r.id)})}>Подтвердить сборку</Button>
      </DialogFooter>
    </div>
  }
  return <form className="min-w-0" onSubmit={reviewSelection}>
    <div className="divide-y bg-card">{rows.map(row=>{
      const visit=windowFor(row)
      const update=k=>event=>change({...windows,[row.id]:{...visit,[k]:event.target.value}})
      return <section key={row.id} aria-label={title(row)} className="space-y-3 break-words p-4 text-sm sm:p-5">
        <h3 className="font-semibold">{title(row)} · {destination(row)}</h3>
        <p className={muted}>{row.mode==='delivery'?'Доставка':row.mode==='self'?'Самовывоз':'Индивидуальная выдача'}
          {!row.partial&&' · Только полный комплект'}</p>
        {row.items.map(i=><div key={i.id} className="flex flex-wrap items-center justify-between gap-2">
          <Label className="min-w-0 leading-normal">
            <Checkbox disabled={!!i.block} checked={picked.includes(i.id)} onCheckedChange={v=>pick(row,i,!!v)}/>
            {product(i)}
          </Label>
          {i.block&&(i.list_id?<a className="table-link" href={href(i.list_id)}>Открыть лист сборки</a>:
            i.request_id?<a className="table-link" href={'#/logistics/'+i.request_id}>Открыть доставку</a>:<span className={muted}>{i.block}</span>)}
        </div>)}
        {row.mode==='delivery'&&inOrder(row).length>0&&<div className="grid min-w-0 grid-cols-2 gap-3 rounded-lg border bg-muted/40 p-3 sm:grid-cols-4">
          <p className="col-span-full">{row.address}</p>
          <Field label="Дата доставки" type="date" className="col-span-2" required min={source.today} value={visit.visit_date} onChange={update('visit_date')}/>
          <Field label="С" type="time" required value={visit.window_from} onChange={update('window_from')}/>
          <Field label="До" type="time" required value={visit.window_to} onChange={update('window_to')}/>
          <Field label={row.custom_point?'Контакт получателя':'Контакт в филиале'} className="col-span-full" readOnly={row.custom_point} required maxLength={200} value={visit.contact} onChange={update('contact')}/>
        </div>}
      </section>
    })}</div>
    <div className="sticky bottom-0 space-y-3 border-t bg-background p-4 sm:px-5">
      {alert}
      <DialogFooter className="gap-3 sm:flex-wrap sm:items-center">
        <Button type="submit" disabled={!picked.length||save.pending}>Проверить сборку</Button>
        <Totals orders={chosen.length} items={picked.length}/>
      </DialogFooter>
    </div>
  </form>
}

export function PickupChecks({items,verified,onChange}) {
  const [message,notify]=useState(null)
  if (!items.length) return null
  function read(code) {
    const place=items.find(i=>placeTag(i.pickup_place.id)===code)?.pickup_place
    if (!place) {
      onChange([])
      notify({error:'Этой бирки нет в выбранной выдаче. Сверьте места заново.'})
      return
    }
    const seen=verified.includes(place.id)
    if (!seen) onChange([...verified,place.id])
    notify({text:'Место '+place.position+(seen?' уже проверено':' проверено')})
  }
  return <div className="space-y-3 border-y py-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong className="text-sm">Сверьте места перед выдачей</strong>
      <div className="flex items-center gap-1">
        <ScanTag onRead={read} fallback="Сверить вручную"/>
        <ActionHint label="Как сверить место?">
          Отсканируйте QR на упаковке или сравните код с биркой и отметьте место вручную. Чужой QR сбросит отметки. Укажите получателя после сверки.
        </ActionHint>
      </div>
    </div>
    {message?.error&&<Problem>{message.error}</Problem>}
    {message?.text&&<p role="status" className="text-sm text-primary">{message.text}</p>}
    {items.map(i=>{
      const p=i.pickup_place
      return <div key={p.id} className="space-y-1 text-sm">
        <Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={verified.includes(p.id)}
          onCheckedChange={v=>{notify(null);onChange(v?[...verified,p.id]:verified.filter(x=>x!==p.id))}}/>
          Лист № {p.number} · место {p.position} · {product(i)}
        </Label>
        <a className="table-link break-all pl-6 font-mono text-xs" href={href(p.list)}>{placeTag(p.id)}</a>
      </div>
    })}
  </div>
}

const stages={pickup:'К самовывозу',delivery:'К отгрузке',handed:'Вручено',courier:'У курьера',incident:'Открыт инцидент',
  canceled:'Доставка отменена',obsolete:'Состав изменился',removed:'Разобрано',review:'Проверить в доставке'}

export function PackingPage({list,csrf}) {
  const [page,setPage]=useState(1)
  const result=useQuery('journal-packing',list?{id:list}:{page},30000)
  const [unpack,ask]=useState(null)
  const action=useMutation(csrf)
  return <Result state={result}>{data=>{
    if (!list) return <>
      <Heading title="Листы сборки" back="#/journal" description="Упаковка изделий к выдаче и доставке"/>
      <div className="panel divide-y">
        {!data.rows.length&&<p className="p-5 text-sm">В журнале выберите наряды и нажмите «Собрать к передаче».</p>}
        {data.rows.map(r=><a href={href(r.id)} key={r.id} className="block space-y-1 p-4 hover:bg-muted/50">
          <strong className="table-link">Лист № {r.number} · {date(r.created_at,true)}</strong>
          <p className={muted}>{r.author} · нарядов {r.orders} · мест {r.places}</p>
        </a>)}
        {(page>1||data.more)&&<div className="flex items-center justify-between gap-2 p-4">
          <Button variant="outline" disabled={page===1} onClick={()=>setPage(page-1)}>Назад</Button>
          <span>{page}</span><Button variant="outline" disabled={!data.more} onClick={()=>setPage(page+1)}>Далее</Button>
        </div>}
      </div>
    </>
    const marks=data.rows.filter(r=>['pickup','delivery'].includes(r.state)).map(r=>({
      code:placeTag(r.id),title:'Лист № '+data.number+' · место '+r.position,subtitle:title(r)+' · '+(r.request_id?'Доставка':'Самовывоз')
    }))
    return <>
      <Heading title={'Лист сборки № '+data.number} back={packing} description={data.author+' · '+date(data.created_at,true)}>
        <div className="no-print flex flex-wrap gap-2">
          <Button asChild size="sm" variant="outline"><a href="#/journal">К нарядам</a></Button>
          <PrintLabels labels={marks} title={'Бирки мест · '+marks.length}/>
          <Button size="sm" onClick={()=>window.print()}><Printer/>Печать листа</Button>
        </div>
      </Heading>
      <div className="panel divide-y">
        <div className="p-4"><Totals orders={new Set(data.rows.map(r=>r.order_id)).size} items={data.rows.length}/></div>
        {data.rows.map(r=><article className="flex flex-wrap items-center justify-between gap-3 break-words p-4 text-sm [break-inside:avoid]" key={r.id}>
          <div className="min-w-0 space-y-1">
            <strong>Место {r.position} · <a className="table-link" href={'#/journal/'+r.order_id}>{title(r)}</a></strong>
            <p>{destination(r)} · {product(r)}</p>
            {r.address&&<p className="text-muted-foreground">{r.address}</p>}
            <p className="break-all font-mono text-xs text-muted-foreground">{placeTag(r.id)}</p>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <span>{stages[r.state]}</span>
            {r.request_id&&<a className="table-link" href={'#/logistics/'+r.request_id}>
              Доставка · {date(r.visit_date)} · {r.window_from.slice(0,5)}–{r.window_to.slice(0,5)}
            </a>}
            {r.state==='pickup'&&<Button size="sm" className="no-print" variant="outline"
              onClick={()=>{action.setError('');ask(r)}}>Разобрать</Button>}
          </div>
        </article>)}
      </div>
      <Dialog open={!!unpack} onOpenChange={v=>{if(!v&&!action.pending) ask(null)}}>
        <DialogContent><DialogHeader><DialogTitle>Разобрать место {unpack?.position}?</DialogTitle>
          <DialogDescription>Подтвердите, что изделие остаётся в лаборатории. Старая бирка больше не подойдёт для выдачи.</DialogDescription>
        </DialogHeader>
        <Problem>{action.error}</Problem>
        <Button disabled={action.pending} onClick={()=>action.send('journal-unpack',{list,place:unpack.id,checked:true},()=>{ask(null);result.refresh()})}>
          Изделие в лаборатории, разобрать</Button></DialogContent>
      </Dialog>
    </>
  }}</Result>
}
