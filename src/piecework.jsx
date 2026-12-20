import { labDay } from './lab-time'
import { useState } from 'react'
import { Coins, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, fields, rub } from './ui'

const bases={item:'Изделие',link:'Звено',set:'Комплект',order:'Наряд'}

const grades=[['jun','Jun'],['mid','Mid'],['senior','Senior']]
const periods={completed:'По выполнению',closed:'По закрытию в цехе',included:'По включению в ведомость'}
const stages={pending:'Ожидает закрытия в цехе',review:'Нужно решение владельца',included:'В ведомости',paid:'Выплачено',
  canceled:'Отменено',rejected:'Без начисления'}
const today=()=>labDay(new Date())
const total=rows=>rows.reduce((sum,r)=>sum+Number(r.amount),0)
const payable=r=>!['canceled','rejected'].includes(r.state)
const num=n=>new Intl.NumberFormat('ru-RU',{maximumFractionDigits:4}).format(n)
const share=row=>row.units*row.share_bp/10000

export function Piecework({ owner,csrf,id }) {
  const [basis,setBasis]=useState('completed')
  const [day,setDay]=useState(today)
  const [sheet,setSheet]=useState(null)
  const settings=owner&&id==='settings'
  return <>
    <Heading title={settings?'Операции и ставки':owner?'ФОТ техников':'Моя выработка'}
      description={settings?'Допуск и оплата работы техника':'Работа за день и месяц, ведомости и выплаты'}
      back={settings?'#/piecework':owner?undefined:'#/production'}>
      {owner&&!settings&&<Button asChild variant="outline"><a href="#/piecework/settings">Операции и ставки</a></Button>}
    </Heading>
    {settings?<Settings csrf={csrf}/>:<>
      <div className="panel mb-4 flex flex-wrap items-end gap-3 p-4">
        <Field label="День" type="date" value={day} max={today()} onChange={e=>{
          if (e.target.value) {setDay(e.target.value);setSheet(null)}
        }}/>
        <Choice label="Основание периода" value={basis} options={Object.entries(periods)} onValueChange={v=>{setSheet(null);setBasis(v)}}/>
        <Button variant="outline" onClick={()=>{setDay(today());setSheet(null)}}>Сегодня</Button>
      </div>
      <Report key={day+basis} owner={owner} day={day} basis={basis} csrf={csrf} sheet={sheet}
        selectSheet={id=>{setSheet(id);if(id) setBasis('included')}}/>
    </>}
  </>
}

