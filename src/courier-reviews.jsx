import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { useQuery, useMutation } from './api'
import { Field, Problem, date } from './ui'

const stepLabel={depart:'Выезд',arrive:'Прибытие',collect:'Забор',deliver:'Вручение',delay:'Задержка',problem:'Проблема на точке',incident:'Инцидент с местом'}
const statusLabel={new:'Новый',scheduled:'Запланирован',on_way:'В пути',picked_up:'Ждёт приёмки',
  completed:'Завершён',failed:'Проблема',canceled:'Отменён'}

export function CourierReviews({csrf}) {
  const [closed,setClosed]=useState(false)
  const list=useQuery('courier-reviews',{closed:closed?'1':'0'})
  const rows=list.data??[]
  return <section className="panel mb-4 px-4 py-3 text-sm no-print" aria-label="Сверка отметок">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-semibold">{closed?'Последние решения по отметкам':'На разборе у владельца'}{list.data&&' · '+rows.length}</h2>
      <div className="flex gap-2">
        <Button size="sm" variant="outline" onClick={list.refresh}>Обновить</Button>
        <Button size="sm" variant="ghost" onClick={()=>setClosed(!closed)}>{closed?'К открытым':'История решений'}</Button>
      </div>
    </div>
    <Problem>{list.error}</Problem>
    {rows.map(row=><Review key={row.courier_id+row.request_key} row={row} csrf={csrf} refresh={list.refresh}/>)}
  </section>
}

function Review({row,csrf,refresh}) {
  const save=useMutation(csrf)
  const info=row.details
  return <details className="mt-3 border-t pt-3">
    <summary className="cursor-pointer font-medium">{date(row.visit_date)} · {row.clinic} · {stepLabel[row.step]} · {row.courier}</summary>
    <div className="mt-3 space-y-3">
      <p className="text-amber-800">{row.conflict} Изменения по этой отметке не применены.</p>
      <p>Маршрут № {row.revision} · отметка на устройстве {date(row.marked_at,true)} · получена {date(row.received_at,true)}</p>
      {info.recipient&&<p>Получатель · {info.recipient}</p>}
      {info.incident_kind&&<p>{info.incident_kind==='lost'?'Утрата':'Повреждение'}</p>}
      {info.note&&<p className="break-words">{info.note}</p>}
      {info.minutes&&<p>Задержка · {info.minutes} мин</p>}
      {info.shipment_ids?.length>0&&<p>Места · {info.shipment_ids.map(x=>x.slice(0,8).toUpperCase()).join(', ')}</p>}
      <p><a className="table-link" href={'#/logistics/'+row.visit_id}>Сверить с визитом</a> · {date(row.current_date_label)} · {statusLabel[row.status]} · {row.assigned||'Курьер не назначен'}</p>
      {row.closed_at?<p>{date(row.closed_at,true)} · {row.reviewer} · {row.resolution}</p>:
        <form className="max-w-2xl space-y-2" onSubmit={event=>{
          event.preventDefault()
          save.send('courier-review-close',{courier_id:row.courier_id,request_key:row.request_key,
            resolution:new FormData(event.currentTarget).get('resolution')},refresh)
        }}>
          <p>Сначала проверьте передачу с курьером и оформите необходимые действия в визите. Закрытие разбора сохранит только решение.</p>
          <Field label="Результат сверки" name="resolution" maxLength={500} required />
          <Problem>{save.error}</Problem>
          <Button size="sm" disabled={save.pending}>Закрыть разбор</Button>
        </form>}
    </div>
  </details>
}
