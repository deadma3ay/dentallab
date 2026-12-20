import { useEffect, useRef, useState } from 'react'
import { Ban, Download, Play, Plus, Square, Timer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Actions, Choice, date, Field, Heading, Problem, Result } from './ui'

const scenarios={
  U01:['Первый наряд','Начните с журнала. Остановите отсчёт, когда появится номер. Проверьте два изделия, клинику, цену и сроки. Участник впервые видит форму.','Не менее 4 из 5 первых попыток за минуту без подсказок.'],
  U02:['Заявка врача','Оформите готовую заявку. Отметьте подтверждения администратора и поля, которые пришлось заполнить повторно.','Не больше одного подтверждения без повторного ввода.'],
  U03:['Поиск, выдача и оплата','Отметьте момент, когда найден старый номер. Продолжайте до выдачи и записи частичной оплаты. Учитывайте переходы из журнала в другие разделы.','Найти наряд за 10 секунд и закончить в журнале в 90% попыток.'],
  U04:['Работа по бирке','Начните со сканирования. Проверьте открывшееся задание и однократное завершение. Учитывайте нажатия после сканирования.','Два нажатия после сканирования, без повторного списания.'],
  U05:['Перенос примерки','Перенесите примерку один раз. Проверьте связанные задания, проект рейса и финальный срок. При невозможном сроке должно быть одно предупреждение.','Все зависимые сроки и рейс проверены.'],
  U06:['Пять нарядов и аванс','Сверьте пять начислений. Проверьте однократный зачёт аванса и выпуск одного комплекта при подтверждении.','Один комплект и один зачёт аванса.'],
  U07:['Возврат к черновику','Прервите ввод, вернитесь и поменяйте врача. Проверьте зубы, комментарий, пересчёт цен и очистку данных при смене клиники.','Черновик и цены верны, данные другой клиники не перенесены.'],
}
const systems={baseline:'Привычная система',dental:'Dental'}
const cohorts={regular:'Типовая работа',exception:'С исключениями'}
const results={ok:'Всё верно',incorrect:'Ошибка или не завершено',clinic:'Неверная клиника'}
const reasons={timing:'Сбой секундомера',input:'Ошибка записи',interrupted:'Замер прерван'}
const labels={met:'Цель достигнута',missed:'Цель не достигнута',collect:'Недостаточно данных',blocked:'Ошибка выбора клиники'}
const times={active_ms:'Активная работа',file_ms:'Ожидание файла',human_ms:'Ожидание человека'}
const counts={fields:'Заполнено вручную',repeated:'Из них повторно',switches:'Переходы',assists:'Вмешательства',corrections:'Исправления',actions:'Действия'}
const none='Нет данных'
const fmt=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
const time=ms=>ms==null?none:fmt.format(ms/1000)+' с'
const rate=(n,total)=>total?n+' из '+total+' · '+fmt.format(n*100/total)+'%':none
const actionsLabel=key=>({U02:'Подтверждения',U04:'Нажатия после скана'})[key]||counts.actions
const fieldsFor=key=>key==='U03'?{...times,search_ms:'До нахождения наряда'}:times
const blank={active_ms:'',file_ms:'0',human_ms:'0',search_ms:'',...Object.fromEntries(Object.keys(counts).map(k=>[k,'0']))}
const ms=value=>Math.round(Number(value)*1000)
const seconds=value=>String(value/1000)

