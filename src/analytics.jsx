import { useMemo, useState } from 'react'
import { ArrowDown, ArrowUp, ArrowUpDown, ArrowUpRight, Calculator, ChartNoAxesCombined, CircleAlert,
  CalendarDays, ChevronLeft, ChevronRight, Coins, FileText, Info, ReceiptText, Wallet } from 'lucide-react'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Button } from '@/components/ui/button'
import { useQuery } from './api'
import { Choice, Field, Heading, Result, date, rub } from './ui'
import { labDay } from './lab-time'
import './analytics.css'

const money = n => n==null ? '—' : rub(n).replace(/,00(?=\s)/,'')
const fmt = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:1})
const pct = n => n==null?'—':fmt.format(n)+'%'
const time = n => n==null?'—':(n>=60?Math.floor(n/60)+' ч ':'')+(n%60 || n<60?n%60+' мин':'')
const dayMs=86400000
const shift=(day,by)=>new Date(Date.parse(day)+dayMs*by).toISOString().slice(0,10)
const monthStart=day=>day.slice(0,7)+'-01'
// Start after the corresponding day, clamped to the last day of the target month.
function rollingStart(end,months) {
  const [year,month,day]=end.split('-').map(Number)
  const target=month-1-months
  const last=new Date(Date.UTC(year,target+1,0)).getUTCDate()
  return new Date(Date.UTC(year,target,Math.min(day,last)+1)).toISOString().slice(0,10)
}
const sections={clinics:'Клиники',works:'Работы',team:'Техники',losses:'Потери и проверка'}
const route=(from,to,clinic,tab,period)=>'#/analytics?'+new URLSearchParams({from,to,...(clinic&&clinic!=='all'?{clinic}:{}),tab,...(period&&{period})})
const costs=[
  ['material','Материалы','#4769cd'],['labor','Труд','#35a594'],['equipment','Оборудование','#8878c5'],
  ['contractor','Подрядчики','#e5a056'],['other','Прочее','#9eafc5']
]

export function Analytics({params}) {
  const end=labDay(), from=params.get('from')||monthStart(end), to=params.get('to')||end
  const clinic=params.get('clinic')||''
  const [tab,setTab]=useState(Object.hasOwn(sections,params.get('tab'))?params.get('tab'):'clinics')
  const [problem,setProblem]=useState('')
  const [range,setRange]=useState({from,to})
  const [selectedClinic,setClinic]=useState(clinic||'all')
  const report=useQuery('analytics',{from,to,clinic})
  const presets=[['week','7 дней',shift(end,-6)],['days','30 дней',shift(end,-29)],['month','Этот месяц',monthStart(end)],
    ['half','Полгода',rollingStart(end,6)],['year','Год',rollingStart(end,12)]]
  // On the 7th or 30th two presets can represent the same dates.
  const matching=presets.filter(([,,day])=>range.from===day&&range.to===end)
  const active=(matching.find(([key])=>key===(params.get('period')||'month'))||matching[0])?.[0]
  function apply(start,finish,period) {
    if (!start||!finish||start>finish) return setProblem('Проверьте начало и конец периода.')
    setProblem('')
    setRange({from:start,to:finish})
    const url=route(start,finish,selectedClinic,tab,period)
    if (url===window.location.hash) report.refresh()
    else window.location.hash=url
  }
  function editDate({target}) {
    setProblem('')
    setRange({...range,[target.name]:target.value})
  }
  return <div className="lab-analytics">
    <Heading title="Аналитика"/>
    <form className="panel analytics-filter" onSubmit={e=>{e.preventDefault();apply(range.from,range.to,active)}}>
      <div className="periods" role="group" aria-label="Быстрый выбор периода">
        {presets.map(([key,label,day])=><button type="button" key={key} aria-pressed={active===key}
          onClick={()=>apply(day,end,key)}>{label}</button>)}
      </div>
      <div className="analytics-dates">
        <Field label="С" name="from" type="date" min="2000-01-01" max={end} value={range.from} onChange={editDate} required/>
        <span aria-hidden="true">—</span>
        <Field label="По" name="to" type="date" min="2000-01-01" max={end} value={range.to} onChange={editDate} required/>
      </div>
      <Choice label="Клиника" name="clinic" value={selectedClinic} onValueChange={setClinic}
        options={[[ 'all','Все клиники'],...(report.data?.clinics||[]).map(c=>[c.id,c.name])]} />
      <Button type="submit"><ChartNoAxesCombined/>Показать</Button>
      <a className="analytics-method-link" href="#analytics-method" onClick={e=>{
        e.preventDefault()
        const help=document.getElementById('analytics-method')
        if (help) {help.open=true; help.scrollIntoView({block:'center'}); help.querySelector('summary').focus()}
      }}><Info/>Как считаем</a>
      {problem&&<p role="alert" className="text-destructive col-span-full">{problem}</p>}
    </form>
    <Result state={report}>{data=><Report data={data} tab={tab} setTab={setTab} clinic={clinic}/>}</Result>
  </div>
}

