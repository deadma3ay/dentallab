import { useEffect, useState } from 'react'
import { Download, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useQuery, useMutation } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, SearchBox, date, docLabels, fields, rub, statusLabels } from './ui'
import { IssueWorkOrder } from './work-order'
import { IssueDocuments } from './document-preview'
import { NewJournalOrder, priceSources } from './journal-form'

const filters=[['open','В работе'],['today','Сегодня'],['attention','Нужно действие'],['debt','С долгом'],['all','Все']]
const link=id=>'#/journal/'+id
const description=row=>[row.works||row.title,row.teeth,row.shades].filter(Boolean).join(' · ')
const muted='block text-sm text-muted-foreground'

export function Journal({id,user,csrf,draft}) {
  const owner=user.role==='owner'
  if (id==='new') return <NewJournalOrder owner={owner} csrf={csrf} draft={draft} />
  return <Registry id={id} owner={owner} csrf={csrf} storage={'journal:'+user.lab_id+':'+user.id+':'+user.role} />
}

function Registry({id,owner,csrf,storage}) {
  const options=filters.filter(([key])=>owner||key!=='debt')
  const [filter,setFilter]=useState(()=>options.find(([key])=>sessionStorage.getItem(storage)===key)?.[0]||'open')
  const [term,setTerm]=useState(()=>sessionStorage.getItem(storage+'-term')||'')
  const [query,setQuery]=useState(term)
  const [page,setPage]=useState(()=>Number(sessionStorage.getItem(storage+'-page'))||1)
  useEffect(()=>{
    const timer=setTimeout(()=>setQuery(term.trim()),200)
    return ()=>clearTimeout(timer)
  },[term])
  useEffect(()=>{
    sessionStorage.setItem(storage,filter)
    sessionStorage.setItem(storage+'-term',term)
    sessionStorage.setItem(storage+'-page',String(page))
  },[filter,page,term,storage])
  const reg=useQuery('journal',{filter,page,q:query},30000)
  useEffect(()=>{
    if (reg.data&&page>1&&reg.data.count<=(page-1)*30) setPage(Math.max(1,Math.ceil(reg.data.count/30)))
  },[reg.data,page])
  return <>
    <Heading title="Наряды" description="Работы лаборатории и выдача изделий">
      <Button variant="outline" asChild><a href="#/logistics">Заборы и доставка</a></Button>
      <Button asChild><a href="#/journal/new"><Plus />Новый наряд</a></Button>
    </Heading>
    <section className="panel" aria-label="Журнал нарядов">
      <div className="registry-toolbar">
        <Tabs className="min-w-0 overflow-x-auto" value={filter} onValueChange={value=>{setFilter(value);setPage(1)}}>
          <TabsList className="line-tabs !max-w-none" aria-label="Фильтр нарядов">
            {options.map(([value,label])=><TabsTrigger key={value} value={value}>{label}</TabsTrigger>)}
          </TabsList>
        </Tabs>
        <div className="registry-tools">
          <SearchBox label="Найти наряд" value={term} placeholder="Номер, клиника, врач, FDI"
            onChange={event=>{setTerm(event.target.value);setPage(1)}} />
        </div>
      </div>
      <Result state={reg}>{data=><>
        <div className="registry-results" aria-live="polite">
          <span>Найдено {data.count}</span>
          {owner&&<span>Долг {rub(data.debt)}</span>}
          {term&&filter!=='all'&&<Button variant="link" size="sm" onClick={()=>{setFilter('all');setPage(1)}}>Искать во всём архиве</Button>}
          {(filter!=='open'||term)&&<Button size="sm" variant="ghost" onClick={()=>{setPage(1);setFilter('open');setTerm('')}}>Сбросить</Button>}
        </div>
        {data.rows.length?<JournalList rows={data.rows} />:<Empty title="Нарядов по этим условиям нет" />}
        {data.count>30&&<div className="flex items-center justify-between border-t p-3">
          <Button size="sm" variant="outline" disabled={page<=1} onClick={()=>setPage(page-1)}>Назад</Button>
          <span>{page} из {Math.ceil(data.count/30)}</span>
          <Button size="sm" variant="outline" disabled={page*30>=data.count} onClick={()=>setPage(page+1)}>Далее</Button>
        </div>}
      </>}</Result>
    </section>
    {id&&<Sheet open onOpenChange={open=>{if(!open)window.location.hash='#/'}}>
      <SheetContent className="w-full gap-0 overflow-y-auto sm:max-w-[610px]">
        <CardBody key={id} id={id} csrf={csrf} owner={owner} onUpdate={reg.refresh} />
      </SheetContent>
    </Sheet>}
  </>
}

