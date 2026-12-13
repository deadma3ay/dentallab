import { useState } from 'react'
import { ArrowLeft, ArrowRight, ClipboardCheck, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { useQuery } from './api'
import { Empty, Heading, Result, SearchBox, date } from './ui'
import { ReviewDetails } from './quality-review'

const product=row=>[row.name,row.teeth,row.shade].filter(Boolean).join(' · ')
const deadline=row=>row.due_on?'Срок '+date(row.due_on):'Без срока'

export function QualityQueue({csrf}) {
  const [query,search]=useState('')
  const [page,go]=useState(1)
  const [active,open]=useState(null)
  const [message,tell]=useState('')
  const queue=useQuery('quality-queue',{page,q:query.trim()})
  function refresh() {
    tell('')
    queue.refresh()
  }
  if(active) return <ReviewUnit key={active} id={active} csrf={csrf} onBack={notice=>{
    open(null)
    tell(notice)
    queue.refresh()
  }}/>
  return <>
    <Heading title="На проверке" description="Изделия с завершёнными операциями">
      <Button variant="outline" onClick={refresh}><RefreshCw/>Обновить</Button>
    </Heading>
    {message&&<p role="status" className="panel mb-4 p-4 text-sm">{message}</p>}
    <section className="panel overflow-hidden" aria-label="Очередь контроля">
      <div className="flex flex-wrap items-center justify-between gap-3 p-5">
        <h2 className="font-semibold">Контроль качества</h2>
        <div className="w-full sm:max-w-xs">
          <SearchBox label="Поиск изделий" placeholder="Наряд, код, изделие или зуб" maxLength={100} value={query}
            onChange={event=>{search(event.target.value);go(1);tell('')}}/>
        </div>
      </div>
      <Result state={queue}>{data=>!data.rows.length?<Empty icon={ClipboardCheck}
        title={query?'Ничего не найдено':'Нет изделий на проверке'}
        message={query?'Уточните запрос или очистите поиск.':'Здесь появятся изделия после завершения операций.'} />:<>
        <ul className="divide-y border-y">{data.rows.map(row=><li key={row.id}
          className="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
          <div className="min-w-0 flex-1 basis-64 space-y-1 break-words">
            <h3 className="font-semibold">{product(row)}</h3>
            <p className="text-sm text-muted-foreground">Наряд № {row.number}{row.case_code?' · '+row.case_code:''}
              {row.material?' · '+row.material:''}</p>
          </div>
          <div className="min-w-0 flex-1 basis-44 text-sm">
            <p>{row.priority==='urgent'&&<span className="font-semibold text-amber-800">Срочно · </span>}{deadline(row)}</p>
            <p className="text-muted-foreground">{row.repeat?'Повторный контроль':row.check_count?'Пунктов контроля · '+row.check_count:'Проверка изделия'}</p>
          </div>
          <Button type="button" variant="outline" onClick={()=>open(row.id)} aria-label={'Открыть · '+product(row)+' · № '+row.number}>
            Открыть<ArrowRight/></Button>
        </li>)}</ul>
        <div className="flex flex-wrap items-center justify-between gap-2 p-4 text-sm text-muted-foreground">
          <span>Показано {(data.page-1)*data.size+1}–{(data.page-1)*data.size+data.rows.length} из {data.total}</span>
          {data.total>data.size&&<div className="flex gap-2">
            <Button size="icon" variant="outline" disabled={data.page<=1} onClick={()=>go(data.page-1)} aria-label="Предыдущая страница"><ArrowLeft/></Button>
            <Button size="icon" variant="outline" disabled={data.page*data.size>=data.total} onClick={()=>go(data.page+1)} aria-label="Следующая страница"><ArrowRight/></Button>
          </div>}
        </div>
      </>}</Result>
    </section>
  </>
}

function ReviewUnit({id,csrf,onBack}) {
  const result=useQuery('quality-queue',{item:id})
  return <>
    <Button className="mb-4" variant="outline" onClick={()=>onBack('')}><ArrowLeft/>К очереди</Button>
    <Result state={result}>{item=>{
      const order={id:item.order_id,number:item.number,status:item.status,handover_mode:item.handover_mode,controller:true}
      return <section aria-label="Изделие на проверке" className="panel space-y-4 break-words p-5">
        <div>
          <p className="text-sm text-muted-foreground">Наряд № {item.number} · {deadline(item)}</p>
          <h1 className="mt-1 text-xl font-semibold">{product(item)}</h1>
          <p>{[item.material,item.quantity+' '+item.unit].filter(Boolean).join(' · ')}</p>
          {item.review_source.product.no_input_reason&&<p>Без исходника · {item.review_source.product.no_input_reason}</p>}
          {item.review_source.product.work_content&&<p>{item.review_source.product.work_content}</p>}
          {item.review_source.product.technical_note&&<p className="whitespace-pre-wrap break-words">{item.review_source.product.technical_note}</p>}
        </div>
        <ReviewDetails item={{...item,needs_check:true}} order={order} csrf={csrf}
          refresh={()=>onBack('Наряд № '+item.number+' · '+product(item)+'. Решение сохранено.')} />
      </section>
    }}</Result>
  </>
}