function Delta({value,old}) {
  const diff=value-old
  if (!old) return <span>{diff?'Ранее 0 ₽':'Без изменений'}</span>
  return <span className={diff>0?'analytics-good':diff<0?'analytics-bad':''}>
    {diff>0?'↑ ':diff<0?'↓ ':''}{diff?pct(Math.abs(diff/old)*100):'Без изменений'}
  </span>
}

function Report({data,tab,setTab,clinic}) {
  const {totals:t,previous:p}=data
  function go(key) {
    setTab(key)
    document.getElementById('analytics-details').scrollIntoView({block:'start'})
  }
  const billed=t.invoices>0
  const metrics=[
    ...(t.charged?[[Calculator,'Начислено за работы',money(t.charged),'По готовности или передаче']]:[]),
    [FileText,'Выставлено по счетам',money(t.revenue),<><Delta value={t.revenue} old={p.revenue}/> · Счетов {t.invoices}</>],
    [Wallet,'Получено от клиник',money(t.cash),<><Delta value={t.cash} old={p.cash}/> · За вычетом возвратов</>],
    ...(!billed&&t.charged?[[ReceiptText,'Возвраты клиникам',money(t.refunds),'Уже вычтены из поступлений']]:[
    [ReceiptText,'Учтённые расходы',money(t.actual),t.incomplete?'Сумма неполная':t.actual==null?'Нет данных о затратах':'Включая гарантийные работы'],
    [Coins,'Прибыль по нарядам',money(t.profit),t.profit==null?(t.incomplete?'Заполните затраты':'Нет выставленных счетов'):'Маржа '+pct(t.margin)]])
  ]
  return <>
    <div className="analytics-context"><CalendarDays/>{date(data.from)} – {date(data.to)}
      <span>Сравнение с периодом {date(p.from)} – {date(p.to)}</span></div>
    <section className={'panel analytics-metrics'+(metrics.length===5?' analytics-five':'')} aria-label="Итоги за период">
      {metrics.map(([Icon,label,amount,hint])=><div key={label}>
        <h2><Icon/>{label}</h2><strong className={amount.startsWith('-')?'analytics-bad':''}>{amount}</strong><p>{hint}</p>
      </div>)}
    </section>
    {!data.daily.length&&!data.staff.length?<section className="panel analytics-empty">
      <CalendarDays/><h2>За этот период данных нет</h2><p>Выберите другой период или проверьте фильтр по клинике.</p>
    </section>:<>
      <div className="analytics-plots">
        <Trend data={data}/>
        {!billed&&t.charged?<TopWorks works={data.works}/>:<CostChart totals={t}/>}
      </div>
      {!billed&&t.charged?<p className="analytics-note">За период не выставлено счетов. Видны начисления и поступления. Расходы и прибыль появятся после выставления счетов и учёта затрат.</p>:
      <section className="panel analytics-facts" aria-label="Проверка результатов">
        <div><span>Нарядов в счетах</span><strong>{t.orders}</strong></div>
        <div><span>Средний наряд</span><strong>{t.orders?money(Math.round(t.revenue/t.orders)):'—'}</strong></div>
        <div><span>Возвраты клиникам</span><strong>{money(t.refunds)}</strong></div>
        <div><span>Затраты по гарантии · {t.warranties}</span><strong>{t.warranties&&!t.warranty_cost&&t.incomplete?'—':money(t.warranty_cost)}</strong></div>
        <div><span>Убыток по нарядам · {t.loss_count}</span>
          <strong className={t.loss?'analytics-bad':''}>{t.orders&&t.incomplete&&!t.loss?'—':money(t.loss)}</strong></div>
      </section>}
      {!!data.attention.length&&<button type="button" className="analytics-alert" onClick={()=>go('losses')}>
        <CircleAlert/><span>{[t.loss_count>0&&'Убыточных нарядов — '+t.loss_count,t.incomplete>0&&'Неполных расчётов затрат — '+t.incomplete,
          t.warranties>0&&'Гарантийных работ — '+t.warranties].filter(Boolean).join(' · ')}</span>
        <b>Проверить</b><ArrowUpRight/>
      </button>}
      <section className="panel analytics-detail" id="analytics-details">
        <div className="analytics-tabs" role="group" aria-label="Разбивка показателей">
          {Object.entries(sections).map(([key,title])=><button type="button" key={key} aria-pressed={key===tab}
            onClick={()=>setTab(key)}>{title}</button>)}
        </div>
        <Breakdown key={[tab,data.from,data.to,clinic].join('/')} data={data} tab={tab} clinic={clinic}/>
      </section>
    </>}
    <details className="panel analytics-help" id="analytics-method">
      <summary><Calculator/>Как считаются показатели</summary>
      <p><b>Начислено за работы</b> — стоимость позиций по дате готовности или передачи согласно правилам журнала. Начисления, выставленные счета и поступления показывают разные этапы расчётов. Не складывайте их.</p>
      <p><b>Платежи по работам и техникам</b> — поступления до возвратов, которые можно связать с конкретным нарядом или позицией. Аванс учитываем по дате поступления в пределах его действующего распределения. Общий платёж за несколько нарядов без явной привязки остаётся только в итогах клиники.</p>
      <p><b>Выручка</b> — действующие счета по дате регистрации с учётом корректировок. Сводный счёт учитывается один раз. Средний наряд — выручка, делённая на число нарядов в счетах.</p>
      <p><b>Получено от клиник</b> — платежи и новые авансы за период за вычетом возвратов и отмен. Повторный зачёт денег не учитывается. Счёт и его оплата могут попасть в разные периоды.</p>
      <p><b>Прибыль по нарядам</b> — выручка минус фактические затраты на эти наряды и связанные переделки. Общехозяйственные расходы за пределами нарядов сюда не входят. Маржа — доля прибыли в выручке. Прочерк означает, что данных для расчёта недостаточно.</p>
      <p><b>Убыток</b> складывается из отрицательных результатов нарядов с полными затратами. Гарантийные расходы уже учтены в затратах. Возврат денег сам по себе не означает убыток.</p>
      <p><b>Работы и техники.</b> Сумму наряда делим между позициями пропорционально их стоимости, затем между завершёнными операциями по плановым минутам. Внутри операции учитываем доли участников. Доли подрядчиков, работы без привязанного сотрудника и наряды без цены позиций остаются без распределения. Затраты на разные работы в одном наряде делим по стоимости позиций. Оценка вклада не используется для начисления зарплаты. Повторные операции не увеличивают выручку.</p>
      <p><b>Сроки и время</b> считаем по заданиям, завершённым в периоде. Срок берём из задания или наряда. При совместной работе каждому учитываем участие и его долю времени. Периоды привязаны к часовому поясу лаборатории.</p>
      <a href={'#/finance/profitability?'+new URLSearchParams({from:data.from,to:data.to,...(clinic?{clinic}:{})})}>Подробный расчёт рентабельности <ArrowUpRight/></a>
    </details>
  </>
}

