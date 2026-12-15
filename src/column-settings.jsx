import { createContext, useContext, useCallback, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Columns3, RotateCcw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { mergeOrder, moveColumn, useColumnDrag, useTableOrder } from './column-order'

export const ColumnScope=createContext('')
export const ColumnView=createContext(null)
const clamp=n=>Math.max(64,Math.min(960,Math.round(n)))
const clean=s=>s.trim().replace(/\s+/g,' ')
function readSettings(key) {
  try {
    const value=JSON.parse(localStorage.getItem(key))
    return {hidden:Array.isArray(value?.hidden)?value.hidden:[],widths:value?.widths??{},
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
    return {cell,index,label:count===1?label:label+' ('+count+')',key:label+'#'+count}
  })
}

// Observe only the heading and table dimensions. Rows, prices and patient data
// do not enter the preference store. Reconcile responsive columns by name.
export function ColumnTools({table,revision,scopeName,id,setOrder}) {
  const scope=useContext(ColumnScope)
  const [layout,setLayout]=useState(null)
  useLayoutEffect(()=>{
    if (!scope||!table) return
    const resize=()=>{
      const columns=headings(table)
      if (!columns.length) {setLayout(null);return}
      const key='dental:columns:1:'+scope+':'+(scopeName||table.getAttribute('aria-label')||columns.map(c=>c.key).join('|'))
      const cards=getComputedStyle(table.tHead).display==='none'||getComputedStyle(table).display!=='table'
      const slot=table.closest('.journal-grid')?table.closest('.journal-list')?.querySelector('[data-journal-columns]'):
        table.classList.contains('office-orders')?table.closest('.panel')?.querySelector('[data-order-columns]'):
        table.classList.contains('stock-register')?table.closest('[data-slot="tabs"]')?.querySelector('[data-stock-columns]'):null
      setLayout(prev=>prev?.key===key&&prev.cards===cards&&prev.slot===slot&&prev.columns.length===columns.length&&
        columns.every((c,i)=>c.cell===prev.columns[i].cell&&c.key===prev.columns[i].key)?prev:{columns,key,cards,slot})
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
  const {columns:source,cards,key,slot}=layout
  const [settings,setSettings]=useState(()=>readSettings(key))
  const order=useMemo(()=>mergeOrder(settings.order,source.map(c=>c.key)),[settings.order,source])
  const columns=useMemo(()=>{
    if (cards) return source
    const byKey=new Map(source.map(c=>[c.key,c]))
    return order.map(k=>byKey.get(k)).filter(Boolean)
  },[cards,order,source])
  useTableOrder(setOrder,columns,cards)
  const view=useContext(ColumnView)
  // The journal can also show optional columns. Show only options granted to this role.
  const optional=view?.optional??[]
  const choices=optional.length?[
    ...columns.filter(c=>!optional.includes(c.label)),
    ...optional.map(label=>columns.find(c=>c.label===label)??{label,key:label+'#1'}),
  ]:columns
  const [open,setOpen]=useState(false)
  const [lost,setLost]=useState(false)
  const drag=useRef(null)
  const latest=useRef(settings)
  const visible=useMemo(()=>{
    const shown=columns.filter(c=>!settings.hidden.includes(c.key))
    return shown.length?shown:[columns[0]]
  },[columns,settings.hidden])
  const visibleKeys=new Set(visible.map(c=>c.key))
  const width=c=>Number.isFinite(settings.widths[c.key])?clamp(settings.widths[c.key]):null
  const custom=visible.filter(width)
  const selector='[data-column-grid="'+id+'"]'
  const head=c=>selector+' > thead > tr > th:nth-child('+(columns.indexOf(c)+1)+')'
  const last=visible.at(-1)
  const useHeader=!cards&&!slot
  const rules=[]
  for (const c of columns) {
    if (!visibleKeys.has(c.key))
      rules.push(selector+' > :is(thead,tbody,tfoot) > tr > :nth-child('+(columns.indexOf(c)+1)+'):not([colspan]){display:none!important}')
  }
  if (useHeader) rules.push(head(last)+'{padding-right:46px!important;white-space:normal;overflow-wrap:anywhere}')
  if (!cards&&columns[0]!==visible[0]) rules.push(selector+' > :is(thead,tbody) > tr > :nth-child('+(columns.indexOf(visible[0])+1)+'):not([colspan]){padding-left:20px}')

  if (!cards&&custom.length) {
    const fixed=custom.reduce((sum,c)=>sum+width(c),0)
    const free=visible.length-custom.length
    const size=free?'100%':fixed+'px'
    rules.push(selector+'{table-layout:fixed!important;width:'+size+'!important;min-width:'+(fixed+free*96)+'px!important}')
    rules.push(selector+' > :is(tbody,thead,tfoot) > tr > :is(td,th){white-space:normal!important;overflow-wrap:anywhere;max-width:none!important}')
    for (const c of visible) rules.push(head(c)+'{width:'+(width(c)?width(c)+'px':'auto')+'!important}')
  }
  const save=useCallback((next,persist=true)=>{
    latest.current=next
    setSettings(next)
    if (!persist) return
    try {
      if (!next.order.length&&!next.hidden.length&&!Object.keys(next.widths).length) localStorage.removeItem(key)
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
  useColumnDrag(table,cards?noDrag:visible,move,drag)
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
      for (const item of visible) hidden.delete(item.key)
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
      <Button type="button" size={slot?'default':'icon-sm'} variant={slot?'outline':'ghost'} className="column-trigger no-print"
        title="Настроить столбцы" aria-label="Столбцы">
        <Columns3/>{slot&&<span className="hidden xl:inline">Столбцы</span>}
      </Button>
    </PopoverTrigger>
    <PopoverContent align="end" aria-label="Столбцы таблицы" collisionPadding={12} className="w-[min(21rem,calc(100vw-24px))] p-0" onClick={e=>e.stopPropagation()}>
      <div className="flex items-center justify-between gap-2 border-b px-4 py-3">
        <h3 className="font-semibold">Столбцы</h3>
        {!cards&&<span className="text-xs text-muted-foreground">Ширина, px</span>}
      </div>
      <div className="max-h-[min(48dvh,26rem)] overflow-y-auto px-4 py-1">
        {!cards&&visible.length>1&&<p className="border-b py-2.5 text-xs text-muted-foreground">Чтобы поменять столбцы местами, перетащите заголовок в таблице.</p>}
        {view&&<div className="flex flex-wrap gap-2 border-b py-2" role="group" aria-label="Плотность строк">
          {['normal','compact'].map(density=><Button key={density} size="sm" type="button"
            variant={view.density===density?'secondary':'outline'} aria-pressed={view.density===density}
            onClick={()=>{view.setDensity(density);setOpen(false)}}>
            {density==='compact'?'Компактная':'Обычная'}
          </Button>)}
        </div>}
        {choices.map(c=><div key={c.key} className="flex min-h-11 items-center gap-3">
          <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-2.5 py-2 text-sm [overflow-wrap:anywhere]">
            <Checkbox checked={visibleKeys.has(c.key)} disabled={visibleKeys.has(c.key)&&visible.length===1} onCheckedChange={()=>toggle(c)}/>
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
    {slot?createPortal(menu,slot):<div className={cards?'flex justify-end px-3 py-1 no-print':'column-control no-print'}>{menu}</div>}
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
    aria-label={'Ширина · '+label} className="h-9 w-[5.5rem] rounded-lg border bg-background px-2 text-sm tabular-nums disabled:opacity-40"
    value={draft??value??''} onChange={event=>setDraft(event.target.value)} onBlur={()=>{
      if(draft!==null) change(draft===''?null:Number(draft))
      setDraft(null)
    }} onKeyDown={event=>{
      if(event.key==='Enter'){event.preventDefault();event.currentTarget.blur()}
    }}/>
}
