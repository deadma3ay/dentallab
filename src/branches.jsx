import { useEffect, useState } from 'react'
import { Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { useMutation, useQuery } from './api'
import { ClinicSections } from './clinic-sections'
import { RouteCoordinates } from './routing-inputs'
import { Choice, Empty, Field, Heading, Problem, Result, fields } from './ui'

export function BranchChoice({ clinic, value, onChange, autoSingle=false, restore }) {
  const result = useQuery(clinic ? 'clinic-branches' : null, clinic ? {clinic} : {})
  useEffect(()=>{
    if (clinic&&value?.restoring&&Array.isArray(result.data)) restore(result.data.find(row=>row.id===value.id)||null)
    else if (autoSingle&&clinic&&!value&&result.data?.length===1) onChange(result.data[0])
  },[autoSingle,clinic,result.data,value,onChange,restore])
  if (!clinic) return null
  return <Result state={result}>{rows=>Array.isArray(rows)&&rows.length>0&&<Choice required label="Филиал" name="branch"
    value={value?.id??''} options={rows.map(branch=>[branch.id,branch.name+' · '+branch.address])}
    onValueChange={id=>onChange(rows.find(branch=>branch.id===id))} />}</Result>
}

const branchGroups=[
  ['Название',['name']],
  ['Адрес и координаты',['address','latitude','longitude']],
  ['Контакт и телефон',['contact','phone']],
  ['Часы работы',['opens_at','closes_at']],
  ['Комментарий курьеру',['courier_note']],
]

function branchValue(row,key) {
  const value=String(row[key]??'').trim()
  if (key==='opens_at'||key==='closes_at') return value.slice(0,5)
  if (value&&(key==='latitude'||key==='longitude')) return String(Number(value.replace(',','.')))
  return value
}

function CompareBranch({original,draft,latest,resolve}) {
  const [choices,setChoices]=useState({})
  const merged={...latest}
  const changes=[]
  let unresolved=false
  for (const [label,keys] of branchGroups) {
    const values=row=>keys.map(k=>branchValue(row,k))
    const same=(a,b)=>keys.every(k=>branchValue(a,k)===branchValue(b,k))
    if (same(latest,draft)) continue
    const local=!same(original,draft),remote=!same(original,latest)
    const pick=local&&remote?choices[label]:local?'mine':'saved'
    if (pick==='mine') for (const key of keys) merged[key]=draft[key]
    if (!pick) unresolved=true
    changes.push(<fieldset key={label} className="space-y-2 border-t pt-3">
      <legend className="pr-2 font-semibold">{label}</legend>
      {[[latest,'saved','Сохранено'],[draft,'mine','Моя версия']].map(([row,value,title])=>
        <div key={value} className="flex flex-wrap items-center gap-2">
          <div className="min-w-0 flex-1 break-words"><span className="block text-xs text-muted-foreground">{title}</span>
            {values(row).filter(Boolean).join(' · ')||'—'}</div>
          {local&&remote?<Button type="button" size="sm" variant={pick===value?'default':'outline'}
            aria-pressed={pick===value} aria-label={label+' · '+title}
            onClick={()=>setChoices({...choices,[label]:value})}>{pick===value?'Выбрано':'Выбрать'}</Button>:
            pick===value&&<span className="text-xs text-primary">Будет в форме</span>}
        </div>)}
    </fieldset>)
  }
  return <section className="space-y-4 rounded-lg border p-4 text-sm">
    <h3 className="font-semibold">Сравнение версий филиала</h3>
    <p>Проверьте изменения между версиями {original.revision} и {latest.revision}.
      Совпадающие правки объединены. Выберите значение для каждого спорного поля.</p>
    {original.active!==latest.active&&<p role="alert">{latest.active?'Филиал восстановлен.':'Филиал в архиве. Сохранение его не восстановит.'}</p>}
    {changes}
    <Button type="button" disabled={unresolved} onClick={()=>resolve({...latest,initial:merged})}>Перенести выбор в форму</Button>
  </section>
}

export function ClinicBranches(props) {
  return <BranchEditor key={props.id} {...props} />
}

function BranchEditor({ id, csrf,owner=true }) {
  const clinics=useQuery('clinics')
  const branches=useQuery('clinic-branches',{clinic:id,all:'1'})
  const mutation=useMutation(csrf)
  const [original,setEditing]=useState(null)
  const [conflict,setConflict]=useState(null)
  const editing=original?.initial??original
  function edit(row) {
    mutation.setError('')
    setConflict(null)
    setEditing(row)
  }
  return <Result state={clinics}>{rows=>{
    const clinic=rows.find(row=>row.id===id)
    if (!clinic) return <Empty title="Клиника не найдена" />
    return <>
      <Heading title="Филиалы" description={clinic.name} back="#/clinics">
        <Button disabled={!!editing} onClick={()=>edit({})}><Plus />Добавить филиал</Button>
      </Heading>
      <ClinicSections id={id} current="branches" owner={owner} />
      {!editing&&<Problem>{mutation.error}</Problem>}
      {editing&&<Card className="mb-4 shadow-none">
        <CardHeader><CardTitle>{editing.id?'Редактирование филиала':'Новый филиал'}</CardTitle></CardHeader>
        <CardContent><form key={[editing.id,editing.revision].join('-')} className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          if (conflict||mutation.pending) return
          const draft=fields(event.currentTarget)
          mutation.send('clinic-branch',{...draft,clinic:id,id:editing.id,revision:editing.revision},()=>{
            edit(null);branches.refresh()
          },failure=>{
            if (editing.id&&failure.status===409) {setConflict(draft);branches.refresh()}
          })
        }}>
          {original.initial&&<p role="status" className="text-sm text-muted-foreground">Проверьте собранную версию и нажмите «Сохранить».</p>}
          <fieldset className="min-w-0 space-y-4" disabled={!!conflict||mutation.pending}>
          <div className="form-grid">
            <Field label="Название филиала" name="name" required maxLength={100} defaultValue={editing.name} />
            <Field label="Адрес" name="address" required maxLength={240} defaultValue={editing.address} />
            <Field label="Контакт на точке" name="contact" maxLength={140} defaultValue={editing.contact} />
            <Field label="Телефон" name="phone" type="tel" maxLength={40} defaultValue={editing.phone} />
            <Field label="Открывается" name="opens_at" type="time" defaultValue={editing.opens_at?.slice(0,5)} />
            <Field label="Закрывается" name="closes_at" type="time" defaultValue={editing.closes_at?.slice(0,5)} />
          </div>
          <RouteCoordinates point={{lat:editing.latitude,lon:editing.longitude}} />
          <Field label="Комментарий курьеру" name="courier_note" maxLength={500} defaultValue={editing.courier_note} />
          </fieldset>
          <Problem>{mutation.error}</Problem>
          {conflict&&<Result state={branches}>{list=>{
            const latest=list.find(row=>row.id===editing.id)
            return latest?<CompareBranch key={latest.revision} original={original} latest={latest} draft={conflict} resolve={edit} />:
              <Problem>Филиал больше недоступен. Скопируйте нужные данные перед закрытием формы.</Problem>
          }}</Result>}
          <div className="flex gap-2">{!conflict&&<Button type="submit" disabled={mutation.pending}>Сохранить</Button>}
            <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>edit(null)}>Отмена</Button></div>
        </form></CardContent>
      </Card>}
      <Result state={branches}>{list=>list.length?<ul className="panel divide-y">{list.map(row=><li key={row.id}
        className="flex flex-wrap items-center justify-between gap-3 p-4">
        <div><p className="font-semibold">{row.name}{!row.active&&<small className="ml-2 text-muted-foreground">В архиве</small>}</p>
          <p className="text-sm text-muted-foreground">{row.address}</p>
          <p className="text-sm text-muted-foreground">{[row.contact,row.phone,
            row.opens_at&&row.opens_at.slice(0,5)+'–'+row.closes_at.slice(0,5)].filter(Boolean).join(' · ')}</p>
          {Number(row.visits_to_check)>0&&<a className="table-link text-sm" href={'#/logistics?check_branch='+row.id}>
            Сверить визиты · {row.visits_to_check}</a>}</div>
        <div className="flex gap-2">
          <Button size="sm" variant="outline" disabled={!!editing||mutation.pending} onClick={()=>edit(row)}>Редактировать</Button>
          <Button size="sm" variant="ghost" disabled={!!editing||mutation.pending} onClick={()=>{
            mutation.send('clinic-branch-active',{id:row.id,clinic:id,revision:row.revision,active:!row.active},()=>{
              mutation.setError('');branches.refresh()
            },failure=>{if(failure.status===409) branches.refresh()})
          }}>{row.active?'В архив':'Восстановить'}</Button>
        </div>
      </li>)}</ul>:<div className="panel"><Empty title="У клиники пока нет филиалов" /></div>}</Result>
    </>
  }}</Result>
}
