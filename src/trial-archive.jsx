import { useState } from 'react'
import { Archive, ChevronRight } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { useQuery } from './api'
import { Result, date, rub } from './ui'
import { ResumeOrder } from './resume-order'

const headings={item:'Изделия',operation:'Операции',fitting:'Примерки',package:'Места',
  handoff:'Передачи',document:'Документы'}
const sources={ztl12:'ЗТЛ 12',expert:'Expert Lab',manual:'Ручная ведомость'}

function ArchiveRows({ rows,onPick }) {
  return <div className="max-h-52 divide-y overflow-y-auto">
    {rows.map(order=><button type="button" className="flex w-full items-center justify-between gap-3 px-5 py-3 text-left text-sm hover:bg-muted"
      key={order.external_key} onClick={()=>onPick(order)}>
      <span className="min-w-0 break-words"><span className="font-semibold text-primary">№ {order.legacy_number} · {order.title}</span>
        <span className="ml-2 text-muted-foreground">{order.case_code}</span></span>
      <ChevronRight className="size-4 shrink-0" />
    </button>)}
  </div>
}

function ArchivePage({ batch,q,page,onPick,onUpdate }) {
  const result=useQuery('journal-archive-page',{batch,q,page})
  if(result.status===409) return <div role="status" className="px-5 py-3 text-sm">
    {result.error} <Button variant="link" size="sm" onClick={onUpdate}>Обновить поиск</Button>
  </div>
  return <Result state={result}>{data=><ArchiveRows rows={data.archive} onPick={onPick} />}</Result>
}

export function ArchiveMatches({ matches,query,total=matches.length,size=matches.length,csrf,onUpdate }) {
  const [picked,setPicked]=useState(null)
  const [page,setPage]=useState(1)
  const batch=matches[0].batch_number
  const pages=Math.ceil(total/size)
  function showLive(id) {
    setPicked(null)
    window.location.hash='#/journal/'+id
    onUpdate()
  }
  return <section aria-label="Совпадения в пробной копии" className="border-t bg-muted/30">
    <div className="flex flex-wrap items-center justify-between gap-2 px-5 pt-3 text-sm text-muted-foreground">
      <span className="flex items-center gap-2"><Archive className="size-4" />Пробная копия № {batch} · Найдено {total}</span>
      {pages>1&&<nav aria-label="Страницы архива" className="flex items-center gap-3">
        <Button size="sm" variant="outline" disabled={page===1} onClick={()=>setPage(page-1)}>Назад</Button>
        <span aria-live="polite">{page} из {pages}</span>
        <Button size="sm" variant="outline" disabled={page===pages} onClick={()=>setPage(page+1)}>Далее</Button>
      </nav>}
    </div>
    {page===1?<ArchiveRows rows={matches} onPick={setPicked}/>:
      <ArchivePage key={page} batch={batch} q={query} page={page} onPick={setPicked} onUpdate={onUpdate}/>}
    {picked&&<Sheet open onOpenChange={open=>{if(!open)setPicked(null)}}>
      <SheetContent className="w-full gap-0 overflow-y-auto sm:max-w-[610px]">
        <SheetHeader>
          <SheetTitle>Старый наряд № {picked.legacy_number}</SheetTitle>
          <SheetDescription>Пробная копия № {picked.batch_number} · Исходные данные защищены от изменений</SheetDescription>
        </SheetHeader>
        <ArchiveOrder order={picked} csrf={csrf} showLive={showLive} />
      </SheetContent>
    </Sheet>}
  </section>
}

function ArchiveOrder({ order,csrf,showLive }) {
  const record=useQuery('journal-archive',{batch:order.batch_number,key:order.external_key},30000)
  return <div className="px-5 pb-5 text-sm">
    <Result state={record}>{({order:r,source,as_of,clinic,rows,staff,detailed,files})=><>
      <div className="space-y-2 border-y py-4">
        <h3 className="font-semibold">{clinic} · {r.name}</h3>
        <p className="text-muted-foreground">{sources[source]} · {date(as_of)} · {r.case} · {r.key}</p>
        <p>Создан {date(r.created)} · Срок {date(r.due)}</p>
        <p>{r.closed?'Закрыт в цехе '+date(r.closed):'Закрытие в цехе не указано'}</p>
        <p>Цена работ <strong>{rub(r.price)}</strong></p>
        {r.charged!=null&&<div className="flex flex-wrap gap-x-4 gap-y-1">
          <span>Начислено {rub(r.charged)}</span><span>Оплачено {rub(r.paid)}</span>
          <span>Остаток {rub(r.charged-r.paid)}</span>
        </div>}
        {r.delivered&&<p>Последняя передача {date(r.delivered)}</p>}
        {r.paid_on&&<p>Последнее поступление {date(r.paid_on)}</p>}
      </div>
      <ResumeOrder card={record.data} csrf={csrf} showLive={showLive} />
      {!detailed&&<p className="mt-4 text-muted-foreground">В файле сохранены только итоги наряда. Состав и операции не загружены.</p>}
      {Object.entries(headings).map(([type,title])=>{
        const lines=rows.filter(v=>v.type===type)
        if (!lines.length) return null
        return <section key={type} className="space-y-3 border-b py-4" aria-label={title}>
          <h3 className="font-semibold">{title} · {lines.length}</h3>
          {lines.map(row=><div key={row.key} className="space-y-1 break-words">
            <div className="flex flex-wrap items-baseline justify-between gap-1">
              <span>{row.name}{row.number&&' № '+row.number}</span>
              {type==='item'&&<strong>{rub(row.price*row.quantity)}</strong>}
              {(type==='operation'||type==='fitting')&&<Badge variant="secondary">
                {row.closed?'Выполнено '+date(row.closed):'Открыто · до '+date(row.due)}</Badge>}
              {(type==='document'||type==='handoff')&&row.amount!=null&&<strong>{rub(row.amount)}</strong>}
            </div>
            <p className="text-muted-foreground">{[row.key,row.code,row.item_key&&'Изделие '+row.item_key,row.technician,
              row.created&&date(row.created),row.delivered&&date(row.delivered)].filter(Boolean).join(' · ')}</p>
            {type==='item'&&<p>{row.quantity} {row.unit} × {rub(row.price)}</p>}
            {row.holder&&<p>Держатель · {row.holder}</p>}
            {type==='operation'&&row.rate!=null&&<p>{row.quantity} {row.unit} × {rub(row.rate)}
              {row.amount!=null?' = '+rub(row.amount):' · без начисления'}</p>}
            {row.sheet_number&&<p>Ведомость № {row.sheet_number} от {date(row.included_on)}</p>}
            {type==='document'&&files?.filter(f=>f.document_key===row.key).map(f=>
              <a className="table-link" key={f.id} href={'/api.php?action=trial-pdf&id='+f.id}
                title={'SHA-256 · '+f.sha256}>Скачать PDF · {f.original_name}</a>)}
          </div>)}
        </section>
      })}
      {staff.length>0&&<section aria-label="Выработка по наряду" className="space-y-2 py-4">
        <h3 className="font-semibold">Выработка по наряду</h3>
        {staff.map(w=><p key={w.code}>{w.name} · {rub(w.work)} · в ведомостях {rub(w.booked)}</p>)}
      </section>}
    </>}</Result>
  </div>
}
