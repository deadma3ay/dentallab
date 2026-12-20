import { createContext, useContext, useCallback, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Settings as Gear, RotateCcw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { mergeOrder, moveColumn, useColumnDrag, useTableOrder } from './column-order'
import { fitColumns, measureColumns, numericColumn } from './column-fit'

export const ColumnScope=createContext('')
export const ColumnView=createContext(null)
const clamp=n=>Math.max(64,Math.min(960,Math.round(n)))
const clean=s=>s.trim().replace(/\s+/g,' ')
function readSettings(key) {
  try {
    const value=JSON.parse(localStorage.getItem(key))
    return {hidden:Array.isArray(value?.hidden)?value.hidden:[],widths:value?.widths??{},fit:value?.fit===true,
      order:Array.isArray(value?.order)?value.order.filter(k=>typeof k==='string'):[]}
  } catch {return {hidden:[],widths:{},order:[]}}
}

function headings(table) {
  const names=new Map()
  const cells=Array.from(table?.tHead?.rows[0]?.cells??[])
  cells.sort((a,b)=>Number(a.dataset.columnSource)-Number(b.dataset.columnSource))
  return cells.map((cell,index)=>{
    const label=clean(cell.textContent)||cell.getAttribute('aria-label')||cell.querySelector('[aria-label]')?.getAttribute('aria-label')||
      (index===cells.length-1?'Действия':'Столбец '+(index+1))
    const count=(names.get(label)??0)+1
    names.set(label,count)
    return {cell,index,required:cell.hasAttribute('data-required'),fixedWidth:Number(cell.dataset.fixedWidth)||0,label:count===1?label:label+' ('+count+')',key:label+'#'+count}
  })
}

function localTableTools(table) {
  let sibling=table.parentElement.previousElementSibling
  while (sibling) {
    if (sibling.matches('[data-slot="table-container"]')||sibling.querySelector('[data-slot="table-container"]')) break
    const slot=sibling.matches('[data-table-toolbar]')&&sibling.querySelector(':scope > [data-table-columns]')
    if (slot) return slot
    sibling=sibling.previousElementSibling
  }
  return null
}

// Reconcile responsive columns by name. Do not retain row data in preferences.
export function ColumnTools({table,revision,scopeName,id,setOrder}) {
  const scope=useContext(ColumnScope)
  const [layout,setLayout]=useState(null)
  useLayoutEffect(()=>{
    if (!scope||!table) return
    let measured=false,previousWidth,previousCards
    const resize=()=>{
      const available=table.parentElement.clientWidth
      const cards=!table.tHead||getComputedStyle(table.tHead).display==='none'||getComputedStyle(table).display!=='table'
      table.toggleAttribute('data-column-settings-cards',cards)
      if (measured&&previousWidth===available&&previousCards===cards) return
      measured=true
      previousWidth=available
      previousCards=cards
      const columns=headings(table)
      if (!columns.length) {setLayout(null);return}
      const key='dental:columns:1:'+scope+':'+(scopeName||table.getAttribute('aria-label')||columns.map(c=>c.key).join('|'))
      if (!cards) measureColumns(table,columns)
      const slot=localTableTools(table)??(table.classList.contains('register-table')?table.closest('[data-register]')?.querySelector('[data-register-columns]'):
        table.closest('.journal-grid')?table.closest('.journal-list')?.querySelector('[data-journal-columns]'):
        table.classList.contains('office-orders')?table.closest('.panel')?.querySelector('[data-order-columns]'):
        table.classList.contains('supplier-register')?table.closest('.supplier-panel')?.querySelector('[data-supplier-columns]'):
        table.classList.contains('stock-register')?table.closest('.panel')?.querySelector('[data-stock-columns]'):
        table.classList.contains('price-list')?table.closest('.price-panel')?.querySelector('[data-price-columns]'):
        table.classList.contains('preview-lines')?table.closest('.quick-positions')?.querySelector('[data-document-columns]'):
        table.matches('.tech-queue,.team-workload')?table.closest('.panel')?.querySelector('[data-production-columns]'):
        table.closest('.clinic-directory')?.querySelector('[data-clinic-columns]'))
      setLayout(prev=>prev?.key===key&&prev.available===available&&prev.cards===cards&&prev.slot===slot&&prev.columns.length===columns.length&&
        columns.every((c,i)=>['cell','key','heading','content','controls','required','fixedWidth'].every(k=>c[k]===prev.columns[i][k]))?
        prev:{columns,key,cards,slot,available})
    }
    resize()
    const watch=new ResizeObserver(resize)
    watch.observe(table.parentElement)
    if (table.tHead) watch.observe(table.tHead)
    return ()=>watch.disconnect()
  },[scope,table,revision,scopeName])
  if (!layout||!table||!scope) return null
  return <Settings key={layout.key} table={table} layout={layout} id={id} setOrder={setOrder}/>
}

const noDrag=[]

function Settings({table,layout,id,setOrder}) {
  const {columns:source,cards,key,slot,available}=layout
  const [settings,setSettings]=useState(()=>readSettings(key))
  const order=useMemo(()=>{
    const fixed=source.filter(c=>c.fixedWidth).map(c=>c.key)
    const movable=source.filter(c=>!c.fixedWidth).map(c=>c.key)
    return [...fixed,...mergeOrder(settings.order.filter(key=>!fixed.includes(key)),movable)]
  },[settings.order,source])
  const columns=useMemo(()=>{
    if (cards) return source
    const byKey=new Map(source.map(c=>[c.key,c]))
    return order.map(k=>byKey.get(k)).filter(Boolean)
  },[cards,order,source])
  useTableOrder(setOrder,columns,cards)
  const view=useContext(ColumnView)
  // The journal can also show optional columns. Show only options granted to this role.
  const optional=view?.optional??[]
  const choices=(optional.length?[
    ...columns.filter(c=>!optional.includes(c.label)),
    ...optional.map(label=>columns.find(c=>c.label===label)??{label,key:label+'#1'}),
  ]:columns).filter(c=>!c.fixedWidth)
  const [open,setOpen]=useState(false)
  const [lost,setLost]=useState(false)
  const drag=useRef(null)
  const latest=useRef(settings)
  const visible=useMemo(()=>{
    const shown=columns.filter(c=>c.required||!settings.hidden.includes(c.key))
    return shown.length?shown:[columns[0]]
  },[columns,settings.hidden])
  const visibleKeys=new Set(visible.map(c=>c.key))
  const width=c=>c.fixedWidth||(Number.isFinite(settings.widths[c.key])?Math.max(c.required?128:64,clamp(settings.widths[c.key])):null)
  const custom=visible.filter(c=>!c.fixedWidth&&width(c))
  const selector='[data-column-grid="'+id+'"]'
  const head=c=>selector+' > thead > tr > th:nth-child('+(columns.indexOf(c)+1)+')'
  const last=visible.at(-1)
  const rules=[]
  for (const [i,c] of columns.entries()) {
    const cells=selector+' > :is(thead,tbody,tfoot) > tr > :nth-child('+(i+1)+'):not([colspan])'
    if (!visibleKeys.has(c.key)) {rules.push(cells+'{display:none!important}');continue}
    if (cards) continue
    const right=c.cell.classList.contains('text-right')||numericColumn(c.label)||c.label==='Действия'
    if (right) rules.push(cells+'{text-align:right;font-variant-numeric:proportional-nums}')
    if (i!==0&&c===visible[0]) rules.push(cells+'{padding-left:20px}')
    if (c===last&&i!==columns.length-1) rules.push(cells+'{padding-right:20px}')

  }
  if (!cards&&available&&(slot||settings.fit||custom.length||visible.length<columns.length)) {
    const {size,widths}=fitColumns(visible,available,width)
    rules.push(selector+'{table-layout:fixed!important;width:'+size+'px!important;min-width:0!important}')
    rules.push(selector+' > :is(tbody,thead,tfoot) > tr > :is(td,th){overflow-wrap:anywhere;max-width:none!important}')
    if (!table.classList.contains('journal-compact')) rules.push(selector+' > :is(tbody,thead,tfoot) > tr > :is(td,th){white-space:normal!important}')
    for (const c of visible) rules.push(head(c)+'{width:'+widths.get(c)+'px!important}')
  }
  const save=useCallback((next,persist=true)=>{
    latest.current=next
    setSettings(next)
    if (!persist) return
    try {
      if (!next.fit&&!next.order.length&&!next.hidden.length&&!Object.keys(next.widths).length) localStorage.removeItem(key)
      else localStorage.setItem(key,JSON.stringify(next))
      setLost(false)
    } catch {setLost(true)}
  },[key])
  const move=useCallback((from,to,after)=>{
    const next=moveColumn(order,from.key,to.key,after)
    const shown=next.filter(k=>visible.some(c=>c.key===k))
    if (visible.every((c,i)=>c.key===shown[i])) return
    const standard=next.length===source.length&&source.every((c,i)=>c.key===next[i])
    save({...latest.current,order:standard?[]:next})
  },[order,source,visible,save])
  const draggable=useMemo(()=>visible.filter(c=>!c.fixedWidth),[visible])
  useColumnDrag(table,cards?noDrag:draggable,move,drag)
  function toggle(c) {
    if (optional.includes(c.label)) {
      if (visibleKeys.has(c.key)&&visible.length===1) return
      view.toggle(c.label)
      return
    }
    const hidden=new Set(settings.hidden)
    if (visibleKeys.has(c.key)) {
      if (visible.length===1) return
      hidden.add(c.key)
    } else {
      for (const item of visible) if (!item.required) hidden.delete(item.key)
      hidden.delete(c.key)
    }
    save({...settings,hidden:[...hidden]})
  }
  function resize(c,n,commit=true) {
    // Keep preceding borders in place while dragging a middle or last column.
    const widths={...(drag.current?.base??latest.current.widths)}
    if (n==null) delete widths[c.key]
    else widths[c.key]=clamp(n)
    save({...latest.current,widths},commit)
  }
  function finish(e,cancel=false) {
    const start=drag.current
    if (!start||e.pointerId!==start.id) return
    drag.current=null
    save(cancel?start.original:latest.current)
  }
  const menu=<Popover open={open} onOpenChange={setOpen}>
    <PopoverTrigger asChild>
      <Button type="button" size="icon" variant="outline" className="column-trigger no-print"
        onPointerDown={event=>event.stopPropagation()} onClick={event=>event.stopPropagation()}
        title={'Настроить столбцы'+(table.getAttribute('aria-label')?' · '+table.getAttribute('aria-label'):'')} aria-label="Столбцы">
        <Gear/>
      </Button>
    </PopoverTrigger>
    <PopoverContent align="end" aria-label="Столбцы таблицы" collisionPadding={12}
      className="flex max-h-[var(--radix-popover-content-available-height)] w-[min(21rem,calc(100vw-24px))] flex-col overflow-y-auto p-0"
      onClick={e=>e.stopPropagation()}>
      <div className="flex items-center justify-between gap-2 border-b px-4 py-3">
        <h3 className="font-semibold">Столбцы</h3>
        {!cards&&<span className="text-xs text-muted-foreground">Ширина, px</span>}
      </div>
      <div className="min-h-16 max-h-[min(48dvh,26rem)] overflow-y-auto px-4 py-1">
        {!cards&&<div className="border-b py-2.5">
          <Button type="button" size="sm" variant="outline" onClick={()=>save({...settings,widths:{},fit:true})}>Автоподбор ширины</Button>
          {visible.length>1&&<p className="mt-2 text-xs text-muted-foreground">Чтобы поменять столбцы местами, перетащите заголовок в таблице.</p>}
        </div>}
        {view&&<div className="flex flex-wrap gap-2 border-b py-2" role="group" aria-label="Плотность строк">
          {['normal','compact'].map(density=><Button key={density} size="sm" type="button"
            variant={view.density===density?'secondary':'outline'} aria-pressed={view.density===density}
            onClick={()=>{view.setDensity(density);setOpen(false)}}>
            {density==='compact'?'Компактная':'Обычная'}
          </Button>)}
        </div>}
        {choices.map(c=><div key={c.key} className="flex min-h-11 items-center gap-3">
          <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-2.5 py-2 text-sm [overflow-wrap:anywhere]">
            <Checkbox checked={visibleKeys.has(c.key)} disabled={c.required||visibleKeys.has(c.key)&&visible.length===1} onCheckedChange={()=>toggle(c)}/>
            {c.label}
          </label>
          {!cards&&<WidthInput label={c.label} value={width(c)} active={visibleKeys.has(c.key)} change={n=>resize(c,n)}/>}
        </div>)}
      </div>
      {lost&&<p role="status" className="px-4 pb-3 text-xs">Браузер не сохранил настройки. Они действуют до обновления.</p>}
      <div className="flex items-center gap-2 border-t p-3">
        <Button type="button" size="sm" variant="outline" onClick={()=>{view?.reset();save({hidden:[],widths:{},order:[]})}}><RotateCcw/>Сбросить</Button>
        <Button type="button" size="sm" onClick={()=>setOpen(false)}>Готово</Button>
      </div>
    </PopoverContent>
  </Popover>
  return <>
    <style media="screen">{rules.join('\n')}</style>
    {slot?createPortal(menu,slot):
      <div className="flex items-center justify-end gap-3 px-5 py-2 no-print">
        {table.getAttribute('aria-label')&&<span className="mr-auto text-sm font-medium">{table.getAttribute('aria-label')}</span>}
        {menu}
      </div>}
    {!cards&&visible.map(c=>createPortal(<span role="separator" aria-orientation="vertical" aria-label={'Ширина · '+c.label}
      className="column-grip no-print" title="Потяните за границу. Двойной щелчок вернёт исходную ширину."
      onClick={e=>{e.preventDefault();e.stopPropagation()}}
      onDoubleClick={e=>{e.stopPropagation();resize(c,null)}}
      onPointerDown={e=>{
        if(e.button!==0||drag.current) return
        e.preventDefault();e.stopPropagation()
        e.currentTarget.setPointerCapture(e.pointerId)
        const base={...latest.current.widths}
        for (const before of visible) {
          if (before===c) break
          base[before.key]=clamp(before.cell.getBoundingClientRect().width)
        }
        drag.current={id:e.pointerId,x:e.clientX,width:c.cell.getBoundingClientRect().width,original:latest.current,base}
      }}
      onPointerMove={e=>{
        const start=drag.current
        if(start&&start.id===e.pointerId) resize(c,start.width+e.clientX-start.x,false)
      }}
      onPointerUp={finish} onPointerCancel={e=>finish(e,true)} onLostPointerCapture={finish}
    />,c.cell,c.key))}
  </>
}

function WidthInput({label,value,active,change}) {
  const [draft,setDraft]=useState(null)
  return <input type="number" min={64} max={960} inputMode="numeric" placeholder="Авто" disabled={!active}
    aria-label={'Ширина · '+label} className="h-9 w-[5.5rem] rounded-lg border bg-background px-2 text-sm proportional-nums disabled:opacity-40"
    value={draft??value??''} onChange={event=>setDraft(event.target.value)} onBlur={()=>{
      if(draft!==null) change(draft===''?null:Number(draft))
      setDraft(null)
    }} onKeyDown={event=>{
      if(event.key==='Enter'){event.preventDefault();event.currentTarget.blur()}
    }}/>
}
