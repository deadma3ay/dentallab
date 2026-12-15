import { useEffect, useId, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { PresetField } from './dental-presets'
import { FdiField, ToothGrid, readFdi } from './fdi'
import { HistorySummary, Choice, Field, Problem, date, fields } from './ui'

const labels={teeth:'Зубы FDI',shade:'Оттенок',material:'Материал',implant_system:'Система импланта'}
const states={waiting:'Ждём ответ врача',answered:'Ответ получен',withdrawn:'Запрос отозван',recorded:'Записано со слов врача'}
const caption='text-sm text-muted-foreground'

export function elapsed(value) {
  const minutes=Math.max(0,Math.floor((Date.now()-new Date(value).getTime())/60000))
  if (!minutes) return 'меньше минуты'
  if (minutes<60) return minutes+' мин'
  const hours=Math.floor(minutes/60)
  return hours<24?hours+' ч '+minutes%60+' мин':Math.floor(hours/24)+' дн. '+hours%24+' ч'
}

function Comment({ label, ...props }) {
  const id=useId()
  return <div className="field">
    <Label htmlFor={id}>{label}</Label>
    <Textarea maxLength={1000} id={id} {...props} />
  </div>
}

function Known({ row,items }) {
  const item=items?.find(i=>String(i.id)===row.item_id)
  if (!item) return null
  const summary=Object.keys(labels).filter(f=>!row.fields.includes(f)&&item[f]).map(f=>labels[f]+' — '+item[f])
  return summary.length?<p className="mb-1 break-words text-sm">{summary.join(' · ')}</p>:null
}

function Details({ rows, items, answers=[] }) {
  if (!rows.length) return null
  return <ul className="divide-y rounded-lg border bg-background px-3 text-sm">
    {rows.map((row,i)=><li className="break-words py-2" key={row.item_id}>
      <strong>№ {row.position} · {row.name}</strong>
      <Known row={row} items={items}/>
      <p className={caption}>{row.fields.map(field=>labels[field]+(answers[i]?.[field]?' — '+answers[i][field]:'')).join(' · ')}</p>
    </li>)}
  </ul>
}

function Question({ data }) {
  return <div className="space-y-2 break-words text-sm">
    <p className="font-semibold">{states[data.state]}{data.state==='waiting'&&' · '+elapsed(data.requested_at)}</p>
    <p className={caption}>{data.author} · {date(data.requested_at,true)} · {data.recipient_name}</p>
    <p className="whitespace-pre-line">{data.question}</p>
    <Details rows={data.required_fields} answers={data.answers}/>
    {data.comment&&<p className="whitespace-pre-line">{data.comment}</p>}
    {data.resolved_at&&<p className={caption}>{data.resolved_by} · {date(data.resolved_at,true)}</p>}
  </div>
}

function Retry({ mutation, refresh }) {
  if(!mutation.error) return null
  return <div className="space-y-2"><Problem>{mutation.error}</Problem>
    <Button type="button" variant="outline" onClick={refresh}>Обновить заявку</Button>
  </div>
}

function Parameter({field,row}) {
  const [text,setText]=useState(row.known_teeth||'')
  const name=field+'-'+row.item_id
  if (field==='shade'||field==='material') return <PresetField shade={field==='shade'} name={name} required/>
  if (field!=='teeth') return <Field name={name} label={labels[field]} maxLength={100} required/>
  const {values:teeth=[],error}=readFdi(text,row.kind)
  const toggle=n=>setText((teeth.includes(n)?teeth.filter(t=>t!==n):[...teeth,n]).join(' '))
  return <div className="space-y-2">
    <FdiField name={name} value={text} change={setText} error={error}/>
    <p className={caption}>{row.kind==='bridge'&&!row.known_teeth?'Для моста укажите минимум два номера.':
      'Нужно выбрать '+row.quantity+'.'} Выбрано {teeth.length}</p>
    <ToothGrid teeth={teeth} toggle={toggle} disabled={!!error}/>
  </div>
}

function Answers({ order, rows, csrf, refresh, request }) {
  const mutation=useMutation(csrf)
  const [verified,setVerified]=useState(false)
  const submit=event=>{
    event.preventDefault()
    const input=fields(event.currentTarget)
    const answers=rows.map(({item_id,fields})=>({item_id,...Object.fromEntries(
      fields.map(f=>{
        const value=input[f+'-'+item_id]
        return [f,f==='teeth'?readFdi(value).values?.join(' ')??value:value]
      }))}))
    if(request) mutation.send('order-clarification-answer',{id:order.id,request_id:request.id,answers,comment:input.comment},refresh)
    else mutation.send('order-clarification-record',{id:order.id,intake_version:(order.intake??order.inquiry).version,
      source:input.source,confirmed:verified,answers},refresh)
  }
  return <form className="space-y-3" onSubmit={submit}>
    {rows.map(row=><fieldset className="min-w-0 space-y-3 rounded-lg border bg-background p-3" key={row.item_id}>
      <legend className="max-w-full break-words px-1 text-sm font-medium">№ {row.position} · {row.name}</legend>
      <Known row={row} items={order.items}/>
      {row.fields.map(field=><Parameter key={field} field={field} row={row}/>)}
    </fieldset>)}
    {request?<Comment name="comment" label={rows.length?'Комментарий к ответу':'Ответ лаборатории'} required={!rows.length}/>:
      <><Field label="Кто и как передал ответ" name="source" placeholder="Например, врач по телефону" required maxLength={200}/>
        <Label className="flex items-start gap-2 leading-5"><Checkbox checked={verified} onCheckedChange={v=>setVerified(v===true)}/>
          Подтверждаю, что получил сведения от врача</Label></>}
    <Retry mutation={mutation} refresh={refresh}/>
    <Button type="submit" className="max-sm:min-h-11" disabled={mutation.pending||(!request&&!verified)}>
      {request?'Ответить лаборатории':'Сохранить сведения'}
    </Button>
  </form>
}

export function Ask({ order, csrf, refresh }) {
  const mutation=useMutation(csrf)
  const { missing,recipients,version }=order.intake??order.inquiry
  const [recipient,setRecipient]=useState(recipients.length===1?recipients[0].id:'')
  const options=recipients.map(r=>[r.id,r.name+(r.personal?' · врач':' · кабинет клиники')+
    (recipients.some(o=>o.id!==r.id&&o.name===r.name)?' · '+r.id.slice(0,6):'')])
  const submit=event=>{
    event.preventDefault()
    mutation.send('order-clarify',{id:order.id,intake_version:version,recipient_id:recipient,
      question:fields(event.currentTarget).question},refresh)
  }
  const subject=order.source==='digital'?'скан или файл':'слепок или модель'
  const question=missing.length?'Уточните, пожалуйста, параметры изделий по заказу № '+order.number+'.':
    order.scan_state==='replace'?'Загрузите, пожалуйста, исправленный скан в разделе «Файлы» заказа № '+order.number+'. Причина отклонения указана рядом с файлом.':
    ['review','verified'].includes(order.scan_state)?'':
    order.inquiry?'Подскажите, пожалуйста, когда сможете передать '+subject+' по заказу № '+order.number+'?':''
  return <div className="min-w-0 space-y-3">
    <Details rows={missing} items={order.items}/>
    {recipients.length?<form className="space-y-3" onSubmit={submit}>
      <Choice label="Получатель в Dental" value={recipient} onValueChange={setRecipient} options={options} placeholder="Выберите получателя"/>
      <Comment name="question" label="Вопрос врачу" required defaultValue={question}/>
      <Retry mutation={mutation} refresh={refresh}/>
      <Button type="submit" className="max-sm:min-h-11" disabled={mutation.pending||!recipient}>Отправить запрос</Button>
    </form>:<p className={caption}>У заявки нет доступного получателя в Dental. Свяжитесь с врачом через клинику.</p>}
    {missing.length>0&&<details>
      <summary className="cursor-pointer py-2 font-medium text-primary">Врач уже передал данные</summary>
      <Answers order={order} rows={missing} csrf={csrf} refresh={refresh}/>
    </details>}
  </div>
}

function AwaitAnswer({ id,requestId,refresh }) {
  // Only watch the selected pending request. Fetch the full card once, after
  // a state change. useQuery stops polling hidden tabs and aborts on unmount.
  const state=useQuery('journal-question-state',{id,watch:requestId},650)
  const handled=useRef(false)
  useEffect(()=>{
    if (!handled.current&&state.data&&state.data.request_id!==requestId) {
      handled.current=true
      refresh(state.data.answer)
    }
  },[state.data,requestId,refresh])
  return state.error?<p role="status" className={caption}>Не удалось проверить ответ. Обновите заявку.</p>:null
}

export function LatestAnswer({ question }) {
  return <section aria-label="Последнее уточнение" className="panel p-4" aria-live="polite">
    <Question data={question}/>
  </section>
}

export function IntakeQuestion({ order,csrf,refresh,onAnswer }) {
  const mutation=useMutation(csrf)
  const { question,pending,missing,recipients }=order.intake??order.inquiry
  if (pending) return <section aria-label="Запрос врачу" className="panel space-y-3 p-4 text-sm">
    <AwaitAnswer key={question.id} id={order.id} requestId={question.id} refresh={onAnswer}/>
    <Question data={question}/>
    <Button type="button" variant="outline" onClick={refresh}>Проверить ответ</Button>
    <details>
      <summary className="cursor-pointer font-medium text-primary">Отозвать запрос</summary>
      <form className="mt-3 space-y-3" onSubmit={event=>{
        event.preventDefault()
        mutation.send('order-clarification-withdraw',{id:order.id,request_id:question.id,
          reason:fields(event.currentTarget).reason},refresh)
      }}>
        <Field name="reason" label="Причина отзыва" required maxLength={500}/>
        <Retry mutation={mutation} refresh={refresh}/>
        <Button type="submit" disabled={mutation.pending} variant="outline">Подтвердить отзыв</Button>
      </form>
    </details>
  </section>
  return <>
    {question&&<LatestAnswer question={question}/>}
    {missing.length?<section aria-label="Уточнение данных" className="panel space-y-3 p-4 text-sm">
      <h3 className="font-semibold">Нужно уточнить до приёмки</h3>
      <Ask order={order} csrf={csrf} refresh={refresh}/>
    </section>:recipients.length>0&&<details className="text-sm">
      <summary className="cursor-pointer py-2 font-medium text-primary">Уточнить у врача</summary>
      <Ask order={order} csrf={csrf} refresh={refresh}/>
    </details>}
  </>
}

export function OrderQuestions({ order,csrf,refresh,office,ask }) {
  const history=order.clarifications||[]
  const current=history[0]
  const missing=order.inquiry?.missing
  if (!current&&!order.intake&&!missing?.length) return null
  return <div className="mx-4 mt-4 max-w-2xl space-y-3 sm:mx-5">
    {order.inquiry?.pending&&<IntakeQuestion order={order} csrf={csrf} refresh={refresh} onAnswer={refresh}/>}
    {order.inquiry&&!order.inquiry.pending&&current&&<LatestAnswer question={current}/>}
    {!!missing?.length&&!order.inquiry.pending&&<section aria-label="Уточнение данных" className="space-y-3">
      <h3 className="font-semibold">Нужно уточнить до приёмки</h3>
      <Details rows={missing} items={order.items}/>
      <Button size="sm" onClick={ask}>Уточнить у врача</Button>
    </section>}
    {office&&order.intake&&<Button asChild size="sm" variant="outline">
      <a href={'#/journal/'+order.id}>{order.intake.pending?'Открыть запрос в журнале':
        order.intake.missing.length?'Уточнить данные в журнале':'Открыть заявку в журнале'}</a>
    </Button>}
    {!office&&current?.state==='waiting'&&<section aria-label="Ответ лаборатории" key={current.id} className="space-y-3">
      <p className="font-semibold">Лаборатория просит уточнить данные</p>
      <p className={caption}>{current.author} · {date(current.requested_at,true)}</p>
      <p className="whitespace-pre-line break-words text-sm">{current.question}</p>
      {order.source==='digital'&&<p className={caption}>Скан можно загрузить на вкладке «Файлы». Ответ и загрузка сохраняются отдельно.</p>}
      <Answers order={order} rows={current.required_fields} csrf={csrf} refresh={refresh} request={current}/>
    </section>}
    {!office&&current?.state==='answered'&&<p className="text-sm" role="status">Ответ отправлен в лабораторию</p>}
    {current&&<details className="text-sm">
      <HistorySummary count={history.length}>История уточнений</HistorySummary>
      <div className="divide-y">{history.map(q=><div className="py-3" key={q.id}><Question data={q}/></div>)}</div>
    </details>}
  </div>
}