function buckets({from,to,daily,days}) {
  const size=days<=31?1:days<=119?7:0
  const byYear=days>730
  const rows=[]
  let index=0, start=from
  while(start<=to) {
    const next=size ? shift(start,size) : byYear ? String(+start.slice(0,4)+1)+'-01-01' : monthStart(shift(monthStart(start),32))
    const last=next>to?to:shift(next,-1)
    const row={start,last,charged:0,revenue:0,cash:0,orders:0,
      label:byYear?start.slice(0,4):size?date(start).slice(0,5):date(start).slice(3)}
    while (index<daily.length&&daily[index].day<=last) {
      const point=daily[index++]
      for (const k of ['charged','revenue','cash','orders']) row[k]+=Number(point[k])
    }
    rows.push(row)
    start=next
  }
  return rows
}

function Trend({data}) {
  const points=useMemo(()=>buckets(data),[data])
  const [active,select]=useState(null)
  const journal=!data.totals.invoices&&data.totals.charged>0
  const metric=journal?'charged':'revenue'
  const label=journal?'Начислено':'Выставлено'
  const values=points.flatMap(r=>[r[metric],r.cash])
  const high=Math.max(0,...values), low=Math.min(0,...values)
  const step=Math.pow(10,Math.floor(Math.log10(Math.max(high,-low,1))))/2
  const max=Math.ceil(high/step)*step,min=Math.floor(low/step)*step
  const range=max-min||1
  const percent=n=>100*n/range+'%'
  const every=Math.max(1,Math.ceil(points.length/6))
  return <section className="panel analytics-trend">
    <div className="analytics-subhead"><h2>{journal?'Начисления':'Счета'} и поступления</h2>
      <span className="analytics-key"><i/>{label}<i/>Получено</span></div>
    {range===1&&!high&&!low?<p className="analytics-note">За период не было счетов и поступлений.</p>:
    <div className="analytics-graph" onMouseLeave={()=>select(null)}>
      <div className="analytics-scale">{[max,(max+min)/2,min].map(value=>
        <span key={value}>{money(Math.round(value))}</span>)}</div>
      <div className="analytics-axis">
        <div className="analytics-baseline" style={{bottom:percent(-min)}}/>
        {points.map((r,i)=>{
          const day=date(r.start)+(r.start!==r.last?' – '+date(r.last):'')
          return <button type="button" className="analytics-bar" key={r.start} aria-label={[day,label+' '+money(r[metric]),'Получено '+money(r.cash)].join(', ')}
            onMouseEnter={()=>select(i)} onClick={()=>select(i)} onFocus={()=>select(i)} onBlur={()=>select(null)}
            onKeyDown={e=>{if(e.key==='Escape')select(null)}}>
            {[metric,'cash'].map(k=><i key={k} style={{height:percent(Math.abs(r[k])),bottom:percent(Math.min(0,r[k])-min),minHeight:r[k]?2:0}}/>)}
            {i%every===0&&<small className={(i/every)%2===1?'analytics-skip':''}>{r.label}</small>}
            {active===i&&<span className="analytics-tip" style={i<points.length/3?{left:0}:i>=2*points.length/3?{right:0}:{left:'50%',transform:'translateX(-50%)'}}>
              <b>{day}</b><span>{label} <b>{money(r[metric])}</b></span><span>Получено <b>{money(r.cash)}</b></span>
              {!journal&&<span>Нарядов <b>{r.orders}</b></span>}</span>}
          </button>
        })}
      </div>
    </div>}
  </section>
}