function Amount({row}) {
  return <><strong className="fin-value">{rub(row.total)}</strong>
    {row.balance>0?<span className={muted}>Долг {rub(row.balance)}</span>:
      row.balance<0?<span className={muted}>Переплата {rub(-row.balance)}</span>:
      row.charged?<span className={muted}>Оплачено</span>:
      row.handover_mode&&!row.handed_on&&row.active?<span className={muted}>Ещё не сдан</span>:null}</>
}

function Stage({row}) {
  const label=row.handed_on?'Сдан':row.missing_source?(row.source==='physical'?'Нет слепка':'Нужен исходник'):
    row.shortage?'Дефицит материала':statusLabels[row.status]
  return <>{label}<span className={muted}>{row.handover_mode&&row.status==='ready'?'Самовывоз':row.responsible}</span></>
}

function JournalList({rows}) {
  return <>
    <div className="hidden lg:block">
      <Table aria-label="Наряды">
        <TableHeader><TableRow>{['Наряд и врач','Работа','Срок','Состояние','Сумма','Следующий шаг'].map(title=>
          <TableHead key={title}>{title}</TableHead>)}</TableRow></TableHeader>
        <TableBody>{rows.map(row=><TableRow key={row.id}>
          <TableCell className="max-w-60 whitespace-normal"><a className="table-link" href={link(row.id)}>№ {row.number} · {row.clinic}</a>
            <span className={muted}>{row.doctor}</span></TableCell>
          <TableCell className="max-w-56 whitespace-normal">{description(row)}</TableCell>
          <TableCell className={row.active&&row.due_on<row.today?'text-destructive':''}>{date(row.due_on)}</TableCell>
          <TableCell><Stage row={row} /></TableCell>
          <TableCell><Amount row={row} /></TableCell>
          <TableCell><Button asChild variant="outline" size="sm"><a href={link(row.id)}>{row.next_action}</a></Button></TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </div>
    <ul className="divide-y border-t lg:hidden">{rows.map(row=><li key={row.id}>
      <a href={link(row.id)} className="block space-y-2 break-words p-4 text-sm">
        <strong>№ {row.number} · {row.clinic} · {row.doctor}</strong>
        <p>{description(row)}</p>
        <div className="flex flex-wrap justify-between gap-2"><div><Stage row={row} /></div><span>{date(row.due_on)}</span></div>
        <div className="flex flex-wrap items-center justify-between gap-2"><div><Amount row={row} /></div>
          <span className="font-semibold text-primary">{row.next_action} →</span></div>
      </a>
    </li>)}</ul>
  </>
}

function CardBody({id,csrf,owner,onUpdate}) {
  const card=useQuery('journal',{id})
  const row=card.data
  return <>
    <SheetHeader className="border-b bg-card p-5">
      <SheetTitle className="pr-8 text-xl">{row?'Наряд № '+row.number:'Наряд'}</SheetTitle>
      <SheetDescription>{row?[row.clinic,row.branch,row.doctor].filter(Boolean).join(' · '):'Сведения о работе'}</SheetDescription>
    </SheetHeader>
    <Result state={card}>{order=><div className="space-y-4 p-4 sm:p-5">
      <div className="flex flex-wrap justify-between gap-3">
        <div><Stage row={order} /></div><div className="text-right"><Amount row={order} /></div>
      </div>
      <p className={muted}>{order.case_code} · Срок {date(order.due_on)}{order.handover_mode?' · Самовывоз':''}</p>
      <div className="panel divide-y">{order.items.map(item=><div key={item.id} className="p-3 text-sm">
        <strong>{[item.name,item.teeth,item.shade].filter(Boolean).join(' · ')}</strong>
        {item.technical_note&&<div className="break-words">{item.technical_note}</div>}
        <span className={muted}>{item.quantity} × {rub(item.unit_price)} · {priceSources[item.price_source]||'Цена наряда'}</span>
      </div>)}</div>
      {order.handed_on&&<p>Получатель {order.recipient} · {date(order.handed_on)}</p>}
      <NextAction row={order} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} />
      <div className="flex flex-wrap gap-2">
        <Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=work'}>Все сведения</a></Button>
        <Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=files'}>Файлы</a></Button>
        <Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=chat'}>Переписка</a></Button>
        {owner&&<Button asChild variant="outline" size="sm"><a href={'#/finance/reconciliation?'+new URLSearchParams({
          clinic:order.clinic_id,from:order.handed_on||order.today.slice(0,7)+'-01',to:order.today})}>Сверка</a></Button>}
      </div>
      <div className="space-y-3 border-t pt-4">
        <h3 className="font-semibold">Документы</h3>
        {order.documents.map(doc=><div key={doc.id} className="flex flex-wrap items-center justify-between gap-2">
          <a className="table-link" href={'#/documents/'+doc.id}>{docLabels[doc.kind]} № {doc.number}</a>
          <Button size="sm" variant="outline" asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />PDF</a></Button>
        </div>)}
        {!['new','waiting','canceled'].includes(order.status)&&!order.documents.some(d=>d.kind==='work_order')&&
          <IssueWorkOrder orderId={id} csrf={csrf} from={link(id)} />}
        {order.handed_on&&!order.documents.some(d=>d.kind==='act')&&
          <IssueDocuments orderId={id} csrf={csrf} initialKind="act" from={link(id)} />}
      </div>
    </div>}</Result>
  </>
}

function NextAction({row,csrf,refresh}) {
  const action=useMutation(csrf)
  const [checked,setChecked]=useState(false)
  const id=row.id
  if (row.command==='assign') return <Assign id={id} action={action} refresh={refresh} />
  if (row.command==='files') return <Button asChild><a href={'#/orders/'+id+'?tab=files'}>{row.next_action}</a></Button>
  if (row.command==='open') return <div className="flex flex-wrap gap-2">
    {row.active&&<Button asChild><a href={'#/orders/'+id+'?tab='+(row.source==='physical'&&row.missing_source?'logistics':'work')}>{row.next_action}</a></Button>}
    <Button variant="outline" onClick={refresh}>Обновить</Button>
  </div>
  const submit=event=>{
    event.preventDefault()
    const input=fields(event.currentTarget)
    const [name,body]={
      source:['production-source',{order_id:id,reference:input.reference}],
      quality:['production-quality',{order_id:id,checked}],
      handoff:['journal-handoff',{id,item_ids:row.items.map(i=>i.id),recipient:input.recipient,handed_on:input.handed_on}],
      payment:['journal-payment',{id,reference:input.reference,amount:input.amount,received_on:input.received_on}],
    }[row.command]
    action.send(name,body,refresh)
  }
  const confirm={quality:'Качество всех изделий проверено',handoff:'Все перечисленные изделия переданы получателю',
    source:'Исходник проверен и подходит для работы',payment:'Деньги поступили'}[row.command]
  return <form className="panel space-y-3 p-4" onSubmit={submit}>
    {row.command==='source'&&<Field name="reference" required maxLength={240} label="Ссылка или номер проверенного исходника" />}
    {row.command==='handoff'&&<>
      <Field name="recipient" required label="Получатель" maxLength={140} />
      <Field name="handed_on" type="date" label="Дата сдачи" defaultValue={row.today} max={row.today} required />
    </>}
    {row.command==='payment'&&<>
      <Field name="amount" required label="Сумма оплаты, ₽" inputMode="decimal" defaultValue={row.balance/100} />
      <Field name="reference" required label="Номер платежа" maxLength={100} />
      <Field name="received_on" type="date" label="Дата оплаты" defaultValue={row.today} min={row.handed_on} max={row.today} required />
    </>}
    <Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={checked} onCheckedChange={v=>setChecked(v===true)} />{confirm}</Label>
    <Problem>{action.error}</Problem>
    <Button type="submit" disabled={action.pending||!checked}>{row.command==='payment'?'Записать оплату':row.next_action}</Button>
  </form>
}

function Assign({id,action,refresh}) {
  const staff=useQuery('technicians')
  const tasks=useQuery('production-queue',{order:id})
  const [person,setPerson]=useState('')
  return <Result state={staff}>{people=><Result state={tasks}>{list=>{
    const free=list.filter(task=>!task.technician_id&&!task.started_at)
    if (!people.length) return <Button asChild><a href="#/technicians">Пригласить техника</a></Button>
    return <div className="space-y-3">
      <Choice label="Техник для свободных заданий" value={person} onValueChange={setPerson} options={people.map(p=>[p.id,p.name])} />
      <Problem>{action.error}</Problem>
      <Button disabled={!person||action.pending||!free.length} onClick={async()=>{
        for (const task of free) {
          if (!await action.send('production-assign',{id:task.id,order_id:id,technician_id:person})) {tasks.refresh();return}
        }
        refresh()
      }}>Назначить техника · {free.length}</Button>
    </div>
  }}</Result>}</Result>
}
