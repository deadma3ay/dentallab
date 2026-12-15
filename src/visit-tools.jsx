import { useState } from 'react'
import { Route, Truck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { useIsMobile } from '@/hooks/use-mobile'
import { RegisterSwitch } from './register-switch'
import { Field, FilterGroup, FilterPopover, Problem, SearchBox, date } from './ui'

const sections=[['logistics','Логистика',Truck],['routes','Маршруты',Route]]
const routes={logistics:'#/logistics',routes:'#/logistics/routes'}

export function LogisticsSwitch({active}) {
  return <RegisterSwitch label="Разделы логистики" sections={sections} routes={routes} active={active}/>
}

export const visitKinds={pickup:'Забор',delivery:'Доставка',return:'Возврат'}
export const visitStates={new:'Новая',scheduled:'Запланирована',on_way:'В пути',picked_up:'Забрал у клиники',
  completed:'Выполнена',failed:'Не выполнена',canceled:'Отменена'}
const types={...visitKinds,local:'Приём в лаборатории'}
const drivers={assigned:'Назначен',unassigned:'Без курьера'}
const choices=(labels,skip)=>[['all','Все'],...Object.entries(labels).filter(([id])=>id!==skip)]

function VisitFilters({mode,filters,apply}) {
  const [draft,setDraft]=useState(filters)
  const set=(name,value)=>setDraft(current=>{
    const next={...current}
    if (!value||value==='all') delete next[name]
    else next[name]=value
    if (next.kind==='local') delete next.assignment
    return next
  })
  const invalid=draft.start&&draft.end&&draft.start>draft.end
  return <>
    <div className="filters-body">
      <FilterGroup label="Тип визита" values={choices(types,mode!=='requests'?'local':null)}
        value={draft.kind||'all'} onChange={value=>set('kind',value)}/>
      <FilterGroup label="Статус" values={choices(visitStates,mode!=='requests'?'canceled':null)}
        value={draft.status||'all'} onChange={value=>set('status',value)}/>
      {mode!=='stops'&&draft.kind!=='local'&&<FilterGroup label="Курьер" values={choices(drivers)}
        value={draft.assignment||'all'} onChange={value=>set('assignment',value)}/>}
      {mode==='requests'&&<div className="grid gap-3 min-[430px]:grid-cols-2">
        <Field type="date" label="Визит с" value={draft.start||''} onChange={e=>set('start',e.target.value)}/>
        <Field type="date" label="По дату" value={draft.end||''} onChange={e=>set('end',e.target.value)}/>
        <div className="col-span-full empty:hidden"><Problem>{invalid&&'Дата начала позже даты окончания.'}</Problem></div>
      </div>}
    </div>
    <div className="filter-buttons">
      <Button type="button" variant="outline" onClick={()=>setDraft({})}>Сбросить</Button>
      <Button type="button" disabled={!!invalid} onClick={()=>apply(draft)}>Применить</Button>
    </div>
  </>
}

export function useVisitSearch() {
  const [query,setQuery]=useState('')
  const [filters,setFilters]=useState({})
  const [page,setPage]=useState(1)
  return {query,filters,page,setPage,active:!!query.trim()||!!Object.keys(filters).length,
    search:value=>{setQuery(value);setPage(1)},
    apply:values=>{setFilters(values);setPage(1)}}
}

export function VisitToolbar({search,mode,children}) {
  const [open,setOpen]=useState(false)
  const {kind,status,assignment,start,end}=search.filters
  const labels=[types[kind],visitStates[status],drivers[assignment],start&&'С '+date(start),end&&'По '+date(end)].filter(Boolean)
  const stops=mode==='stops'
  const mobile=useIsMobile()
  const label=stops?'Поиск остановок':mode==='day'?'Поиск по маршрутам':'Поиск заявок'
  return <div className="no-print">
    <div className="toolbar visit-toolbar" role="search">
      <SearchBox label={label}
        placeholder={mobile?label:stops?'Клиника, адрес, контакт или код':'Клиника, адрес, курьер или № наряда'}
        maxLength={160} value={search.query} onChange={e=>search.search(e.target.value)}/>
      <FilterPopover open={open} onOpenChange={setOpen}>
        {open&&<VisitFilters mode={mode} filters={search.filters} apply={next=>{search.apply(next);setOpen(false)}}/>}
      </FilterPopover>
      {children}
    </div>
    {!!labels.length&&<div className="registry-results">
      <span>{labels.join(' · ')}</span>
      <Button type="button" size="sm" variant="link" onClick={()=>search.apply({})}>Сбросить фильтры</Button>
    </div>}
  </div>
}
