import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { clinicPath } from './clinic-sections'
import { Choice, Empty, Field, Heading, Result, date, fields, rub } from './ui'

const route='#/finance/profitability'
const expenseTypes={material:'Материалы',labor:'Труд',equipment:'Оборудование',contractor:'Подрядчики',other:'Прочие расходы'}
const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
const percentages=new Intl.NumberFormat('ru-RU',{style:'percent',maximumFractionDigits:2})
const amount=value=>value==null?'—':rub(value)
const percent=value=>value==null?'—':percentages.format(value/100)
const gaps=row=>[row.missing_all&&'нет фактических расходов',row.missing_material&&'нет цены партии',
  row.missing_labor&&'нет ставки труда или подтверждения выработки',row.missing_equipment&&'нет ставки оборудования',
  row.missing_entries&&'указан только план расхода',row.open_warranty&&'гарантийная работа не завершена',
  row.missing_manual&&'нет затрат по ручным операциям',row.legacy_work&&'не сверены затраты до переноса'].filter(Boolean).join(', ')

export function Profitability({ params }) {
  const end=today()
  const from=params.get('from')||end.slice(0,7)+'-01'
  const to=params.get('to')||end
  const clinic=params.get('clinic')||''
  const clinics=useQuery('finance-clinics')
  const report=useQuery('profitability',{clinic,from,to})

  function apply(event) {
    event.preventDefault()
    const filter=fields(event.currentTarget)
    if (filter.clinic==='all') delete filter.clinic
    window.location.hash=route+'?'+new URLSearchParams(filter)
  }

  return <>
    <Heading title="Рентабельность" description="Выручка, учтённые расходы и прибыль по клиникам" back="#/finance" />
    <Result state={clinics}>{rows=><form className="panel mb-4 flex flex-wrap items-end gap-3 p-4" onSubmit={apply}>
      <Choice label="Клиника" name="clinic" defaultValue={clinic||'all'} options={[['all','Все клиники'],...rows.map(row=>[row.id,row.name])]} />
      <Field label="С" name="from" type="date" defaultValue={from} max={end} required />
      <Field label="По" name="to" type="date" defaultValue={to} max={end} required />
      <Button type="submit">Сформировать</Button>
    </form>}</Result>
    <Result state={report}>{data=>data.rows.length?<ProfitabilityReport data={data} />:
      <section className="panel"><Empty title="За этот период счета не регистрировались" /></section>}</Result>
  </>
}

function ProfitabilityReport({ data }) {
  const { totals }=data
  return <section className="panel" aria-label="Рентабельность клиник">
    <div className="space-y-2 px-5 py-4">
      <h2 className="font-semibold">{date(data.from)} – {date(data.to)}</h2>
      <p className="text-sm text-muted-foreground">Период определяется датой регистрации счёта. В отчёте отражаются текущие суммы счетов, расходы связанных заказов и гарантийных переделок.</p>
      {totals.incomplete>0&&<p role="status" className="rounded-lg border bg-muted/40 p-3 text-sm">
        <strong>Предварительно.</strong> Неполные расходы по нарядам — {totals.incomplete}. Общая прибыль и рентабельность появятся после уточнения данных.</p>}
    </div>
    <dl className="grid gap-3 border-t px-5 py-4 sm:grid-cols-2 lg:grid-cols-4">
      {[['Выручка',rub(totals.revenue)],['Учтённые расходы',amount(totals.actual)],
        ['Прибыль',amount(totals.profit)],['Рентабельность',percent(totals.margin)]].map(([label,value])=>
        <div key={label}><dt className="text-sm text-muted-foreground">{label}</dt><dd className="fin-value font-semibold">{value}</dd></div>)}
    </dl>
    <dl className="grid gap-3 border-t px-5 py-4 text-sm sm:grid-cols-3 lg:grid-cols-5">
      {Object.entries(expenseTypes).map(([key,label])=><div key={key}>
        <dt className="text-muted-foreground">{label}</dt><dd className="fin-value">{amount(totals[key])}</dd>
      </div>)}
    </dl>
    <Table aria-label="Рентабельность по клиникам" className="min-w-[700px]">
      <TableHeader><TableRow><TableHead>Клиника</TableHead><TableHead>Счета и заказы</TableHead>
        <TableHead className="text-right">Выручка</TableHead><TableHead className="text-right">Расходы</TableHead>
        <TableHead className="text-right">Прибыль</TableHead><TableHead className="text-right">Рентабельность</TableHead></TableRow></TableHeader>
      <TableBody>{data.rows.map(row=><TableRow key={row.id}>
        <TableCell><a className="table-link font-medium" href={clinicPath(row.id,'finance')}>{row.name}</a>
          {row.incomplete>0&&<small className="block max-w-xs whitespace-normal text-muted-foreground">Предварительно · {gaps(row)}</small>}</TableCell>
        <TableCell><p>Счета: {row.invoices} · заказы: {row.orders}</p>
          {row.warranties>0&&<small className="block text-muted-foreground">Переделки: {row.warranties}</small>}</TableCell>
        <TableCell className="fin-value text-right">{rub(row.revenue)}</TableCell>
        <TableCell className="fin-value text-right">{amount(row.actual)}</TableCell>
        <TableCell className="fin-value text-right">{amount(row.profit)}</TableCell>
        <TableCell className="fin-value text-right">{percent(row.margin)}</TableCell>
      </TableRow>)}</TableBody>
    </Table>
  </section>
}