function Observation({scope,next,csrf,close,refresh}) {
  const {scenario}=scope
  const [values,set]=useState({...blank,participant:next.participant??'',outcome:''})
  const [watch,tick]=useState(null)
  const [now,setNow]=useState(0)
  const [discard,ask]=useState(false)
  const mutation=useMutation(csrf)
  const changed=useRef(false)
  function change(key,value) {
    changed.current=true
    set(v=>({...v,[key]:value}))
  }
  useEffect(()=>{
    if (!watch) return
    const handle=setInterval(()=>setNow(performance.now()),90)
    return ()=>clearInterval(handle)
  },[watch])
  useEffect(()=>{
    function warn(e) { if (changed.current) { e.preventDefault();e.returnValue='' } }
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[])
  function running(key,at) {
    return ms(values[key])+(watch?.mode===key?Math.max(0,Math.round(at-watch.at)):0)
  }
  function switchMode(mode) {
    const at=performance.now()
    changed.current=true
    if (watch) change(watch.mode,seconds(running(watch.mode,at)))
    setNow(at)
    tick(mode?{mode,at}:null)
  }
  function save(e) {
    e.preventDefault()
    if (watch) return
    const payload={...scope,...next,participant:Number(values.participant),outcome:values.outcome}
    for (const k in fieldsFor(scenario)) payload[k]=ms(values[k])
    for (const k in counts) payload[k]=Number(values[k])
    mutation.send('pilot-observe',payload,()=>{close();refresh()})
  }
  function leave() {
    if (mutation.pending) return
    if (!changed.current) return close()
    ask(true)
  }
  return <Dialog open onOpenChange={open=>!open&&leave()}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl" onInteractOutside={e=>e.preventDefault()}>
      <DialogHeader><DialogTitle>{systems[next.system_code]} · попытка {next.step_no} из 2</DialogTitle>
        <DialogDescription>{scenarios[scenario][1]}</DialogDescription></DialogHeader>
      {discard?<div className="grid gap-4"><p>Закрыть без сохранения замера?</p>
        <DialogFooter><Button variant="outline" onClick={()=>ask(false)}>Продолжить замер</Button><Button variant="destructive" onClick={close}>Закрыть без сохранения</Button></DialogFooter></div>:
      <form className="grid gap-5" onSubmit={save}>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Номер участника" type="number" min={1} max={9999} required placeholder="От 1 до 9999"
            readOnly={!!next.participant} value={values.participant} onChange={e=>change('participant',e.target.value)}/>
          <Choice label="Результат попытки" options={Object.entries(results)} value={values.outcome} onValueChange={v=>change('outcome',v)}/>
        </div>
        <div className="space-y-3 rounded-lg border bg-card p-4">
          <div className="flex items-center justify-between gap-2"><h3 className="font-semibold">{watch?times[watch.mode]:'Секундомер'}</h3>
            <strong className="proportional-nums text-lg">{time(running(watch?.mode||'active_ms',now))}</strong></div>
          <div className="flex flex-wrap gap-2">
            {watch?.mode!=='active_ms'&&<Button type="button" size="sm" onClick={()=>switchMode('active_ms')}><Play/>{watch||values.active_ms?'Продолжить':'Начать отсчёт'}</Button>}
            {watch&&<>
              {scenario==='U03'&&!values.search_ms&&<Button type="button" variant="outline" size="sm" onClick={()=>change('search_ms',seconds(running('active_ms',performance.now())))}>Наряд найден</Button>}
              {watch.mode!=='file_ms'&&<Button type="button" variant="outline" size="sm" onClick={()=>switchMode('file_ms')}>Ждём файл</Button>}
              {watch.mode!=='human_ms'&&<Button type="button" variant="outline" size="sm" onClick={()=>switchMode('human_ms')}>Ждём человека</Button>}
              <Button type="button" size="sm" variant="outline" onClick={()=>switchMode(null)}><Square/>Стоп</Button>
            </>}
          </div>
          <p className="text-sm text-muted-foreground">Время в секундах. Можно внести вручную. Ожидание учитывается отдельно.</p>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">{Object.entries(fieldsFor(scenario)).map(([key,label])=>
            <Field key={key} label={label} type="number" min={['active_ms','search_ms'].includes(key)?0.001:0} max={key==='search_ms'?values.active_ms:86400}
              required step="0.001" readOnly={!!watch} value={values[key]} onChange={e=>change(key,e.target.value)}/>)}</div>
        </div>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">{Object.entries(counts).map(([key,label])=>
          <Field key={key} label={key==='actions'?actionsLabel(scenario):label} type="number" min={0} required max={key==='repeated'?Number(values.fields):999}
            value={values[key]} onChange={e=>change(key,e.target.value)}/>)}</div>
        <Problem>{mutation.error}</Problem>
        <DialogFooter><Button type="button" variant="outline" onClick={leave}>Отмена</Button>
          <Button type="submit" disabled={mutation.pending||!!watch||!values.outcome}>Сохранить замер</Button></DialogFooter>
      </form>}
    </DialogContent>
  </Dialog>
}