function TopWorks({works}) {
  const top=works.filter(w=>w.charged>0).sort((a,b)=>b.charged-a.charged).slice(0,5)
  return <section className="panel">
    <div className="analytics-subhead"><h2>Работы с наибольшими начислениями</h2></div>
    <ol className="analytics-top">{top.map((w,i)=><li key={i}>
      <span>{w.name}</span><b>{money(w.charged)}</b>
      <div><i style={{width:100*w.charged/top[0].charged+'%'}}/></div>
    </li>)}</ol>
  </section>
}

function CostChart({totals:t}) {
  let sum=0
  const segments=costs.map(([key,label,color])=>{
    const start=sum
    sum+=t[key]||0
    return {key,label,color,part:t.actual?(t[key]||0)/t.actual:0,start:t.actual?start/t.actual:0}
  })
  return <section className="panel analytics-spending">
    <div className="analytics-subhead"><h2>Куда уходят деньги</h2></div>
    <div className="analytics-split">
      <svg viewBox="0 0 112 112" aria-hidden="true">
        <circle cx="56" cy="56" r="44" stroke="#edf1f7"/>
        {segments.filter(s=>s.part>0).map(s=><circle key={s.key} cx="56" cy="56" r="44" pathLength="100" stroke={s.color}
          strokeDasharray={Math.max(.05,100*s.part-(s.part===1?0:.65))+' 100'} strokeDashoffset={-100*s.start} transform="rotate(-90 56 56)"/>)}
        <text x="56" y="55">{t.revenue&&t.actual!=null?pct(t.actual*100/t.revenue):'—'}</text>
        <text x="56" y="68">выручки</text>
      </svg>
      <ul>{segments.map(s=><li key={s.key}><span style={{background:s.color}}/>{s.label}<b>{money(t[s.key])}</b></li>)}</ul>
    </div>
    {t.actual==null&&<p className="analytics-note">В нарядах пока нет фактических затрат.</p>}
  </section>
}

