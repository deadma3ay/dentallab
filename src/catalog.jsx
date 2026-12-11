import { useEffect, useId, useState } from 'react'
import { Archive, ArchiveRestore, ChevronLeft, ChevronRight, ListPlus, Package, Pencil, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api, useMutation, useQuery } from './api'
import { ProductionTemplate } from './production'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, fields, rub } from './ui'

function useCatalogSearch(active) {
  const [query,setQuery] = useState('')
  const [page,setPage] = useState(1)
  const [committed,setCommitted] = useState('')
  useEffect(()=>{
    const timer=setTimeout(()=>{setCommitted(query.trim());setPage(1)},200)
    return ()=>clearTimeout(timer)
  },[query])
  const state=useQuery('catalog',{active:active?'1':'0',q:committed,page})
  return {query,setQuery,page,setPage,state}
}

function CatalogSearch({ search, className }) {
  return <Input className={className} type="search" aria-label="Поиск в каталоге" placeholder="Наименование или артикул"
    value={search.query} onChange={event=>search.setQuery(event.target.value)} />
}

function CatalogPages({ search, count }) {
  if (count<=30) return null
  const {page,setPage} = search
  return <div className="flex items-center justify-between gap-2 px-4 py-2 text-sm text-muted-foreground">
    <span>{(page-1)*30+1}–{Math.min(page*30,count)} из {count}</span>
    <div className="flex gap-2">
      <Button type="button" size="icon-sm" variant="outline" aria-label="Предыдущая страница" disabled={page<=1} onClick={()=>setPage(page-1)}><ChevronLeft /></Button>
      <Button type="button" size="icon-sm" variant="outline" aria-label="Следующая страница" disabled={page*30>=count} onClick={()=>setPage(page+1)}><ChevronRight /></Button>
    </div>
  </div>
}

export function Catalog({ csrf }) {
  const search=useCatalogSearch(false)
  const mutation=useMutation(csrf)
  return <>
    <Heading title="Каталог" description="Конструкции и цены для новых заказов">
      <Button asChild size="lg"><a href="#/catalog/new"><Plus />Добавить позицию</a></Button>
    </Heading>
    <Problem>{mutation.error}</Problem>
    <section className="panel" aria-label="Каталог позиций">
      <div className="border-b px-5 py-3"><CatalogSearch search={search} className="max-w-[420px]" /></div>
      <Result state={search.state}>{data=><>
        {data.rows.length?<Table aria-label="Позиции каталога" className="min-w-[530px]">
          <TableHeader><TableRow><TableHead>Наименование</TableHead><TableHead>Артикул</TableHead>
            <TableHead>Ед.</TableHead><TableHead className="text-right">Цена</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
          <TableBody>{data.rows.map(item=><TableRow key={item.id}>
            <TableCell><a className="table-link" href={'#/catalog/'+item.id}>{item.name}</a>
              {!item.active&&<Badge variant="outline" className="ml-2">Архив</Badge>}
              {item.material&&<div className="mt-1 text-xs text-muted-foreground">{item.material}</div>}</TableCell>
            <TableCell>{item.sku}</TableCell><TableCell>{item.unit}</TableCell><TableCell className="fin-value text-right">{rub(item.price)}</TableCell>
            <TableCell className="text-right"><Actions label={'Действия '+item.sku} disabled={mutation.pending} items={[
              {text:'Редактировать',href:'#/catalog/'+item.id,icon:Pencil},
              {text:item.active?'В архив':'Восстановить',icon:item.active?Archive:ArchiveRestore,
                onSelect:()=>mutation.send('catalog-active',{id:item.id,active:!item.active},search.state.refresh)},
            ]} /></TableCell>
          </TableRow>)}</TableBody>
        </Table>:<Empty icon={Package} title={search.query?'Ничего не найдено':'Каталог пуст'} />}
        <CatalogPages search={search} count={data.count} />
      </>}</Result>
    </section>
  </>
}

export function CatalogEditor({ id, csrf }) {
  const state=useQuery(id ? 'catalog' : 'session',id ? {id} : {})
  return <>
    <Heading title={id?'Позиция каталога':'Новая позиция'} back="#/catalog" />
    <Result state={state}>{item=><><Card className="max-w-3xl shadow-none">
      <CardHeader><CardTitle>Данные позиции</CardTitle></CardHeader>
      <CardContent><CatalogForm item={id ? item : undefined} csrf={csrf} onSave={()=>{window.location.hash='/catalog'}} /></CardContent>
    </Card>{id&&<ProductionTemplate key={id} item={item} csrf={csrf} />}</>}</Result>
  </>
}