function Comparison({report,scenario}) {
  const {baseline,dental,attempts,change,efficiency,goal,bad_clinic}=report
  const first=scenario==='U01'
  const metrics=[
    ...Object.entries(fieldsFor(scenario)).map(([key,label])=>[label+' · медиана',s=>time(s[key])]),
    ['Без повторного ввода',s=>rate(s.no_repeat,s.count)],['С исправлениями',s=>rate(s.corrected,s.count)],
    ['Успешно завершено',s=>rate(s.succeeded,s.count)],
    ...Object.entries(counts).map(([key,label])=>[key==='actions'?actionsLabel(scenario):label,s=>s.count?s[key]:none]),
  ]
  const sample=first?attempts:dental
  return <div className="panel">
    <div className="grid gap-5 border-b p-5 md:grid-cols-2">
      <div className="space-y-1">
        <h2 className="font-semibold">{scenario} · {labels[goal]}</h2>
        <p>{first?'Первые попытки':'Выполнено по критерию'} · {rate(sample.met,sample.count)}</p>
        <p className="text-muted-foreground text-sm">{scenarios[scenario][2]} Минимум {first?'5 новых участников.':'20 пар.'}</p>
      </div>
      <div className="space-y-1">
        <h2 className="font-semibold">{first?'Сравнение времени':'U08 · '+labels[efficiency]}</h2>
        <p>{change==null?none:change===0?'Без изменения времени':(change>0?'Быстрее на ':'Медленнее на ')+fmt.format(Math.abs(change))+'%'}</p>
        <p className="text-sm text-muted-foreground">{first?'Первое знакомство с формой оценивается отдельно.':'Цель после освоения — на 30% быстрее, без роста исправлений и незавершённых попыток.'}</p>
      </div>
      {!!bad_clinic&&<div className="md:col-span-2"><Problem>Приёмка заблокирована. В Dental неверно выбрана клиника. Ошибок по всей лаборатории с учётом исключённых замеров — {bad_clinic}.</Problem></div>}
    </div>
    <Table aria-label="Результаты пилота"><TableHeader><TableRow><TableHead>Завершённых пар · {dental.count}</TableHead>
      {Object.values(systems).map(label=><TableHead key={label} className="text-right">{label}</TableHead>)}</TableRow></TableHeader>
      <TableBody>{metrics.map(([label,render])=><TableRow key={label}><TableCell>{label}</TableCell>
        <TableCell className="text-right proportional-nums">{render(baseline)}</TableCell>
        <TableCell className="text-right proportional-nums">{render(dental)}</TableCell></TableRow>)}</TableBody>
    </Table>
  </div>
}

function exportRows(rows,scope) {
  const values=[['Сценарий','Выборка','Пара','Попытка','Участник','Система','Дата UTC',...Object.values(times).map(x=>x+' (мс)'),'Поиск (мс)',
    ...Object.values(counts), 'Результат','Причина исключения']]
  for (const r of rows) values.push([scope.scenario,cohorts[scope.cohort],r.pair_no,r.step_no,r.participant,systems[r.system_code],
    new Date(r.recorded_at).toISOString(),r.active_ms,r.file_ms,r.human_ms,r.search_ms,...Object.keys(counts).map(key=>r[key]),results[r.outcome],reasons[r.exclusion]])
  const file=new Blob(['\ufeff'+values.map(row=>row.join(';')).join('\r\n')],{type:'text/csv;charset=utf-8'})
  const a=document.createElement('a')
  a.href=URL.createObjectURL(file)
  a.download='Dental-'+scope.scenario+'-'+scope.cohort+'.csv'
  a.click()
  setTimeout(()=>URL.revokeObjectURL(a.href),1000)
}

