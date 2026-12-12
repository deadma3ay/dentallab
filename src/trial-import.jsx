import { useState } from 'react'
import { Download, FileUp, RotateCcw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Choice, Field, Heading, Problem, Result, date, rub } from './ui'
import { api, useMutation, useQuery } from './api'

const sources={ztl12:'ЗТЛ 12',expert:'Expert Lab',manual:'Ручная ведомость'}
const decisions={create:'Создать',link:'Связать',skip:'Пропустить',review:'Разобрать'}
const cash=['unassigned','control','price','charged','paid']
const show=(key,value)=>value==null||value===''?'—':cash.includes(key)?rub(value):
  key==='type'?({clinic:'Клиника',order:'Наряд'}[value]||value):value

function Sample({ format, onError }) {
  async function download() {
    try {
      const result=await api('trial-import',{template:format})
      const content=Uint8Array.from(atob(result.file),ch=>ch.charCodeAt(0))
      const a=document.createElement('a')
      a.href=URL.createObjectURL(new Blob([content],{type:format==='csv'?'text/csv':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}))
      a.download='Dental-trial.'+format
      a.click()
      setTimeout(()=>URL.revokeObjectURL(a.href),5000)
    } catch (e) { onError(e.message) }
  }
  return <Button variant="outline" type="button" onClick={download}><Download />Шаблон {format.toUpperCase()}</Button>
}