function Settings({ csrf }) {
  const data=useQuery('piecework-settings')
  const mutation=useMutation(csrf)
  const [edit,setEdit]=useState(null)
  const [gradeCode,setGradeCode]=useState(null)
  function save(e,action,extra={}) {
    e.preventDefault()
    mutation.send(action,{...fields(e.currentTarget),...extra},()=>{setEdit(null);setGradeCode(null);data.refresh()})
  }
  return <Result state={data}>{config=><div className="space-y-4">
    <Card className="shadow-none" data-register="">
      <CardHeader><CardTitle>Операции</CardTitle>
        <CardDescription>Задайте код, назначьте ставки и выберите этот код в шаблоне производства в <a className="table-link" href="#/catalog">каталоге</a>. Цена клиники задаётся отдельно.</CardDescription>
      </CardHeader>
      <CardContent>
        <form className="grid gap-3 sm:grid-cols-2" onSubmit={e=>save(e,'piecework-code')}>
          <Field label="Код операции" name="code" maxLength={32} placeholder="CAD" required/>
          <Field label="Название операции" name="title" maxLength={100} required/>
          <Choice label="За что начислять" options={Object.entries(bases)} name="basis" defaultValue="item"/>
          <input type="hidden" name="dispatch" value="assign"/>
          <p className="self-center text-sm text-muted-foreground">Изделие и комплект считаются один раз на позицию. Звенья считаются по количеству. Общая подготовка выполняется один раз на наряд.</p>
          <div className="flex flex-wrap items-center justify-end gap-2 self-end">
            <span data-register-columns="" className="empty:hidden"/>
            <Button className="register-create" disabled={mutation.pending}><Plus/>Добавить операцию</Button>
          </div>
        </form>
        {!edit&&<Problem>{mutation.error}</Problem>}
      </CardContent>
      {config.codes.length>0&&<Table className="register-table" aria-label="Операции для выработки">
        <TableHeader><TableRow><TableHead>Операция</TableHead><TableHead>Единица</TableHead><TableHead>Jun</TableHead><TableHead>Mid</TableHead><TableHead>Senior</TableHead>
          <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{config.codes.map(c=><TableRow key={c.id}>
          <TableCell>{c.code} · {c.title}</TableCell><TableCell>{bases[c.basis]}</TableCell>{grades.map(([grade])=>{
            const rate=config.grade_rates.find(r=>r.work_code_id===c.id&&r.grade===grade&&r.valid_from<=config.today)
            return <TableCell key={grade}>{rate?rub(rate.amount):'—'}</TableCell>
          })}
          <TableCell className="text-right"><Actions label={'Действия · '+c.code+' · '+c.title} items={[{text:'Ставка грейда',icon:Coins,onSelect:()=>{mutation.setError('');setGradeCode(c)}},
              ...(config.staff.length?[{text:'Индивидуальная ставка',icon:Coins,onSelect:()=>{mutation.setError('');setEdit(c)}}]:[])]}/></TableCell>
        </TableRow>)}</TableBody>
      </Table>}
      {!config.staff.length&&<p className="px-5 text-sm">Сначала пригласите техника в разделе «Сотрудники».</p>}
    </Card>
    <section className="panel space-y-3 p-5">
      <h2 className="font-semibold">Грейды техников</h2>
      {config.staff.map(tech=><form key={tech.id+':'+tech.technician_grade} className="flex flex-wrap items-end gap-3"
        onSubmit={event=>save(event,'piecework-grade',{technician_id:tech.id})}>
        <Choice label={tech.name} name="grade" defaultValue={tech.technician_grade||'none'} options={[['none','Без грейда'],...grades]}/>
        <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить грейд</Button>
      </form>)}
    </section>
    <Dialog open={Boolean(gradeCode)} onOpenChange={open=>{if(!open)setGradeCode(null)}}>
      {gradeCode&&<GradeRateEditor config={config} code={gradeCode} mutation={mutation} save={save}/>}
    </Dialog>
    <section className="panel">
      <TableToolbar><h2 className="font-semibold">Допуски и история ставок</h2></TableToolbar>
      {config.rates.length?<Table aria-label="История ставок">
        <TableHeader><TableRow>{['Техник','Операция','Категория','Действует с','Ставка','Статус'].map(t=><TableHead key={t}>{t}</TableHead>)}</TableRow></TableHeader>
        <TableBody>{config.rates.map(r=>{
          const later=config.rates.some(v=>v.work_code_id===r.work_code_id&&v.technician_id===r.technician_id&&
            v.valid_from<=config.today&&(v.valid_from>r.valid_from||v.valid_from===r.valid_from&&Number(v.id)>Number(r.id)))
          return <TableRow key={r.id}><TableCell>{r.name}</TableCell><TableCell>{r.code}</TableCell><TableCell>{r.category}</TableCell>
            <TableCell>{date(r.valid_from)}<small className="block text-muted-foreground">{r.author} · версия {r.id}</small></TableCell>
            <TableCell>{r.allowed?rub(r.amount):'Нет допуска'}</TableCell><TableCell>{r.valid_from>config.today?'Запланировано':later?'Архив':'Действует'}</TableCell>
          </TableRow>
        })}</TableBody>
      </Table>:<Empty title="Ставки ещё не заданы"/>}
    </section>
    <Dialog open={Boolean(edit)} onOpenChange={open=>{if (!open) setEdit(null)}}>
      {edit&&<RateEditor config={config} code={edit} mutation={mutation} save={save}/>}
    </Dialog>
  </div>}</Result>
}

