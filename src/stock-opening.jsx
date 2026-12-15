import { useState } from 'react'
import { ArrowRight, Check, Download, FileUp, Loader2 } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api, useMutation, useQuery } from './api'
import { HistorySummary, Choice, Field, Problem, Result, date, rub } from './ui'

const qty=(value,unit)=>(value/1000).toLocaleString('ru-RU')+' '+unit
const textStyle='text-sm leading-5 text-muted-foreground'

export function StockOpening({batch,csrf}) {
  const state=useQuery('trial-stock',{batch})
  return <section aria-label="Начальные остатки склада">
    <Card className="min-w-0 shadow-none">
      <CardHeader>
        <CardTitle>Начальные остатки склада</CardTitle>
        <CardDescription>Партии, резервы по нарядам и поставки в пути · пакет № {batch}</CardDescription>
      </CardHeader>
      <CardContent className="min-w-0 space-y-4">
        <Result state={state}>{data=><>
          {data.snapshot?<StockReview data={data} csrf={csrf} onChange={state.refresh} />:
            !data.batch.reverted_at?<UploadStock data={data} csrf={csrf} onChange={state.refresh} />:
            <p className={textStyle}>Нет активной ведомости для этого пакета.</p>}
          {!!data.history.length&&<details className="text-sm">
            <HistorySummary count={data.history.length}>История ведомостей</HistorySummary>
            {data.history.map(h=><div key={h.revision} className="mt-3 space-y-1 border-t pt-3">
              <p>№ {h.revision} · {h.author} · {date(h.created_at,true)}</p>
              {h.applied_at&&<p>Провёл {h.approved_by} · {date(h.applied_at,true)}</p>}
              {h.discarded_at&&<p>Отклонил {h.discarded_by} · {date(h.discarded_at,true)}</p>}
              <p className="break-all text-xs text-muted-foreground">SHA-256 · {h.file_sha256}</p>
            </div>)}
          </details>}
        </>}</Result>
      </CardContent>
    </Card>
  </section>
}

function UploadStock({data,csrf,onChange}) {
  const action=useMutation(csrf)
  const [reading,read]=useState(false)
  const [form,setForm]=useState(null)
  const [snapshot,show]=useState(null)
  const busy=reading||action.pending
  async function download(format) {
    try {
      const result=await api('trial-stock',{template:format})
      const content=Uint8Array.from(atob(result.file),ch=>ch.charCodeAt(0))
      const a=document.createElement('a')
      a.href=URL.createObjectURL(new Blob([content]))
      a.download='Dental-stock.'+format
      a.click()
      setTimeout(()=>URL.revokeObjectURL(a.href),5000)
    } catch (e) { action.setError(e.message) }
  }
  async function choose(file) {
    setForm(null)
    action.setError('')
    show(null)
    if (!file) return
    const format=file.name.split('.').pop().toLowerCase()
    if (!['csv','xlsx'].includes(format)||file.size>1048576) return action.setError('Выберите таблицу CSV или XLSX до 1 МБ.')
    read(true)
    try {
      const bytes=new Uint8Array(await file.arrayBuffer())
      let binary=''
      for (let i=0;i<bytes.length;i+=8192) binary+=String.fromCharCode(...bytes.slice(i,i+8192))
      const payload={format,file:btoa(binary)}
      await action.send('trial-columns',payload,({headers,count})=>{
        const mapping=Object.fromEntries(Object.entries(data.columns).map(([k,label])=>[k,headers.includes(label)?label:'']))
        setForm({headers,count,request:{...payload,mapping,batch:data.batch.number}})
      })
    } catch { action.setError('Не удалось прочитать файл.') }
    finally { read(false) }
  }
  const mapping=form?.request.mapping
  const incomplete=form&&Object.values(mapping).includes('')
  return <>
    <p className={textStyle}>{data.batch.organization} · на {date(data.batch.as_of)}. До подтверждения переноса данные останутся в пробной копии.</p>
    <div className="flex flex-wrap gap-2">
      {['xlsx','csv'].map(format=><Button key={format} variant="outline" type="button" onClick={()=>download(format)}>
        <Download />Склад {format.toUpperCase()}</Button>)}
    </div>
    <details className="space-y-2 text-sm">
      <summary className="cursor-pointer font-medium">Как сверить склад</summary>
      <p>На каждый SKU добавьте одну строку «Материал». В ней укажите весь физический остаток, резерв и свободное количество без карантина и просрочки. Для нулевого остатка поставьте нули.</p>
      <p>В «Партии» нужны номер, оставшееся количество, дата поступления и карантин («Да» или «Нет»). Укажите срок годности и цену за единицу, если они известны. Для всех строк материала нужна одна единица измерения.</p>
      <p>В «Резерве» укажите коды незавершённых операций и нарядов из того же пакета. В «Закупке» укажите всего заказанное, полученное ранее, номер, дату и поставщика. Учитывается только недопоставленная часть.</p>
      <p>Сначала сохраните ведомость. В журнале перенесите открытые наряды, сопоставив операции с материалами по SKU. Вернитесь сюда и сверьте распределение перед проведением.</p>
    </details>
    <Field type="file" accept=".csv,.xlsx" label="Складская ведомость · до 200 записей и 1 МБ"
      disabled={busy} onChange={e=>choose(e.target.files?.[0])} />
    {form&&<details open={incomplete||undefined} className="text-sm">
      <summary className="cursor-pointer font-medium">Столбцы складской ведомости · строк {form.count}</summary>
      <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {Object.entries(data.columns).map(([k,title])=><Choice key={k} label={title} options={form.headers.map(h=>[h,h])}
          value={mapping[k]} disabled={busy} onValueChange={v=>{
            setForm({...form,request:{...form.request,mapping:{...mapping,[k]:v}}})
            show(null)
            action.setError('')
          }} />)}
      </div>
    </details>}
    {form&&<Button disabled={busy||incomplete} onClick={()=>action.send('trial-stock-preview',form.request,show)}>
      <FileUp />Проверить ведомость</Button>}
    {snapshot&&<Balances snapshot={snapshot} />}
    <Problem>{action.error}</Problem>
    {snapshot&&!snapshot.errors.length&&<Button disabled={busy} onClick={()=>action.send('trial-stock-save',
      {...form.request,version:snapshot.version},onChange)}>Сохранить ведомость в копии</Button>}
  </>
}