const cellMoney=(value)=><span className={value<0?'analytics-bad':''}>{money(value)}</span>
function Breakdown({tab,data,clinic}) {
  const t=data.totals
  const billed=t.invoices>0
  const metric=billed?'revenue':t.charged?'charged':tab==='clinics'?'cash':'linked'
  const [sorting,setSorting]=useState({key:tab==='losses'?'profit':metric,asc:tab==='losses'})
  const [page,setPage]=useState(0)
  const rows={team:data.staff,works:data.works,clinics:data.rows,losses:data.attention}[tab]
  const max=rows.reduce((v,r)=>Math.max(v,r[metric]||0),1)
  const share=r=>data.totals.revenue?pct(r.revenue*100/data.totals.revenue):'—'
  const financial=(key,label)=>[key,label,key===metric?n=><div className="analytics-share">{cellMoney(n)}
    <div><i style={{width:100*Math.max(n,0)/max+'%'}}/></div></div>:cellMoney]
  const charges=t.charged?[financial('charged','Начислено')]:[]
  const payments=financial('linked','Платежи ≈')
  const revenue=financial('revenue','Выставлено')
  const orderLink=route(data.from,data.to,clinic,tab)
  const columns={
    clinics:[
      ['name','Клиника',(name,row)=>clinic?name:<a className="table-link font-medium" href={route(data.from,data.to,row.id,tab)}>{name}</a>],
      ['active_orders','Нарядов'],...charges,...(billed?[revenue]:[]),financial('cash','Получено'),
      ...(billed?[['actual','Расходы',cellMoney],['profit','Прибыль',cellMoney],['margin','Маржа',pct],['warranties','По гарантии']]:[])
    ],
    works:[
      ['name','Работа'],['orders','Нарядов'],[billed?'units':'charged_units',billed?'Ед. в счетах':'Ед. начислено',(n,r)=>n?n+' '+r.unit:'—'],
      ...charges,payments,...(billed?[revenue,
        ['fraction','Доля выручки',(_,r)=>share(r)],['average','За единицу',cellMoney],
        ['actual','Затраты ≈',cellMoney],['profit','Прибыль ≈',cellMoney],['margin','Маржа ≈',pct]]:[])
    ],
    team:[
      ['name','Техник'],['orders','Нарядов'],...charges,payments,...(billed?[['revenue','Вклад в выручку',revenue[2]]]:[]),
      ['tasks','Заданий'],['ontimeRate','В срок',pct],['planned','План',time],
      ['minutes','Факт',time],['speed','Время к плану',pct],['reworks','Повторных']
    ],
    losses:[
      ['number','Наряд',(number,r)=><a className="table-link font-semibold" href={'#/orders/'+r.id+'?'+new URLSearchParams({from:orderLink})}>№ {number}</a>],
      ['clinic','Клиника'],['day','Дата счёта',dateOnly=>date(dateOnly)],
      ['reason','Что проверить'],['revenue','Выручка',cellMoney],['actual','Расходы',cellMoney],['profit','Прибыль',cellMoney]
    ]
  }[tab]
  const attribution='Платежи показаны до возвратов и только по привязанным нарядам. '
  const hint={
    clinics:'Наряды с начислением, счётом или привязанным платежом учитываем по одному разу. '+(clinic?'':'Нажмите на клинику, чтобы посмотреть её показатели.'),
    works:attribution+'Знак ≈ означает оценку. Суммы одного наряда делим по стоимости работ.',
    team:attribution+'Вклад техников оцениваем по плановым минутам и долям участия. Задания и время считаем по дате завершения. Выше 100% — перерасход времени.',
    losses:'Откройте наряд, чтобы проверить затраты, гарантийные работы и причину убытка.'
  }[tab]
  function change(key) {
    setSorting({key,asc:sorting.key===key?!sorting.asc:['name','clinic','reason'].includes(key)})
    setPage(0)
  }
  const sorted=useMemo(()=>rows.map(r=>({...r,average:r.units?Math.round(r.revenue/r.units):null,fraction:r.revenue,
    ontimeRate:r.tasks?r.ontime*100/r.tasks:null,speed:r.planned&&r.minutes!=null?r.minutes*100/r.planned:null,
    reason:[r.profit<0&&'Убыток',+r.incomplete>0&&'Не все затраты',+r.warranties>0&&'Гарантия'].filter(Boolean).join(' · ')
  })).sort((a,b)=>{
    const x=a[sorting.key],y=b[sorting.key]
    if (x==null||y==null) return Number(x==null)-Number(y==null)
    return (sorting.asc?1:-1)*(typeof x==='string'?x.localeCompare(y,'ru'):x-y)
  }),[rows,sorting])
  const limit=20
  return <>
    <p className="analytics-note">{hint}
      {tab==='team'&&data.unassigned>0&&<b className="block mt-1">Выручка без распределения по техникам — {money(data.unassigned)}</b>}</p>
    {!rows.length?<p className="analytics-note">{tab==='losses'?'За период нет нарядов для проверки.':'За период нет данных для этой таблицы.'}</p>:
      <Table columnsKey={'analytics-'+tab} aria-label={sections[tab]} className="min-w-[700px]">
        <TableHeader><TableRow>{columns.map(([key,label])=>{
          const Icon=sorting.key===key?(sorting.asc?ArrowUp:ArrowDown):ArrowUpDown
          return <TableHead key={key} className={isText(key)?'':'text-right'} aria-sort={sorting.key===key?(sorting.asc?'ascending':'descending'):'none'}>
            <button type="button" className="analytics-sort" onClick={()=>change(key)}>{label}<Icon aria-hidden="true"/></button>
          </TableHead>
        })}</TableRow></TableHeader>
        <TableBody>{sorted.slice(page*limit,(page+1)*limit).map((row,i)=><TableRow key={row.id||i}>
          {columns.map(([key,,render])=><TableCell key={key} className={isText(key)?'whitespace-normal':'text-right whitespace-nowrap'}>
            {render?render(row[key],row):row[key]}
          </TableCell>)}
        </TableRow>)}</TableBody>
      </Table>}
    {rows.length>limit&&<div className="flex items-center justify-end gap-2 p-3 text-sm">
      {page*limit+1}–{Math.min(rows.length,(page+1)*limit)} из {rows.length}
      <Button variant="outline" size="icon" aria-label="Предыдущая страница" disabled={!page} onClick={()=>setPage(page-1)}><ChevronLeft/></Button>
      <Button variant="outline" size="icon" aria-label="Следующая страница" disabled={(page+1)*limit>=rows.length} onClick={()=>setPage(page+1)}><ChevronRight/></Button>
    </div>}
  </>
}
function isText(key) {return ['name','number','clinic','day','reason'].includes(key)}