function GradeRateEditor({config,code,mutation,save}) {
  const [grade,setGrade]=useState('jun')
  const history=config.grade_rates.filter(r=>r.work_code_id===code.id&&r.grade===grade)
  const latest=history.reduce((max,r)=>Math.max(max,Number(r.id)),0)
  const current=history.find(r=>r.valid_from<=config.today)
  return <DialogContent>
    <DialogHeader><DialogTitle>Ставка грейда</DialogTitle><DialogDescription>{code.title} · {bases[code.basis]}</DialogDescription></DialogHeader>
    <form className="space-y-4" onSubmit={event=>save(event,'piecework-grade-rate',{work_code_id:code.id,grade,revision:latest})}>
      <Choice label="Грейд" value={grade} onValueChange={setGrade} options={grades}/>
      <Field key={grade} label="Вознаграждение, ₽" name="amount" required inputMode="decimal" defaultValue={current?(current.amount/100).toFixed(2):''}/>
      <Field label="Действует с" type="date" name="valid_from" defaultValue={config.today} min={config.today} required/>
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button type="submit" disabled={mutation.pending}>Сохранить ставку</Button></DialogFooter>
    </form>
  </DialogContent>
}

function RateEditor({ config,code,mutation,save }) {
  const [tech,setTech]=useState(config.staff[0].id)
  const [allowed,setAllowed]=useState(true)
  const rates=config.rates.filter(r=>r.work_code_id===code.id&&r.technician_id===tech)
  const last=rates.filter(r=>r.valid_from<=config.today).sort((a,b)=>b.valid_from.localeCompare(a.valid_from))[0]
  return <DialogContent>
    <DialogHeader><DialogTitle>{code.code} · {code.title}</DialogTitle>
      <DialogDescription>Единица — {bases[code.basis].toLowerCase()}. Новая ставка действует для операций, завершённых после её вступления в силу.</DialogDescription>
    </DialogHeader>
    <form className="space-y-4" onSubmit={e=>save(e,'piecework-rate',{work_code_id:code.id,technician_id:tech,revision:rates[0]?.id??0,allowed})}>
      <Choice label="Техник" value={tech} onValueChange={setTech} options={config.staff.map(t=>[t.id,t.name])}/>
      <div key={tech} className="space-y-4">
        <Field label="Категория ставки" name="category" defaultValue={last?.category} maxLength={80} required/>
        <Field label="Действует с" type="date" name="valid_from" defaultValue={config.today} min={config.today} required/>
        <label className="flex items-center gap-2 text-sm"><Checkbox checked={allowed} onCheckedChange={v=>setAllowed(v===true)}/>Допуск к операции</label>
        {allowed&&<Field name="amount" label="Ставка, ₽" inputMode="decimal" defaultValue={last?.allowed?(last.amount/100).toFixed(2):''} required/>}
      </div>
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button disabled={mutation.pending}>{allowed?'Сохранить ставку':'Снять допуск'}</Button></DialogFooter>
    </form>
  </DialogContent>
}

