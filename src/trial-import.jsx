import { useState } from 'react'
import { Download, FileUp, RotateCcw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Choice, Field, Heading, Problem, Result, date, rub } from './ui'
import { api, useMutation, useQuery } from './api'
import { StockOpening } from './stock-opening'
import { BalanceOpening } from './opening-balances'

const sources={ztl12:'ЗТЛ 12',expert:'Expert Lab',manual:'Ручная ведомость'}
const decisions={create:'Создать',link:'Связать',skip:'Пропустить',review:'Разобрать'}
const cash=['unassigned','control','price','charged','paid','rate','amount']
const kinds={clinic:'Клиника',order:'Наряд',item:'Изделие',operation:'Операция',worker:'Техник',
  statement:'Ведомость',document:'Документ',package:'Место',fitting:'Примерка',handoff:'Передача'}
const show=(key,value)=>value==null||value===''?'—':cash.includes(key)?rub(value):
  key==='type'?(kinds[value]||value):value

function Sample({ format, onError, detail=false }) {
  async function download() {
    try {
      const result=await api('trial-import',{template:format,detail:detail?'1':'0'})
      const content=Uint8Array.from(atob(result.file),ch=>ch.charCodeAt(0))
      const a=document.createElement('a')
      a.href=URL.createObjectURL(new Blob([content],{type:format==='csv'?'text/csv':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}))
      a.download=(detail?'Dental-history.':'Dental-trial.')+format
      a.click()
      setTimeout(()=>URL.revokeObjectURL(a.href),5000)
    } catch (e) { onError(e.message) }
  }
  return <Button variant="outline" type="button" onClick={download}><Download />{detail?'Расширенный':'Шаблон'} {format.toUpperCase()}</Button>
}

function Audit({ audit,saved }) {
  const heading=saved?'Выработка в сохранённой копии':'Сверка выработки'
  return <section aria-label={heading} className="rounded-lg border text-sm">
    <TableToolbar className="px-4"><div className="space-y-1">
      <h3 className="font-semibold">{heading} · {rub(audit.work)}</h3>
      <p className="text-muted-foreground">Нарядов {audit.orders} · Открытых операций {audit.open} · Документов {audit.documents} · Мест {audit.places}</p>
    </div></TableToolbar>
    <Table aria-label="Операции по техникам"><TableHeader><TableRow><TableHead>Техник</TableHead><TableHead>Открыто</TableHead>
      <TableHead className="text-right">Выполнено</TableHead><TableHead className="text-right">В ведомостях</TableHead>
    </TableRow></TableHeader>
      <TableBody>{audit.workers.map(w=><TableRow key={w.code}>
        <TableCell>{w.name} · {w.code}</TableCell><TableCell>{w.open}</TableCell>
        <TableCell className="text-right">{rub(w.work)}</TableCell><TableCell className="text-right">{rub(w.booked)}</TableCell>
      </TableRow>)}</TableBody>
    </Table>
    <p className="border-t px-4 py-3 text-muted-foreground">Учтено в прежних ведомостях {rub(audit.booked)}. Новых выплат и начислений в Dental не будет.</p>
  </section>
}