function RevertCopy({ number,action,onSave }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button variant="outline"><RotateCcw />Откатить копию</Button></DialogTrigger>
    <DialogContent><DialogHeader>
      <DialogTitle>Откатить пакет № {number}</DialogTitle>
      <DialogDescription>Пробная копия станет неактивной. Отчёт и решения останутся в истории. Можно будет проверить новый пакет. Рабочие данные сохранятся.</DialogDescription>
    </DialogHeader>
    <Problem>{action.error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button variant="outline">Назад</Button></DialogClose>
      <Button disabled={action.pending} onClick={()=>action.send('trial-rollback',{number},()=>{setOpen(false);onSave()})}>Подтвердить откат</Button>
    </DialogFooter></DialogContent>
  </Dialog>
}

function Report({ plan,meta,links,onLink,disabled }) {
  const [q,setQ]=useState('')
  const [filter,setFilter]=useState('all')
  const labels={...meta.columns,clinic_id:'Клиника Dental'}
  const visible=plan.rows.filter(row=>(filter==='all'||filter===row.decision)&&
    Object.values(row.values||row.input).join(' ').toLowerCase().includes(q.trim().toLowerCase()))
  const clinics=[['none','Отдельная запись в копии'],...meta.clinics.map(c=>[c.id,c.name+(c.inn?' · '+c.inn:'')+' · '+c.id.slice(0,8)])]
  return <div className="space-y-4">
    <div className="flex flex-wrap gap-2">
      {Object.entries({all:'Все',...decisions}).map(([key,title])=><Button type="button" key={key} variant={filter===key?'default':'secondary'}
        aria-pressed={filter===key} onClick={()=>setFilter(key)}>{title} · {key==='all'?plan.rows.length:plan.counts[key]}</Button>)}
    </div>
    <div className="flex flex-wrap items-end justify-between gap-3">
      <Field className="w-full sm:max-w-sm" label="Поиск по старому номеру, коду или названию" type="search" value={q} onChange={e=>setQ(e.target.value)} />
      {plan.counts.review===0&&<div className="text-sm">Сальдо на {date(plan.as_of)} · <strong>{rub(plan.balance)}</strong></div>}
    </div>
    {plan.counts.review>0&&<Problem>Есть расхождения. Исправьте строки в исходном файле и повторите проверку.</Problem>}
    {onLink&&plan.counts.skip===plan.rows.length&&<p role="status">Новых записей нет. Все строки совпали с пакетом № {plan.number}.</p>}
    <div className="overflow-hidden rounded-lg border">
      <Table className="trial-rows" aria-label="Строки импорта"><TableHeader><TableRow>
        <TableHead>Строка</TableHead><TableHead>Клиника или наряд</TableHead><TableHead>Решение</TableHead>
        <TableHead className="text-right">Остаток</TableHead>
      </TableRow></TableHeader><TableBody>
        {visible.map((row,i)=>{
          const r=row.values||row.input
          const link='clinic:'+r.key
          const clinic=row.values?.type==='clinic'
          const balance=clinic?row.balance:row.values?r.charged-r.paid:null
          return <TableRow key={row.line??'missing-'+i}>
            <TableCell>{row.line||'—'}</TableCell>
            <TableCell className="min-w-52 max-w-sm whitespace-normal break-words">
              <strong>{r.number&&'№ '+r.number+' · '}{r.name}</strong>
              <p className="text-xs text-muted-foreground">{r.key}{r.payer&&' · '+r.payer}</p>
              <details className="mt-2 text-sm"><summary className="cursor-pointer text-primary">Поля строки</summary>
                {Object.entries(r).filter(([,v])=>v!==''&&v!=null).map(([k,v])=><p key={k}>{labels[k]} · {row.values?show(k,v):v}</p>)}
              </details>
            </TableCell>
            <TableCell className="min-w-52 max-w-sm whitespace-normal break-words">
              <Badge variant={row.decision==='review'?'destructive':'secondary'}>{decisions[row.decision]}</Badge>
              {row.reason&&<p className="mt-1 text-sm">{row.reason}</p>}
              {Object.entries(row.diff).map(([k,[a,b]])=><p key={k}>{labels[k]} · {show(k,a)} → {show(k,b)}</p>)}
              {onLink&&clinic&&row.line&&<Choice className="mt-2" label={'Связь с Dental для '+r.key} options={clinics} disabled={disabled}
                value={(links[link]??r.clinic_id)||'none'} onValueChange={v=>onLink(link,v==='none'?'':v)} />}
            </TableCell>
            <TableCell className="text-right">{balance!=null?rub(balance):'—'}
              {clinic&&<p className="text-xs text-muted-foreground">Без привязки · {rub(r.unassigned)}</p>}</TableCell>
          </TableRow>
        })}
      </TableBody></Table>
      {!visible.length&&<p className="p-5 text-sm text-muted-foreground">Нет подходящих строк</p>}
    </div>
  </div>
}

function TrialEditor({ meta,csrf,onSave }) {
  const action=useMutation(csrf)
  const [form,setForm]=useState({source:'ztl12',organization:'',as_of:'',links:{}})
  const [sheet,setSheet]=useState(null)
  const [plan,setPlan]=useState(null)
  const [reading,setReading]=useState(false)
  const busy=reading||action.pending
  function update(patch) {
    setPlan(null)
    action.setError('')
    setForm({...form,links:{},...patch})
  }
  async function selectFile(e) {
    const file=e.target.files?.[0]
    setSheet(null)
    update({links:{},file:null})
    if (!file) return
    const format=file.name.split('.').pop().toLowerCase()
    if (!['csv','xlsx'].includes(format)||file.size>1048576) return action.setError('Выберите CSV или XLSX до 1 МБ.')
    setReading(true)
    try {
      const bytes=new Uint8Array(await file.arrayBuffer())
      let binary=''
      for (let i=0;i<bytes.length;i+=8192) binary+=String.fromCharCode(...bytes.slice(i,i+8192))
      const payload={format,file:btoa(binary)}
      await action.send('trial-columns',payload,info=>{
        const mapping=Object.fromEntries(Object.entries(meta.columns).map(([k,label])=>[k,info.headers.includes(label)?label:'']))
        setSheet(info)
        update({...payload,mapping,links:{}})
      })
    } catch { action.setError('Не удалось прочитать файл.') }
    finally { setReading(false) }
  }
  const check=values=>action.send('trial-preview',values,setPlan)
  async function linkClinic(key,value) {
    const next={...form,links:{...form.links,[key]:value}}
    setForm(next)
    if (!await check(next)) setPlan(null)
  }
  const ready=plan?.can_save&&!busy&&!action.error
  return <Card className="shadow-none">
    <CardHeader><CardTitle>Наряды и остатки клиник</CardTitle>
      <CardDescription>Загрузите обезличенную копию на одну дату. В рабочем журнале ничего не изменится. Письма, заявки и начисления отключены для копии.</CardDescription>
    </CardHeader>
    <CardContent className="space-y-5">
      <div className="flex flex-wrap gap-2">{['xlsx','csv'].map(format=><Sample key={format} format={format} onError={action.setError} />)}</div>
      <details className="text-sm"><summary className="cursor-pointer font-medium">Как заполнить шаблон</summary>
        <div className="mt-2 max-w-3xl space-y-2 text-muted-foreground">
          <p>Один открытый лист без формул. Замените примеры своими строками. Коды и прежние номера сохраните как текст. Дата в формате ДД.ММ.ГГГГ. Для тестового примера выберите 30.04.2025.</p>
          <p>«Клиника» содержит код, название, сальдо и сумму без привязки к нарядам. Долг указывается со знаком плюс или без знака, аванс со знаком минус.</p>
          <p>«Наряд» содержит код, работу, код клиники, старый номер, обезличенный код случая, количество, единицу, даты и суммы на дату переноса. Для отсутствующего начисления или оплаты укажите 0. Даты ещё не завершённых этапов оставьте пустыми. При нескольких оплатах укажите дату последней.</p>
          <p>Для сверки прибавляем к сумме без привязки начисления по выдачам и вычитаем учтённые оплаты. Цена работы хранится отдельно. Формат поддерживает один итог на наряд.</p>
        </div>
      </details>
      <form className="space-y-4" onSubmit={e=>{e.preventDefault();if (!busy&&sheet) check(form)}}>
        <div className="grid gap-4 md:grid-cols-3">
          <Choice label="Источник" disabled={busy} options={Object.entries(sources)} value={form.source} onValueChange={source=>update({source})}/>
          <Field label="Код организации" required maxLength={80} disabled={busy} value={form.organization} onChange={e=>update({organization:e.target.value})}/>
          <Field label="Дата переноса" required type="date" disabled={busy} value={form.as_of} onChange={e=>update({as_of:e.target.value})}/>
        </div>
        <Field type="file" accept=".csv,.xlsx" label="Файл CSV или XLSX · до 200 записей и 1 МБ" disabled={busy} onChange={selectFile}/>
        {sheet&&<details open={Object.values(form.mapping).includes('')||undefined} className="text-sm">
          <summary className="cursor-pointer font-medium">Сопоставление столбцов · записей {sheet.count}</summary>
          <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">{Object.entries(meta.columns).map(([k,title])=>
            <Choice key={k} label={title} disabled={busy} options={sheet.headers.map(h=>[h,h])} value={form.mapping[k]}
              onValueChange={h=>update({mapping:{...form.mapping,[k]:h}})}/>)}</div>
        </details>}
        <Button type="submit" disabled={!sheet||busy||Object.values(form.mapping||{}).includes('')}><FileUp />Проверить файл</Button>
      </form>
      {plan&&<Report plan={plan} meta={meta} links={form.links} onLink={linkClinic} disabled={busy}/>}
      <Problem>{action.error}</Problem>
      {plan?.can_save&&<Button disabled={!ready} onClick={()=>action.send('trial-confirm',{...form,version:plan.version},onSave)}>Сохранить пробную копию</Button>}
    </CardContent>
  </Card>
}

