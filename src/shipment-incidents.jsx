import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useMutation } from './api'
import { Choice, Field, Problem, date } from './ui'

const kinds={lost:'Утрата',damaged:'Повреждение'}
const label=item=>'Место '+item.number+' · '+item.id.slice(0,8).toUpperCase()

export function ReportIncident({items,disabled,send,error}) {
  const [selected,setSelected]=useState('')
  const [kind,setKind]=useState('')
  const [note,setNote]=useState('')
  const options=items.filter(s=>s.state==='courier'&&!s.incident&&!s.waiting)
  if (!options.length) return null
  const place=options.find(s=>s.id+':'+s.custody_revision===selected)
  return <details className="rounded-lg border p-3 text-sm">
    <summary className="cursor-pointer font-medium">Сообщить об утрате или повреждении</summary>
    <form className="mt-3 grid min-w-0 max-w-lg gap-3" onSubmit={event=>{
      event.preventDefault()
      if (place&&note.trim()&&kind) send({shipment_ids:[place.id],custody_revision:place.custody_revision,
        incident_kind:kind,note:note.trim()},()=>{setNote('');setKind('');setSelected('')})
    }}>
      <Choice label="Место в пути" value={place?selected:''} onValueChange={setSelected}
        options={options.map(item=>[item.id+':'+item.custody_revision,label(item)])} />
      <Choice label="Что случилось" value={kind} onValueChange={setKind} options={Object.entries(kinds)} />
      <Field label="Обстоятельства" value={note} onChange={event=>setNote(event.target.value)} maxLength={500} required />
      <p className="text-muted-foreground">До решения владельца передача этого места будет заблокирована. Без связи позвоните в лабораторию.</p>
      <Problem>{error}</Problem>
      <Button className="w-fit" size="sm" disabled={disabled||!place||!kind||!note.trim()}>Сообщить об инциденте</Button>
    </form>
  </details>
}

function Resolve({row,item,csrf,refresh}) {
  const save=useMutation(csrf)
  const [resolution,setResolution]=useState('')
  const [confirmed,setConfirmed]=useState(false)
  const [decision,setDecision]=useState('')
  const canReturn=row.kind==='pickup'?!row.fitting_id&&['on_way','picked_up','failed','scheduled'].includes(row.status):
    ['failed','canceled','scheduled'].includes(row.status)||(row.status==='on_way'&&row.order_status==='canceled')
  return <details className="mt-2 text-sm"><summary className="cursor-pointer font-medium">Разобрать инцидент</summary>
    <form className="mt-3 grid max-w-lg gap-3" onSubmit={event=>{
      event.preventDefault()
      save.send('shipment-incident-close',{id:row.id,incident_id:item.id,resolution,confirmed,decision},refresh)
    }}>
      <Choice label="Решение" value={decision} onValueChange={value=>{setDecision(value);setConfirmed(false)}}
        options={[['resume','Продолжить с тем же курьером'],...(canReturn?[['return','Принять в лаборатории']]:[])]} />
      {!canReturn&&row.kind!=='pickup'&&row.status==='on_way'&&
        <p>Для возврата сначала отметьте неудачную попытку вручения в заявке.</p>}
      <Field label="Результат проверки" value={resolution} onChange={e=>setResolution(e.target.value)} maxLength={500} required />
      {decision&&<Label className="flex items-start gap-2 whitespace-normal">
        <Checkbox checked={confirmed} onCheckedChange={v=>setConfirmed(v===true)} />
        {decision==='resume'?'Место у указанного курьера. Содержимое проверено, передача разрешена.':
          'Место фактически принято лабораторией. Пригодность проверяется отдельно.'}
      </Label>}
      <Problem>{save.error}</Problem>
      <Button size="sm" className="w-fit" disabled={!confirmed||!resolution.trim()||save.pending}>Закрыть инцидент</Button>
    </form>
  </details>
}

export function ShipmentIncidents({row,user,csrf,refresh}) {
  const save=useMutation(csrf)
  if (!row.incidents) return null
  return <>
    {row.incidents.map(item=><section key={item.id} className="break-words rounded-lg border p-3 text-sm">
      <strong className={item.closed_at?'':'text-amber-800'}>{kinds[item.kind]} · {label({id:item.shipment_id,number:item.number})}
        {' · '}{item.closed_at?'Закрыто':'Передача остановлена'}</strong>
      <p>Последний держатель · {item.holder_name}</p>
      <p>{item.reason}</p>
      <p className="text-muted-foreground">{date(item.reported_at,true)} · {item.author}</p>
      {item.closed_at?<><p>{item.decision==='return'?'Принято в лаборатории':'Передача разрешена'} · {item.resolution}</p>
        <p className="text-muted-foreground">{date(item.closed_at,true)} · {item.reviewer}</p></>:
        user.role==='owner'&&<Resolve row={row} item={item} csrf={csrf} refresh={refresh} />}
    </section>)}
    <ReportIncident items={row.shipments} disabled={save.pending} error={save.error}
      send={(body,clear)=>save.send('shipment-incident',{id:row.id,...body},()=>{clear();refresh()})} />
  </>
}
