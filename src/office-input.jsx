import { useEffect, useId, useState } from 'react'
import { ClipboardPaste, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { api } from './api'
import { Choice, date, Problem, rub } from './ui'
import { QuickWork } from './catalog'
import { portalRow } from './portal-basket'
import { workFields, fieldNames } from './work-fields'
import { officeReview, ToothReview, useToothReview } from './office-intake'

const fold=s=>s.toLowerCase().replaceAll('ё','е').trim()

// Discard the previous result on the very first keystroke. Neither a slow
// reply nor Enter during the debounce can pick an earlier doctor or price.
function useSuggestions(action,csrf,term,clinic,doctor) {
  const [state,setState]=useState(null)
  const [attempt,setAttempt]=useState(0)
  useEffect(()=>{
    if (!term) {setState(null);return}
    const controller=new AbortController()
    const timer=setTimeout(async()=>{
      const data=clinic?{clinic,doctor_id:doctor,assignment:term}:{q:term}
      try {
        const value=await api(action,{},{csrf,data,signal:controller.signal})
        if (!controller.signal.aborted) setState({term,clinic,doctor,value})
      } catch (e) {
        if (!controller.signal.aborted) setState({term,clinic,doctor,error:e.message})
      }
    },clinic?320:160)
    return ()=>{clearTimeout(timer);controller.abort()}
  },[term,clinic,doctor,action,csrf,attempt])
  if (!term) return {}
  return state?.term===term&&state.clinic===clinic&&state.doctor===doctor?
    {...state,retry:()=>{setState(null);setAttempt(n=>n+1)}}:{pending:true}
}

export function OfficeClinic({clinics,csrf,selected,pick,disabled,journal=false,restoreFocus=false}) {
  const [term,setTerm]=useState('')
  const q=fold(term)
  const {pending,value=[],error}=useSuggestions(journal?'journal-doctor-search':'office-doctor-search',csrf,q)
  const matching=clinics.filter(c=>q.split(/\s+/).every(word=>fold(c.name+' '+(c.inn||'')).includes(word)))
  const names=new Map()
  const identifiers=new Map()
  for (const c of clinics) {
    names.set(c.name,(names.get(c.name)||0)+1)
    const key=c.name+'|'+c.inn
    identifiers.set(key,(identifiers.get(key)||0)+1)
  }
  const labels=new Map(clinics.map(c=>[c.id,[c.name,names.get(c.name)>1&&c.inn&&'ИНН '+c.inn,
    identifiers.get(c.name+'|'+c.inn)>1&&c.id.slice(0,6)].filter(Boolean).join(' · ')]))
  const options=matching.map(c=>[c.id,labels.get(c.id)])
  const doctors=value.filter(d=>clinics.some(c=>c.id===d.clinic_id))
  for (const d of doctors) {
    const same=doctors.some(other=>other.id!==d.id&&other.name===d.name&&other.clinic_id===d.clinic_id)
    options.push(['doctor-'+d.id,[d.name,d.specialty,labels.get(d.clinic_id),
      same&&d.id.slice(0,6)].filter(Boolean).join(' · ')])
  }
  return <Choice required label="Клиника" name="clinic" value={selected} disabled={disabled} restoreFocus={restoreFocus}
    placeholder="Название, ИНН или фамилия врача" maxLength={100}
    options={options} onSearchChange={setTerm} confirmMultiple pending={pending}
    note={error?'Поиск врачей временно недоступен. Выберите клинику.':
      doctors.length&&options.length>1?'Сверьте врача и клинику. Выберите нужную строку.':undefined}
    emptyMessage="Не нашли клинику или врача. Проверьте написание."
    onValueChange={key=>{
      const doctor=doctors.find(d=>'doctor-'+d.id===key)
      if (doctor) pick(doctor.clinic_id,doctor.id,doctor.name)
      else if (matching.some(c=>c.id===key)) pick(key,null)
    }}/>
}

function prepare(work,catalog,basis) {
  const row={catalog,teeth:work.teeth.join(' '),...(basis&&{basis})}
  const kind=basis||catalog.journal_kind
  const skipped=[]
  if (kind==='model'&&row.teeth) {
    skipped.push('Номера зубов не применяются к модели.')
    row.teeth=''
  }
  for (const [key,mode] of Object.entries(workFields(catalog,kind))) {
    const value=work[key]
    if (!value) continue
    if (mode==='hidden') skipped.push(fieldNames[key]+' «'+value+'» не используется для этой работы.')
    else if (key==='material'&&catalog.material) {
      if (fold(catalog.material)!==fold(value)) skipped.push('В задании «'+value+'», в прайсе «'+catalog.material+'».')
    } else row[key]=value
  }
  return {row,skipped}
}

function Proposal({proposal,clinic,doctor,due,apply,journal}) {
  const [chosen,select]=useState({})
  const [kinds,setKinds]=useState({})
  const {works,warnings}=proposal
  const lines=works.map((work,i)=>{
    const catalog=chosen[i]||work.item
    const basis=journal&&catalog?.journal_kind==='ask'&&(kinds[i]||work.requested_kind)
    return catalog?prepare(work,catalog,basis):null
  })
  const resolved=works.length>0&&lines.every(Boolean)
  const needsKind=resolved&&lines.some(l=>l.row.catalog.journal_kind==='ask'&&!l.row.basis)
  const review=resolved&&!needsKind?officeReview(lines.map(l=>l.row)):null
  const pairs=useToothReview(resolved&&!needsKind?lines.map(l=>l.row):[])
  const conflict=lines.some(l=>l?.skipped.length)
  return <div className="space-y-3 text-sm [overflow-wrap:anywhere]">
    {proposal.due&&<p>{due&&due!==proposal.due?
      'В задании срок '+date(proposal.due)+'. Оставим выбранный вами срок '+date(due)+'.':
      'Срок по заданию · '+date(proposal.due)}</p>}
    {warnings.map((warning,i)=><p key={i} className="text-amber-900">{warning}</p>)}
    {!works.length&&<p>Укажите работу из прайса и параметры ниже. Текст останется перед глазами.</p>}
    {works.map((work,i)=>{
      const line=lines[i]
      const details=[work.teeth.length&&'Зубы '+work.teeth.join(', '),work.shade&&'Оттенок '+work.shade,
        work.material||line?.row.catalog.material,work.implant_system].filter(Boolean).join(' · ')
      return <div key={i} className="space-y-2 border-t pt-3">
        {line&&<div className="flex flex-wrap items-center justify-between gap-2">
          <strong>{i+1}. {line.row.catalog.name} · {line.row.catalog.sku}</strong>
          <span>{line.row.catalog.price?rub(line.row.catalog.price)+' / '+line.row.catalog.unit:'Нужна оценка'}</span>
        </div>}
        {details&&<p>{details}</p>}
        {journal&&line?.row.catalog.journal_kind==='ask'&&<Choice label={'Конструкция для работы № '+(i+1)}
          value={line.row.basis||''} options={[[ 'single','Отдельные изделия' ],[ 'bridge','Мост' ],[ 'model','Модель без зубов' ],[ 'kit','Комплект' ],[ 'repair','Ремонт' ]]}
          onValueChange={value=>setKinds(prev=>({...prev,[i]:value}))}/>}
        {line?.skipped.map(note=><p key={note} className="text-amber-900">{note}</p>)}
        {(!line||line.skipped.length>0||chosen[i])&&<QuickWork clinic={clinic} doctor={doctor}
          label={'Уточнить работу № '+(i+1)} onAdd={([item])=>{
            select(current=>({...current,[i]:item}))
            setKinds(prev=>({...prev,[i]:null}))
          }}/>}
      </div>
    })}
    {conflict&&<p className="text-amber-900">Подберите подходящую работу или уточните текст задания. Несовпадающие данные не перенесены.</p>}
    {review?.problem&&<Problem>{review.problem}</Problem>}
    <ToothReview check={pairs}/>
    {pairs.message&&<p>Исправьте номера зубов в тексте задания выше.</p>}
    {resolved&&(!journal||!needsKind)&&!conflict&&!review?.problem&&!pairs.blocked&&<div className="flex flex-wrap items-center gap-3">
      <Button type="button" onClick={()=>apply(lines.map(l=>({...portalRow(l.row.catalog),...l.row})),proposal.due)}>Заполнить наряд</Button>
      <span>{needsKind?'Выберите единицу расчёта в наряде.':review.ready?'Итого по прайсу · '+rub(review.total):'Проверьте параметры и сумму перед приёмкой.'}</span>
    </div>}
  </div>
}

export function OfficeAssignment({clinic,doctor,csrf,value,onChange,hasRows,due,apply,journal=false}) {
  const id=useId()
  const [open,setOpen]=useState(!!value)
  const [warning,warn]=useState('')
  const term=hasRows?'':value.trim()
  const state=useSuggestions(journal?'journal-assignment':'office-assignment',csrf,term,clinic,doctor)
  if (!open) return <Button type="button" variant="outline" size="sm" onClick={()=>setOpen(true)}>
    <ClipboardPaste/>Вставить задание врача
  </Button>
  return <section aria-label="Задание врача" className="space-y-3 rounded-lg border bg-muted/25 p-4">
    <div className="flex items-center justify-between gap-2">
      <Label htmlFor={id}>Текст задания врача</Label>
      {!value&&<Button type="button" variant="ghost" size="icon-sm" aria-label="Закрыть ввод задания" onClick={()=>setOpen(false)}><X/></Button>}
    </div>
    <Textarea id={id} autoFocus={!value} value={value} maxLength={4000} autoComplete="off"
      className="max-h-52 min-h-24 bg-card" aria-describedby={id+'-hint'}
      placeholder={'Работа: Коронка из циркония\nЗубы: 11, 12\nОттенок: A2\nСрок: дд.мм.гггг'}
      onPaste={e=>{
        const el=e.currentTarget
        const size=el.value.length-(el.selectionEnd-el.selectionStart)+e.clipboardData.getData('text').length
        if (size>4000) {e.preventDefault();warn('Вставьте только задание врача, до 4 000 знаков.')}
        else warn('')
      }}
      onChange={e=>{warn('');onChange(e.target.value)}}/>
    <p id={id+'-hint'} className="text-sm text-muted-foreground">Без имени пациента. Текст виден только вам в черновике.
      {hasRows?' Работы уже добавлены. Исправляйте их в форме ниже.':!term?' Укажите название из прайса или артикул.':''}</p>
    <Problem>{warning||state.error}</Problem>
    {state.error&&<Button variant="outline" type="button" onClick={state.retry}>Повторить поиск</Button>}
    {state.pending&&<p role="status" className="text-sm text-muted-foreground">Сверяем с прайсом…</p>}
    {state.value&&<Proposal key={JSON.stringify([term,doctor])} proposal={state.value} clinic={clinic} doctor={doctor} due={due} apply={apply} journal={journal}/>}
  </section>
}