function RevertCopy({ number,action,onSave }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button variant="outline"><RotateCcw />Откатить копию</Button></DialogTrigger>
    <DialogContent><DialogHeader>
      <DialogTitle>Откатить пакет № {number}</DialogTitle>
      <DialogDescription>Копия исчезнет из поиска. Отчёт и решения останутся в истории. Уже перенесённые наряды, партии, резервы, закупки и расчёты сохранятся.</DialogDescription>
    </DialogHeader>
    <Problem>{action.error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button variant="outline">Назад</Button></DialogClose>
      <Button disabled={action.pending} onClick={()=>action.send('trial-rollback',{number},()=>{setOpen(false);onSave()})}>Подтвердить откат</Button>
    </DialogFooter></DialogContent>
  </Dialog>
}

async function trialFilePayload(file) {
  const bytes=new Uint8Array(await file.arrayBuffer())
  let binary=''
  for (let i=0;i<bytes.length;i+=8192) binary+=String.fromCharCode(...bytes.slice(i,i+8192))
  const hash=await crypto.subtle.digest('SHA-256',bytes)
  const sha256=[...new Uint8Array(hash)].map(b=>b.toString(16).padStart(2,'0')).join('')
  return {file:{name:file.name,base64:btoa(binary)},sha256}
}

function ArchivePdf({ csrf,record,meta }) {
  const [dialog,setDialog]=useState(false)
  const [reading,setReading]=useState(false)
  const [verified,setVerified]=useState(false)
  const [payload,setPayload]=useState(null)
  const [saved,setSaved]=useState(()=>meta.files?.find(f=>f.document_key===record.key))
  const action=useMutation(csrf)
  const busy=reading||action.pending
  if (saved) return <div className="mt-2 text-sm">
    <a className="table-link" href={'/api.php?action=trial-pdf&id='+saved.id}>Скачать PDF · {saved.original_name}</a>
    <p className="break-all text-xs text-muted-foreground" title={saved.sha256}>SHA-256 · {saved.sha256.slice(0,16)}…</p>
    {saved.author&&<p className="text-xs text-muted-foreground">{saved.author} · {date(saved.created_at,true)}</p>}
  </div>
  if (meta.history[0].number!==meta.number||meta.history[0].reverted_at) return null
  async function select(e) {
    const file=e.target.files?.[0]
    setPayload(null)
    setVerified(false)
    action.setError('')
    if (!file) return
    if (!/\.pdf$/i.test(file.name)||file.size>4194304) return action.setError('Выберите PDF до 4 МБ.')
    setReading(true)
    try { setPayload(await trialFilePayload(file)) }
    catch { action.setError('Не удалось прочитать PDF. Выберите файл заново.') }
    finally { setReading(false) }
  }
  return <Dialog open={dialog} onOpenChange={open=>{
    if (busy) return
    setDialog(open);setPayload(null);setVerified(false);action.setError('')
  }}>
    <DialogTrigger asChild><Button className="mt-2" size="sm" variant="outline"><FileUp />Приложить PDF</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{record.name} № {record.number}</DialogTitle>
        <DialogDescription>Наряд {record.order_key} · {date(record.created)} · {rub(record.amount)}. Сохранится один исходный файл без возможности замены.</DialogDescription>
      </DialogHeader>
      <Field label="Обезличенный PDF до 4 МБ" type="file" accept=".pdf,application/pdf" disabled={busy} onChange={select}/>
      {payload&&<p className="break-all text-xs text-muted-foreground">SHA-256 · {payload.sha256}</p>}
      <label className="flex items-start gap-2 text-sm"><Checkbox checked={verified} onCheckedChange={v=>setVerified(v===true)}
        disabled={busy||!payload} />Сверил наряд, номер, дату и сумму с файлом</label>
      <Problem>{action.error}</Problem>
      <DialogFooter>
        <DialogClose asChild><Button variant="outline" disabled={busy}>Отмена</Button></DialogClose>
        <Button disabled={busy||!verified||!payload} onClick={()=>action.send('trial-attach',
          {batch:meta.number,document_key:record.key,order_key:record.order_key,verified,...payload},
          result=>{setSaved({...result,original_name:payload.file.name});setPayload(null);setDialog(false)})}>Сохранить PDF</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
}

function Report({ plan,meta,links,onLink,disabled,csrf }) {
  const [q,setQ]=useState('')
  const [filter,setFilter]=useState('all')
  const labels={...meta.columns,...meta.extra,clinic_id:'Клиника Dental'}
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
    {plan.audit&&plan.counts.review===0&&<Audit audit={plan.audit} saved={!onLink} />}
    {onLink&&plan.counts.skip===plan.rows.length&&<p role="status">Новых записей нет. Все строки совпали с пакетом № {plan.number}.</p>}
    <div className="overflow-hidden rounded-lg border">
      <Table className="trial-rows" aria-label="Строки импорта"><TableHeader><TableRow>
        <TableHead>Строка</TableHead><TableHead>Запись</TableHead><TableHead>Решение</TableHead>
        <TableHead className="text-right">Остаток</TableHead>
      </TableRow></TableHeader><TableBody>
        {visible.map((row,i)=>{
          const r=row.values||row.input
          const link='clinic:'+r.key
          const clinic=row.values?.type==='clinic'
          const balance=clinic?row.balance:row.values?.type==='order'?r.charged-r.paid:null
          return <TableRow key={row.line??'missing-'+i}>
            <TableCell>{row.line||'—'}</TableCell>
            <TableCell className="min-w-52 max-w-sm whitespace-normal break-words">
              <strong>{r.number&&'№ '+r.number+' · '}{r.name}</strong>
              <p className="text-xs text-muted-foreground">{kinds[r.type]||r.type} · {r.key}{r.payer&&' · '+r.payer}{r.order_key&&' · '+r.order_key}</p>
              <details className="mt-2 text-sm"><summary className="cursor-pointer text-primary">Поля строки</summary>
                {Object.entries(r).filter(([,v])=>v!==''&&v!=null).map(([k,v])=><p key={k}>{labels[k]} · {row.values?show(k,v):v}</p>)}
              </details>
            </TableCell>
            <TableCell className="min-w-52 max-w-sm whitespace-normal break-words">
              <Badge variant={row.decision==='review'?'destructive':'secondary'}>{decisions[row.decision]}</Badge>
              {row.reason&&<p className="mt-1 text-sm">{row.reason}</p>}
              {Object.entries(row.diff).map(([k,[a,b]])=><p key={k}>{labels[k]} · {show(k,a)} → {show(k,b)}</p>)}
              {!onLink&&row.values?.type==='document'&&<ArchivePdf csrf={csrf} record={r} meta={meta}/>}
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
  const [detail,setDetail]=useState(false)
  const busy=reading||action.pending
  const columns=detail?{...meta.columns,...meta.extra}:meta.columns
  function autoMap(headers,extended) {
    const schema=extended?{...meta.columns,...meta.extra}:meta.columns
    return Object.fromEntries(Object.entries(schema).map(([k,label])=>[k,headers.includes(label)?label:'']))
  }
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
        const extended=info.headers.length===26&&(detail||info.headers.includes(meta.extra.order_key))
        setDetail(extended)
        const mapping=autoMap(info.headers,extended)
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
      <div className="flex flex-wrap items-end gap-2">
        <Choice label="Состав файла" disabled={busy} options={[['simple','Только наряды и сальдо'],['detail','Наряды, операции и документы']]}
          value={detail?'detail':'simple'} onValueChange={v=>{
            setDetail(v==='detail')
            update(sheet?{mapping:autoMap(sheet.headers,v==='detail')}:{})
          }}/>
        {['xlsx','csv'].map(format=><Sample key={format} format={format} detail={detail} onError={action.setError} />)}
      </div>
      <details className="text-sm"><summary className="cursor-pointer font-medium">Как заполнить шаблон</summary>
        <div className="mt-2 max-w-3xl space-y-2 text-muted-foreground">
          <p>Один открытый лист без формул. Замените примеры своими строками. Коды и прежние номера сохраните как текст. Дата в формате ДД.ММ.ГГГГ. Для тестового примера выберите 30.04.2025.</p>
          <p>«Клиника» содержит код, название, сальдо и сумму без привязки к нарядам. Долг указывается со знаком плюс или без знака, аванс со знаком минус.</p>
          <p>«Наряд» содержит код, работу, код клиники, старый номер, обезличенный код случая, количество, единицу, даты и суммы на дату переноса. Для отсутствующего начисления или оплаты укажите 0. Даты ещё не завершённых этапов оставьте пустыми. При нескольких оплатах укажите дату последней.</p>
          <p>Для сверки прибавляем к сумме без привязки начисления по выдачам и вычитаем учтённые оплаты. Цена работы хранится отдельно.</p>
          {detail&&<>
            <p>В расширенном файле 26 столбцов. В поле «Код» каждой строки укажите её внешний ключ. В полях «Код наряда», «Код изделия», «Код техника» и «Код ведомости» укажите ключи связанных строк. Сохраните коды прежней системы без изменений.</p>
            <p>«Изделие» содержит количество и цену за единицу. Сумма и количество всех изделий должны совпасть с итогами наряда. Для «Операции» укажите исполнителя, количество и ставку. Для общей подготовки выберите единицу «наряд» и количество 1 без кода изделия.</p>
            <p>Поле цены обязательно. Для бесплатного изделия укажите 0. Перед продолжением работы в журнале владелец подтверждает основание по каждому такому изделию.</p>
            <p>У незавершённых операций укажите срок и оставьте сумму пустой. У завершённых укажите дату закрытия и сумму. Для «Ведомости» нужны техник, номер, дата создания и точный итог связанных операций.</p>
            <p>У «Документа» укажите название, номер, дату создания и сумму. У «Передачи» — дату, держателя и сумму начисления, у «Места» — текущего держателя, у «Примерки» — плановый срок и дату завершения, если она уже состоялась.</p>
          </>}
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
          <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">{Object.entries(columns).map(([k,title])=>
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
        <p>Активна пробная копия № {meta.history[0].number}. Ищите старый номер в <a className="table-link" href="#/journal">журнале</a>. Для замены откатите копию.</p>
        <RevertCopy number={meta.history[0].number} action={action} onSave={refresh} />
      </div>}
      <TrialEditor csrf={csrf} meta={meta} onSave={refresh}/>
      {meta.report&&<StockOpening key={meta.number} batch={meta.number} csrf={csrf} />}
      {meta.report&&<BalanceOpening key={'balances'+meta.number} batch={meta.number} csrf={csrf} clinics={meta.clinics} />}
      {meta.report&&<Card className="shadow-none"><CardHeader><CardTitle>История проверки</CardTitle>
        <CardDescription>В истории доступны последние 50 пакетов. Откат сохраняет отчёт и строки для просмотра.</CardDescription></CardHeader>
        <CardContent className="space-y-4">
          <Choice label="Пакет" value={String(meta.number)} onValueChange={setNumber} options={meta.history.map(h=>[String(h.number),
            '№ '+h.number+' · '+sources[h.source]+' · '+h.organization+' · '+date(h.as_of)+(h.reverted_at?' · Откат':'')])}/>
          {meta.history.filter(h=>h.number===meta.number).map(h=><p key={h.number} className="text-sm text-muted-foreground">
            Сохранил {h.author} · {date(h.created_at,true)} {h.reverted_at&&' · Откат '+h.reverted_by+' · '+date(h.reverted_at,true)}</p>)}
          <Report key={meta.number} plan={meta.report} meta={meta} csrf={csrf} />
        </CardContent></Card>}
    </div>}</Result>
  </>
}