function Issues({errors}) {
  return !!errors.length&&<Problem>{errors.map((e,i)=><div key={i}>Строка {e.line} · {e.reason}</div>)}</Problem>
}

function Balances({snapshot}) {
  return <>
    <Issues errors={snapshot.errors} />
    {!!snapshot.groups.length&&<div className="min-w-0 overflow-hidden rounded-lg border">
      <Table aria-label="Начальные остатки на дату среза">
        <TableHeader><TableRow><TableHead>Материал</TableHead>
          {['Физически','Недоступно','В резерве','Свободно','Ждём'].map(t=><TableHead className="text-right" key={t}>{t}</TableHead>)}
        </TableRow></TableHeader>
        <TableBody>{snapshot.groups.map(g=><TableRow key={g.sku}>
          <TableCell>{g.name}<small className="block text-muted-foreground">{g.sku}</small></TableCell>
          {[g.qty,g.blocked,g.reserved,g.free,g.expected].map((v,i)=>
            <TableCell key={i} className="text-right proportional-nums">{qty(v,g.unit)}</TableCell>)}
        </TableRow>)}</TableBody>
      </Table>
    </div>}
    {snapshot.groups.map(g=><details key={g.sku} className="space-y-2 break-words text-sm">
      <summary className="cursor-pointer font-medium">{g.sku} · партий {g.lots.length} · резервов {g.reserves.length} · закупок {g.purchases.length}</summary>
      {g.lots.map(l=><p key={l.key}>Партия {l.lot} · {qty(l.qty,g.unit)} · {date(l.day)}
        {l.expires&&' · годна до '+date(l.expires)} · {l.cost==null?'цена неизвестна':rub(l.cost)+' за '+g.unit}
        {l.hold&&' · карантин'}</p>)}
      {g.reserves.map(r=><p key={r.key}>Наряд {r.order} · {r.operation} · {qty(r.qty,g.unit)}</p>)}
      {g.purchases.map(r=><p key={r.key}>Закупка № {r.ref} от {date(r.day)} · {r.supplier} · принято {qty(r.received,g.unit)} из {qty(r.qty,g.unit)}</p>)}
    </details>)}
  </>
}

