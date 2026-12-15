import { useEffect, useState } from 'react'
import { SlidersHorizontal } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Choice, Field, FilterGroup, Problem, SearchBox } from './ui'
import { useQuery } from './api'

const availability=[['all','Все'],['active','Действующие'],['archive','Архив']]
const plans=[['all','Все'],['auto','Автоматически'],['manual','Вручную']]
const shapes=[['all','Все'],['single','Отдельные изделия'],['bridge','Мост'],['model','Модель'],['kit','Комплект'],['repair','Ремонт'],['ask','Выбор в наряде']]
export const defaultPrices={availability:'all',plan:'all',shape:'all',unit:'',material:'',min_price:'',max_price:''}
const options=values=>[['','Все'],...(values||[]).map(value=>[value,value])]

function PriceFilters({search,applied,apply}) {
  const [draft,setDraft]=useState(applied)
  const [prices,setPrices]=useState([draft.min_price,draft.max_price])
  useEffect(()=>{
    const timer=setTimeout(()=>setPrices([draft.min_price,draft.max_price]),220)
    return ()=>clearTimeout(timer)
  },[draft.min_price,draft.max_price])
  const params={...search.params,...draft,min_price:prices[0],max_price:prices[1],page:1,preview:'1'}
  const preview=useQuery('catalog',params)
  const typing=prices[0]!==draft.min_price||prices[1]!==draft.max_price
  const ready=!typing&&preview.dataKey===JSON.stringify(params)&&!search.pending
  const change=field=>value=>setDraft(prev=>({...prev,[field]:value}))
  return <SheetContent side="right" className="doc-filters w-full sm:max-w-sm">
    <SheetHeader><SheetTitle>Фильтры</SheetTitle><SheetDescription>Прайс лаборатории</SheetDescription></SheetHeader>
    <div className="filters-body">
      <Choice label="Материал" options={options(search.state.data?.materials)} value={draft.material} onValueChange={change('material')}/>
      <div className="grid grid-cols-2 gap-3">
        <Field label="Цена от, ₽" inputMode="decimal" maxLength={11} value={draft.min_price} onChange={e=>change('min_price')(e.target.value)}/>
        <Field label="Цена до, ₽" inputMode="decimal" maxLength={11} value={draft.max_price} onChange={e=>change('max_price')(e.target.value)}/>
      </div>
      <Choice label="Конструкция" options={shapes} value={draft.shape} onValueChange={change('shape')}/>
      <Choice label="Единица измерения" options={options(search.state.data?.units)} value={draft.unit} onValueChange={change('unit')}/>
      <div>
        <FilterGroup label="План производства" values={plans} value={draft.plan} onChange={change('plan')}/>
        <p className="mt-2 text-sm text-muted-foreground">Если операции заданы в прайсе, Dental создаст задания при приёмке наряда. Иначе их нужно добавить вручную.</p>
      </div>
    </div>
    <SheetFooter>
      {!typing&&<Problem>{preview.error}</Problem>}
      <Button variant="outline" onClick={()=>setDraft({...defaultPrices,availability:applied.availability})}>Сбросить</Button>
      <Button disabled={!ready} onClick={()=>apply(draft)}>{ready?'Показать · '+preview.data.count:'Показать'}</Button>
    </SheetFooter>
  </SheetContent>
}

export function PriceToolbar({owner,search,filters,apply}) {
  const [open,setOpen]=useState(false)
  const {plan,shape,unit,material,min_price:low,max_price:high}=filters
  const chips=[material,unit,shape!=='all'&&shapes.find(([k])=>k===shape)[1],
    plan!=='all'&&(plan==='auto'?'План автоматически':'План вручную'),low&&'От '+low+' ₽',high&&'До '+high+' ₽'].filter(Boolean)
  const data=search.state.data
  return <>
    <div className="registry-toolbar stock-toolbar">
      {owner&&<Tabs value={filters.availability} onValueChange={value=>apply({...filters,availability:value})}>
        <TabsList className="line-tabs" aria-label="Позиции прайса">
          {availability.map(([key,label])=><TabsTrigger key={key} value={key}>{label}</TabsTrigger>)}
        </TabsList>
      </Tabs>}
      <div className="registry-tools">
        <SearchBox label="Поиск в каталоге" placeholder="Работа, артикул или материал" maxLength={100}
          value={search.query} onChange={e=>search.setQuery(e.target.value)}/>
        <Sheet open={open} onOpenChange={setOpen}>
          <SheetTrigger asChild><Button variant="outline"><SlidersHorizontal/>Фильтры</Button></SheetTrigger>
          {open&&<PriceFilters search={search} applied={filters} apply={next=>{apply(next);setOpen(false)}}/>}
        </Sheet>
        <span data-price-columns="" className="empty:hidden"/>
      </div>
    </div>
    {(search.query||chips.length>0||filters.availability!=='all')&&<div className="registry-results">
      <span role="status">{search.pending?'Ищем…':data&&'Найдено '+data.count+' из '+data.total}</span>
      {chips.map((chip,i)=><Badge key={i} variant="secondary" className="max-w-full whitespace-normal break-all">{chip}</Badge>)}
      <Button size="sm" variant="ghost" onClick={()=>{search.setQuery('');apply(defaultPrices)}}>Сбросить фильтры</Button>
    </div>}
  </>
}