export function TrialImport({ csrf }) {
  const [number,setNumber]=useState(null)
  const result=useQuery('trial-import',number?{number}:{})
  const action=useMutation(csrf)
  const refresh=()=>{setNumber(null);result.refresh()}
  return <>
    <Heading title="Пробный импорт" description="Проверка данных перед переходом в Dental" back="#/settings" />
    <Result state={result}>{meta=><div className="space-y-4">
      {meta.history[0]&&!meta.history[0].reverted_at&&<div className="panel flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
        <p>Активна пробная копия № {meta.history[0].number}. Для замены сначала откатите её. История сохранится.</p>
        <RevertCopy number={meta.history[0].number} action={action} onSave={refresh} />
      </div>}
      <TrialEditor csrf={csrf} meta={meta} onSave={refresh}/>
      {meta.report&&<Card className="shadow-none"><CardHeader><CardTitle>История проверки</CardTitle>
        <CardDescription>В истории доступны последние 50 пакетов. Откат сохраняет отчёт и строки для просмотра.</CardDescription></CardHeader>
        <CardContent className="space-y-4">
          <Choice label="Пакет" value={String(meta.number)} onValueChange={setNumber} options={meta.history.map(h=>[String(h.number),
            '№ '+h.number+' · '+sources[h.source]+' · '+h.organization+' · '+date(h.as_of)+(h.reverted_at?' · Откат':'')])}/>
          {meta.history.filter(h=>h.number===meta.number).map(h=><p key={h.number} className="text-sm text-muted-foreground">
            Сохранил {h.author} · {date(h.created_at,true)} {h.reverted_at&&' · Откат '+h.reverted_by+' · '+date(h.reverted_at,true)}</p>)}
          <Report key={meta.number} plan={meta.report} meta={meta} />
        </CardContent></Card>}
    </div>}</Result>
  </>
}