function Distribution({plan}) {
  return <section aria-label="Распределение запаса" className="space-y-3">
    <Issues errors={plan.errors} />
    {plan.items.map(m=><div key={m.sku} className="space-y-2 break-words rounded-lg border p-4 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <h3 className="font-semibold">{m.sku} · {m.material?.name||m.name}</h3>
        {m.material_id?<Button asChild size="sm" variant="outline"><a href={'#/stock/'+m.material_id}>Карточка материала<ArrowRight /></a></Button>:
          <Badge variant="secondary">{m.material?'Связать по SKU':'Создать материал'}</Badge>}
      </div>
      {m.material&&m.material.name!==m.name&&<p>В исходной ведомости · {m.name}</p>}
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        {[['На складе',m.qty],['Недоступно',m.blocked],['Итоговый резерв',m.reserved],['Свободно',m.free]].map(([label,v])=>
          <div key={label}><p className={textStyle}>{label}</p><strong>{qty(v,m.unit)}</strong></div>)}
      </div>
      {m.allocations.map(a=><p key={a.id}>
        <a className="table-link" href={'#/journal/'+a.order_id}>Наряд № {a.number}</a> · {a.name} · прежний резерв {qty(a.held,m.unit)}
        {a.extra>0&&' · дополнительно из свободного запаса '+qty(a.extra,m.unit)}</p>)}
      {m.short>0&&<p className="font-medium text-amber-800">Для очереди не хватает {qty(m.short,m.unit)}</p>}
      {m.expected>0&&<p>Ожидаем от поставщика {qty(m.expected,m.unit)}</p>}
      {m.unknown>0&&<p className="text-amber-800">Партий без цены · {m.unknown}. Себестоимость будет неполной.</p>}
    </div>)}
  </section>
}

function StockReview({data,csrf,onChange}) {
  const {snapshot,history,batch,decision}=data
  const [proposal,setProposal]=useState(null)
  const [verified,verify]=useState(false)
  const [reason,setReason]=useState('')
  const [discard,setDiscard]=useState(false)
  const action=useMutation(csrf)
  const request={batch:batch.number,revision:history[0].revision}
  const review=()=>{
    verify(false)
    setProposal(null)
    action.send('trial-stock-review',request,setProposal)
  }
  return <>
    <p className={textStyle}>Ведомость № {history[0].revision} · {batch.organization} · на {date(batch.as_of)}</p>
    <Balances snapshot={snapshot} />
    {decision?<div className="space-y-3">
      <h3 className="flex items-center gap-2 font-semibold"><Check className="size-4" />Остатки перенесены</h3>
      <p className={textStyle}>{history[0].approved_by} · {date(history[0].applied_at,true)} · {decision.reason}</p>
      <p className={textStyle}>Распределение в момент переноса. Текущие остатки доступны в карточках материалов.</p>
      <Distribution plan={decision} />
    </div>:batch.reverted_at?<p className={textStyle}>Копия отключена. Остатки из этой ведомости не зачислялись.</p>:<>
      <p className={textStyle}>Ведомость сохранена. Открытые наряды с резервами сначала перенесите в <a className="table-link" href="#/journal">журнал</a>.</p>
      <div className="flex flex-wrap gap-2">
        <Button onClick={review} disabled={action.pending}>{action.pending&&<Loader2 className="animate-spin" />}Сверить со складом</Button>
        <Dialog open={discard} onOpenChange={setDiscard}>
          <DialogTrigger asChild><Button disabled={action.pending} variant="outline">Отклонить ведомость</Button></DialogTrigger>
          <DialogContent><DialogHeader>
            <DialogTitle>Отклонить ведомость № {history[0].revision}?</DialogTitle>
            <DialogDescription>Можно будет загрузить исправленный файл. Рабочие наряды сохранятся, старые резервы из этой ведомости не попадут на склад.</DialogDescription>
          </DialogHeader>
          <Problem>{action.error}</Problem>
          <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
            <Button disabled={action.pending} onClick={()=>action.send('trial-stock-discard',request,onChange)}>Отклонить</Button></DialogFooter>
          </DialogContent>
        </Dialog>
      </div>
      {proposal&&<Distribution plan={proposal} />}
      {proposal&&!proposal.errors.length&&<div className="space-y-4">
        <p className={textStyle}>Просроченные партии и карантин исключены из свободного остатка. Сначала восстановим прежние резервы, затем распределим остальное по очереди. Закупки в пути учитываются только на недополученное количество.</p>
        <Field label="Основание ввода остатков" value={reason} onChange={e=>setReason(e.target.value)}
          disabled={action.pending} maxLength={300} placeholder="Номер и дата инвентаризации" />
        <label className="flex items-start gap-2 text-sm"><Checkbox checked={verified} onCheckedChange={v=>verify(v===true)}
          className="mt-0.5" disabled={action.pending}/>Сверены SKU, партии, цены, резервы и закупки. Запас проверен на дату перехода. Откат пробной копии сохранит эти движения.</label>
        <Button disabled={!verified||!reason.trim()||action.pending} onClick={()=>action.send('trial-stock-apply',
          {...request,version:proposal.version,reason,verified},onChange,err=>{if(err.status===409){verify(false);setProposal(null)}})}>
          <Check />Перенести остатки на склад</Button>
      </div>}
      <Problem>{action.error}</Problem>
    </>}
  </>
}