function Report({ owner,day,basis,csrf,sheet,selectSheet }) {
  const result=useQuery('piecework',{day,basis})
  const [dialog,setDialog]=useState(null)
  const mutation=useMutation(csrf)
  const open=item=>{mutation.setError('');setDialog(item)}
  const save=(action,data)=>mutation.send(action,data,()=>{setDialog(null);result.refresh()})
  return <Result state={result}>{data=>{
    const rows=data.rows.filter(r=>!sheet||r.sheet_id===sheet)
    const active=rows.filter(payable)
    const booked=active.filter(r=>r.sheet_id)
    const month=new Intl.DateTimeFormat('ru-RU',{month:'long',year:'numeric'}).format(new Date(day+'T12:00:00'))
    return <div className="space-y-4">
      {sheet&&<div className="flex flex-wrap items-center justify-between gap-2 text-sm"><strong>Ведомость № {sheet}</strong>
        <Button size="sm" variant="outline" onClick={()=>selectSheet(null)}>Все операции</Button></div>}
      <section className="panel" aria-label="Выработка за период">
        <h2 className="border-b px-5 py-4 font-semibold">{periods[basis]} · {month}</h2>
        <dl className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
          {[['За '+date(day),active.filter(r=>r.day===day)],['За месяц',active],['Ожидает подтверждения',active.filter(r=>!r.sheet_id)],['В ведомостях',booked]]
            .map(([title,items])=><div key={title}><dt className="text-sm text-muted-foreground">{title}</dt>
              <dd className="mt-1 text-lg font-semibold">{rub(total(items))}</dd></div>)}
        </dl>
        <p className="px-5 pb-4 text-sm text-muted-foreground">Итог включает предварительную выработку. После контроля всех изделий работа попадёт в ведомость. Доработки, гарантию и доли подтверждает владелец.</p>
        {owner&&active.length>0&&<Matrix rows={active}/>}
      </section>
      <section className="panel">
        <h2 className="px-5 py-4 font-semibold">Операции по нарядам</h2>
        {rows.length?<div className="divide-y">{rows.map((r,i)=>{
          const same=rows.filter(x=>x.task_id===r.task_id)
          return <div key={r.task_id+r.technician_id} className="grid gap-2 px-5 py-4 text-sm sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_1.2fr_auto]">
            <div><p className="font-medium">{owner?<a className="table-link" href={'#/orders/'+r.order_id+'?tab=work'}>№ {r.number}</a>:'№ '+r.number} · {r.operation}</p>
              <p className="text-muted-foreground">{r.basis==='order'?'На весь наряд':[r.item_name,r.teeth].filter(Boolean).join(' · ')}{r.rework?' · Доработка':r.warranty?' · Гарантия':''}</p>
              <p>{date(r.completed_at,true)}</p></div>
            <div>{owner&&<p>{r.technician}</p>}
              <p>{bases[r.basis]} · {r.units} × {rub(r.rate)}{r.share_bp!==10000?' × '+num(r.share_bp/100)+'%':''}</p>
              <p className="text-muted-foreground">{r.category} · с {date(r.valid_from)} · версия {r.rate_id}</p></div>
            <div><p>{stages[r.state]}{r.sheet_id&&' № '+r.sheet_id}</p>
              {r.closed_at&&<p className="text-muted-foreground">Цех · {date(r.closed_at,true)}</p>}
              {r.included_at&&<p className="text-muted-foreground">Включено · {date(r.included_at,true)}</p>}
              {r.reason&&<p className="break-words text-muted-foreground">{r.reason}</p>}
              {owner&&r.state==='review'&&rows.findIndex(x=>x.task_id===r.task_id)===i&&
                <Button size="sm" variant="outline" className="mt-2" onClick={()=>open({task:r,rows:same})}>Решить по оплате</Button>}
            </div>
            <strong className={payable(r)?'':'text-muted-foreground line-through'}>{rub(r.amount)}</strong>
          </div>
        })}</div>:<Empty title="Нет выполненных операций в этом периоде"/>}
      </section>
      <section className="panel">
        <h2 className="px-5 py-4 font-semibold">Ведомости за {month}</h2>
        {data.sheets.length?<ul className="divide-y">{data.sheets.map(s=><li key={s.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-4 text-sm">
          <div><p className="font-medium">Ведомость № {s.id} · {s.technician}</p>
            <p className="text-muted-foreground">Операций {s.entries} · {s.paid_at?'Выплачено '+date(s.paid_at,true)+(s.reference?' · '+s.reference:''):'К выплате'}</p></div>
          <div className="flex flex-wrap items-center gap-3"><strong>{rub(s.amount)}</strong>
            <Button size="sm" variant="outline" onClick={()=>selectSheet(s.id)}>Состав</Button>
            {owner&&!s.paid_at&&<Button size="sm" onClick={()=>open({sheet:s})}>Учесть выплату</Button>}
          </div>
        </li>)}</ul>:<Empty title="В этом месяце ведомостей пока нет"/>}
      </section>
      <Dialog open={Boolean(dialog)} onOpenChange={v=>{if (!v) setDialog(null)}}>
        {dialog&&<Decision value={dialog} mutation={mutation} save={save}/>}
      </Dialog>
    </div>
  }}</Result>
}

function Matrix({ rows }) {
  const staff=[...new Map(rows.map(r=>[r.technician_id,r.technician]))]
  const codes=[...new Map(rows.map(r=>[r.code,r.title]))]
  const amount=items=>items.length?<>{rub(total(items))}<small className="block text-muted-foreground">Кол-во {num(items.reduce((s,r)=>s+share(r),0))}</small></>:'—'
  return <Table aria-label="Операции и техники">
    <TableHeader><TableRow><TableHead>Операция</TableHead>{staff.map(([key,name])=><TableHead key={key}>{name}</TableHead>)}<TableHead>Итого</TableHead></TableRow></TableHeader>
    <TableBody>{codes.map(([key,title])=>{
      const selected=rows.filter(r=>r.code===key)
      return <TableRow key={key}><TableCell>{key} · {title}</TableCell>
        {staff.map(([id])=><TableCell key={id}>{amount(selected.filter(r=>r.technician_id===id))}</TableCell>)}
        <TableCell>{amount(selected)}</TableCell></TableRow>
    })}<TableRow className="font-semibold"><TableCell>Итого</TableCell>
      {staff.map(([id])=><TableCell key={id}>{rub(total(rows.filter(r=>r.technician_id===id)))}</TableCell>)}
      <TableCell>{rub(total(rows))}</TableCell></TableRow></TableBody>
  </Table>
}

function Decision({ value,mutation,save }) {
  const [verified,setVerified]=useState(false)
  const {task,rows,sheet}=value
  return <DialogContent>
    <DialogHeader><DialogTitle>{sheet?'Выплата по ведомости № '+sheet.id:'Подтверждение выработки'}</DialogTitle>
      <DialogDescription>{sheet?'Внесите факт полной выплаты. Деньги через Dental не отправляются. Новые начисления попадут в следующую ведомость.':
        'Наряд № '+task.number+' · '+task.operation+'. Решение применяется ко всем долям этой операции.'}</DialogDescription>
    </DialogHeader>
    {sheet?<form className="space-y-4" onSubmit={e=>{e.preventDefault();save('piecework-paid',
      {id:String(sheet.id),version:sheet.version,verified,...fields(e.currentTarget)})}}>
      <strong>{sheet.technician} · {rub(sheet.amount)}</strong>
      <Field label="Основание выплаты" name="reference" maxLength={100} required/>
      <label className="flex items-center gap-2 text-sm"><Checkbox checked={verified} onCheckedChange={v=>setVerified(v===true)}/>Сумма выплачена полностью</label>
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button disabled={!verified||mutation.pending}>Подтвердить выплату</Button></DialogFooter>
    </form>:<form className="space-y-4" onSubmit={e=>{e.preventDefault();save('piecework-review',
      {task_id:task.task_id,accepted:e.nativeEvent.submitter.value==='yes',...fields(e.currentTarget)})}}>
      {rows.map(r=><p className="text-sm" key={r.technician_id}>{r.technician} · {num(r.share_bp/100)}% · {rub(r.amount)}</p>)}
      <Field label="Основание решения" name="reason" maxLength={400} required/>
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button variant="outline" value="no" disabled={mutation.pending}>Без начисления</Button>
        <Button value="yes" disabled={mutation.pending}>Подтвердить {rub(total(rows))}</Button></DialogFooter>
    </form>}
  </DialogContent>
}