function History({rows,csrf,scope,refresh,excluded}) {
  const [selected,select]=useState(null)
  const [reason,choose]=useState('')
  const mutation=useMutation(csrf)
  const [limit,more]=useState(10)
  function remove() {
    mutation.send('pilot-exclude',{...scope,id:selected.id,pair_no:selected.pair_no,reason},()=>{select(null);refresh()})
  }
  return <div className="panel">
    <TableToolbar><h2 className="font-semibold">История · {rows.length}</h2>
      <span className="text-sm text-muted-foreground">Исключено пар · {excluded}</span>
      <Button variant="outline" size="sm" onClick={()=>exportRows(rows,scope)}><Download/>Скачать CSV</Button></TableToolbar>
    <Table aria-label="История замеров"><TableHeader><TableRow>{['Пара','Участник','Система','Время работы','Результат','Дата'].map(key=><TableHead key={key}>{key}</TableHead>)}
      <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
      <TableBody>{rows.slice(0,limit).map((r,i)=><TableRow key={r.id} className={r.exclusion?'text-muted-foreground':''}>
        <TableCell>№ {r.pair_no} · {r.step_no}/2</TableCell><TableCell>{r.participant}</TableCell>
        <TableCell>{systems[r.system_code]}</TableCell><TableCell>{time(r.active_ms)}</TableCell>
        <TableCell>{results[r.outcome]}{r.exclusion&&<div className="text-xs">Исключено · {reasons[r.exclusion]}</div>}</TableCell>
        <TableCell>{date(r.recorded_at,true)}</TableCell><TableCell className="text-right">{!r.exclusion&&rows[i-1]?.pair_no!==r.pair_no&&
          <Actions label={'Действия пары № '+r.pair_no} items={[{text:'Исключить пару',icon:Ban,danger:true,
            onSelect:()=>{choose('');select(r);mutation.setError('')}}]}/>}</TableCell>
      </TableRow>)}</TableBody></Table>
    {rows.length>limit&&<Button variant="ghost" className="m-2" onClick={()=>more(limit+10)}>Показать ещё</Button>}
    {!!selected&&<Dialog open onOpenChange={open=>!open&&!mutation.pending&&select(null)}>
      <DialogContent>
        <DialogHeader><DialogTitle>Исключить пару № {selected.pair_no}?</DialogTitle>
          <DialogDescription>Обе попытки останутся в истории. Сбой замера исключает их из расчётов. Ошибка выбора клиники продолжит блокировать приёмку.</DialogDescription></DialogHeader>
        <Choice label="Причина исключения" options={Object.entries(reasons)} value={reason} onValueChange={choose}/>
        <Problem>{mutation.error}</Problem>
        <DialogFooter><Button variant="outline" onClick={()=>select(null)}>Отмена</Button>
          <Button variant="destructive" disabled={!reason||mutation.pending} onClick={remove}>Исключить</Button></DialogFooter>
      </DialogContent>
    </Dialog>}
  </div>
}

function Session({scope,csrf}) {
  const state=useQuery('pilot-observations',scope)
  const [open,show]=useState(false)
  return <Result state={state}>{({next,report,rows})=><>
    <Card className="gap-3 shadow-none">
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2"><Timer className="size-5"/>{systems[next.system_code]} · попытка {next.step_no} из 2</CardTitle>
        <CardDescription>Пара № {next.pair_no}{next.participant?' · участник № '+next.participant:''}. {scenarios[scope.scenario][1]}</CardDescription>
      </CardHeader>
      <CardContent className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-muted-foreground">Один участник выполняет одинаковое задание в двух системах. Порядок чередуется. Указывайте только номер участника, без имени и данных пациента.</p>
        <Button onClick={()=>show(true)}><Plus/>Новый замер</Button>
      </CardContent>
    </Card>
    <Comparison report={report} scenario={scope.scenario}/>
    {!!rows.length&&<History rows={rows} excluded={report.excluded} csrf={csrf} scope={scope} refresh={state.refresh}/>}
    {open&&<Observation csrf={csrf} scope={scope} next={next} close={()=>show(false)} refresh={state.refresh}/>}
  </>}</Result>
}

export function PilotObservations({csrf}) {
  const [scenario,setScenario]=useState('U01')
  const [cohort,setCohort]=useState('regular')
  return <>
    <Heading back="#/settings" title="Замеры смены" description="Сравнение работы в двух системах по записям наблюдателя"/>
    <div className="grid min-w-0 grid-cols-1 gap-4">
      <div className="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <Choice label="Сценарий" options={Object.entries(scenarios).map(([k,[title]])=>[k,k+' · '+title])} value={scenario} onValueChange={setScenario}/>
        <Choice label="Тип работы" options={Object.entries(cohorts)} value={cohort} onValueChange={setCohort}/>
      </div>
      <Session key={scenario+cohort} scope={{scenario,cohort}} csrf={csrf}/>
    </div>
  </>
}