function CatalogForm({ item, csrf, onSave }) {
  const units=useQuery('stock-units')
  const mutation=useMutation(csrf)
  return <Result state={units}>{options=><form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    event.stopPropagation()
    mutation.send('catalog-item',{...fields(event.currentTarget),id:item?.id},onSave)
  }}>
    <Field label="Наименование" name="name" defaultValue={item?.name} required maxLength={120} />
    <div className="grid gap-4 sm:grid-cols-3">
      <Field label="Артикул" name="sku" defaultValue={item?.sku} required maxLength={48} />
      <Choice label="Единица учёта" name="unit" options={options} defaultValue={item?.unit ?? 'шт.'} required />
      <Field label="Цена, ₽" name="price" defaultValue={item ? (item.price/100).toFixed(2) : ''} inputMode="decimal" required />
    </div>
    <Field label="Материал" name="material" defaultValue={item?.material} maxLength={80} />
    <Problem>{mutation.error}</Problem>
    <div className="flex justify-end"><Button type="submit" disabled={mutation.pending}>Сохранить</Button></div>
  </form>}</Result>
}

export function CatalogPicker({ owner, csrf, onAdd, remaining, disabled=false }) {
  const [open,setOpen] = useState(false)
  const [newItem,setNewItem] = useState(false)
  const [selected,setSelected] = useState({})
  const [limit,setLimit] = useState(0)
  const [error,setError] = useState('')
  const count=Object.keys(selected).length
  function changeOpen(next) {
    if (next) { setLimit(remaining()); setSelected({}); setError('') }
    setOpen(next)
  }
  async function add(items) {
    const added = await onAdd(items)
    if (added === false) return
    changeOpen(false)
  }
  return <>
    <Popover open={open} onOpenChange={changeOpen}>
      <PopoverTrigger asChild><Button type="button" variant="outline" disabled={disabled}><ListPlus />Каталог</Button></PopoverTrigger>
      <PopoverContent align="end" sideOffset={4} aria-label="Подбор позиций" className="catalog-picker">
        <CatalogPickerList selected={selected} setSelected={setSelected} limit={limit} />
        <div className="flex flex-wrap items-center justify-between gap-2 border-t p-2">
          {owner?<Button type="button" variant="ghost" size="sm" onClick={()=>{setOpen(false);setNewItem(true)}}><Plus />Добавить в каталог</Button>:<span />}
          <Button type="button" size="sm" disabled={!count || disabled} onClick={()=>add(Object.values(selected))}>
            Добавить в заказ{count?' · '+count:''}
          </Button>
        </div>
      </PopoverContent>
    </Popover>
    {owner && <Dialog open={newItem} onOpenChange={setNewItem}>
      {newItem && <DialogContent>
        <DialogHeader><DialogTitle>Новая позиция каталога</DialogTitle><DialogDescription>Укажите артикул, единицу и цену.</DialogDescription></DialogHeader>
        <CatalogForm csrf={csrf} onSave={async result=>{
          try {
            const item=await api('catalog',{id:result.id})
            setLimit(remaining())
            setSelected({...selected,[item.id]:item})
            setNewItem(false)
            setOpen(true)
          } catch (failure) { setError(failure.message) }
        }} />
        <Problem>{error}</Problem>
      </DialogContent>}
    </Dialog>}
  </>
}

function CatalogPickerList({ selected,setSelected,limit }) {
  const search=useCatalogSearch(true)
  const baseId=useId()
  const count=Object.keys(selected).length
  return <>
    <div className="p-2"><CatalogSearch search={search} /></div>
    <div className="max-h-80 overflow-y-auto">
      <Result state={search.state}>{data=>data.rows.length?<ul className="divide-y">
        {data.rows.map(item=>{
          const checked=Boolean(selected[item.id])
          const id=baseId+item.id
          return <li className="flex items-center gap-3 px-3 py-2.5 hover:bg-muted" key={item.id}>
            <Checkbox id={id} checked={checked} disabled={!checked&&count>=limit} aria-label={'Выбрать '+item.name}
              onCheckedChange={next=>setSelected(current=>{
                const updated={...current}
                if (next) updated[item.id]=item
                else delete updated[item.id]
                return updated
              })} />
            <label htmlFor={id} className="min-w-0 flex-1 cursor-pointer text-sm">
              <span className="block font-medium">{item.name}</span>
              <span className="block text-xs text-muted-foreground">{item.sku} · {rub(item.price)} / {item.unit}</span>
            </label>
          </li>
        })}
      </ul>:<Empty icon={Package} title={search.query?'Ничего не найдено':'Каталог пока пуст'} />}</Result>
    </div>
    <CatalogPages search={search} count={search.state.data?.count ?? 0} />
  </>
}
