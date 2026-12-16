import { FilterPopover } from './ui'
import { useEffect, useState } from 'react'
import { estimateLabel, usageLabel } from './consumption-source'
import { Ban, Boxes, CircleCheck, ClipboardCheck, PackageCheck, Pencil, Plus, ShoppingCart, SearchX, Trash2, Undo2 } from 'lucide-react'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { changeSupplySearch, supplyMatch, supplyRoute } from './supply-search'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { HistorySummary, Actions, Choice, Empty, Field, FilterGroup, SearchBox, Heading, Problem, Result, date, fields, rub } from './ui'
import { MaterialVendors, ProcurementOverview, PurchaseReturnDialog, SupplierRegister, usePurchaseRegister } from './procurement'
import { blankLot, receiptLine, ReceiptLots, StockLotFields, WaybillFields } from './stock-lot-fields'
import { PrintLabels, lotTag } from './labels'
import { asMaterialLine, ProductionMaterialForm } from './material-options'
import { deficit, outstanding, supplies } from './task-status'
import { supplyTiming } from './order-team'
import { SupplySwitch } from './supply-switch'
import { StockPurchase, useStockCart } from './stock-purchase'
import { StockCountFields, StockCountInfo, StockCountTools, countedRow, useStockCount } from './stock-count'

const qtyFormatter = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
export const quantity = value => qtyFormatter.format(Number(value)/1000)
const movementNames={opening:'Начальный остаток',receipt:'Приход',reserve:'Резерв',release:'Снятие резерва',consume:'Списание',purchase:'Приёмка закупки',
  usage_return:'Возврат из расхода',count_in:'Инвентаризация · излишек',count_out:'Инвентаризация · недостача',waste:'Брак',
  supplier_return:'Возврат поставщику',reversal_in:'Отмена выбытия',reversal_out:'Отмена прихода'}
const movementDestinations={opening:'На склад',receipt:'На склад',reserve:'В резерв заказа',release:'На склад',consume:'В производство',
  purchase:'На склад',count_in:'На склад',count_out:'Недостача',waste:'Брак',supplier_return:'Поставщику',
  usage_return:'В исходную партию',reversal_in:'На склад',reversal_out:'Со склада'}
const auditNames={count:'Инвентаризация',waste:'Списать брак',supplier_return:'Возврат поставщику',reverse:'Исправить обратным движением'}
const auditHistoryNames={...auditNames,waste:'Списание брака',reverse:'Обратное движение'}
const available = row => Math.max(0,Number(row.stock)-row.reserved-Number(row.blocked_quantity||0))
const lotName = lot => lot.opening_balance?'Остаток до учёта партий':lot.label||'Партия № '+lot.id

const stockStates=[['all','Все'],['low','Дефицит'],['empty','Нет доступных'],['reserved','В резерве']]
const lotStates=[['all','Все'],['blocked','Заблокированы'],['hold','Карантин'],['expired','Истёк срок']]
const clearStock={state:'all',lots:'all',unit:'all'}

function stockMatches(row,{state,lots,unit}) {
  const free=available(row)
  if (unit!=='all'&&row.unit!==unit) return false
  if (lots==='blocked'&&!(row.blocked_quantity>0)) return false
  if (lots==='hold'&&!(row.quarantined_quantity>0)) return false
  if (lots==='expired'&&!(row.expired_quantity>0)) return false
  return state==='low'?free<row.minimum:state==='empty'?free===0:state==='reserved'?row.reserved>0:true
}

function StockFilters({applied,units,rows,apply}) {
  const [draft,setDraft]=useState(applied)
  const count=rows.filter(row=>stockMatches(row,draft)).length
  return <>
    <div className="filters-body">
      <FilterGroup label="Остаток" value={draft.state} values={stockStates} onChange={state=>setDraft({...draft,state})} />
      <FilterGroup label="Партии" value={draft.lots} values={lotStates} onChange={lots=>setDraft({...draft,lots})} />
      <FilterGroup label="Единица учёта" value={draft.unit} values={units} onChange={unit=>setDraft({...draft,unit})} />
    </div>
    <div className="filter-buttons">
      <Button variant="outline" onClick={()=>setDraft(clearStock)}>Сбросить</Button>
      <Button onClick={()=>apply(draft)}>Показать · {count}</Button>
    </div>
  </>
}

function BlockedStock({row}) {
  if (!(row.blocked_quantity>0)) return '—'
  const hold=Number(row.quarantined_quantity||0)
  const expiry=row.block_expired&&row.expired_quantity>0
  return <>
    {quantity(row.blocked_quantity)} {row.unit}
    <span className="block whitespace-normal text-xs text-muted-foreground">
      {hold>0&&expiry?'Карантин и истёк срок':expiry?'Истёк срок':'Карантин'}
    </span>
  </>
}

function stockSelection(rows,params) {
  const query=params.get('q')||''
  const units=[['all','Все'],...Array.from(new Set(rows.map(r=>r.unit))).sort().map(unit=>[unit,unit])]
  const choice=(list,key)=>list.find(([id])=>id===params.get(key))||list[0]
  const [state]=choice(stockStates,'state')
  const [lots,lotLabel]=choice(lotStates,'lots')
  const [unit]=choice(units,'unit')
  const applied={state,lots,unit}
  const matches=supplyMatch(query)
  const searched=rows.filter(row=>matches(row.name,row.sku))
  const visible=searched.filter(row=>stockMatches(row,applied))
  return {query,units,state,lots,lotLabel,unit,applied,searched,visible}
}

function StockLine({row:source,params,showBlocked,cart,count}) {
  const row=countedRow(source,count)
  const free=available(row)
  const low=free<row.minimum
  const empty=free===0
  const target=Number(row.target)||Number(row.minimum)
  const level=target?Math.min(free/target,1):Number(!empty)
  const status=empty?(row.stock>0?'Нет свободных':'Нет в наличии'):low?'Дефицит':'В наличии'
  const description='Доступно '+quantity(free)+' '+row.unit+(target?' из '+quantity(target)+' '+row.unit+' по плану':' · Целевой остаток не задан')
  return <TableRow className={low||empty?'stock-low':''}>
    <TableCell>{count?<span className="font-semibold">{row.name}</span>:
      <a className="table-link" href={supplyRoute('#/stock/'+row.id,params)}>{row.name}</a>}</TableCell>
    <TableCell data-label="Артикул" className="text-muted-foreground">{row.sku}</TableCell>
    <TableCell data-label="На складе">{count?<StockCountFields row={row} count={count} quantity={quantity}/>:quantity(row.stock)+' '+row.unit}</TableCell>
    <TableCell data-label="В резерве">{quantity(row.reserved)} {row.unit}</TableCell>
    {showBlocked&&<TableCell data-label="Заблокировано"><BlockedStock row={row}/></TableCell>}
    <TableCell data-label="Доступно" className="font-semibold">{quantity(free)} {row.unit}</TableCell>
    <TableCell data-label="Минимум">{quantity(row.minimum)} {row.unit}</TableCell>
    <TableCell data-label="Статус">
      <span className={'text-sm font-medium '+(low||empty?'text-red-700':'text-emerald-800')}>{status}</span>
    </TableCell>
    <TableCell data-label="Запас">
      <progress className="stock-level" value={level} max={1} title={description}
        aria-label={'Запас · '+row.name} aria-valuetext={description}/>
    </TableCell>
    {cart&&<TableCell data-label="Действия" className="text-right stock-actions">
      <Actions label={'Действия · '+row.name} disabled={cart.busy} items={[
        {text:cart.lines.some(x=>x.line.material_id===row.id)?'Изменить в корзине':'Добавить в закупку',icon:ShoppingCart,onSelect:()=>cart.add(row)},
        {text:'Открыть материал',icon:Boxes,href:supplyRoute('#/stock/'+row.id,params)},
      ]}/>
    </TableCell>}
  </TableRow>
}

function StockRegister({rows,params:route,cart,create,count,begin}) {
  const params=count.params||route
  const editing=!!count.params
  const basket=editing?null:cart
  const [open,setOpen]=useState(false)
  const {query,units,state,lots,lotLabel,unit,applied,searched,visible}=stockSelection(rows,params)
  const showBlocked=visible.some(row=>row.blocked_quantity>0)
  const active=query||state!=='all'||lots!=='all'||unit!=='all'
  function change(updates) {
    if (!editing) return changeSupplySearch('#/stock',params,updates)
    count.setParams(new URLSearchParams(supplyRoute('',params,updates)))
  }
  const reset=()=>change({...clearStock,q:''})
  return <>
    <div className="registry-toolbar stock-toolbar stock-tools">
      <div className="registry-tools" role="search">
        <SearchBox label="Найти материал" placeholder="Название или артикул" value={query} maxLength={168}
          onChange={e=>change({q:e.target.value})}/>
        <FilterPopover open={open} onOpenChange={setOpen}>
          {open&&<StockFilters rows={searched} units={units} applied={applied}
            apply={next=>{change(next);setOpen(false)}}/>}
        </FilterPopover>
        <span data-stock-columns="" className="empty:hidden"/>
        {basket&&<StockPurchase cart={basket}/>}
        {begin&&<StockCountTools count={count} params={params} disabled={cart?.busy} begin={begin}/>}
        {create}
      </div>
    </div>
    {basket&&!basket.open&&basket.error&&<div className="px-4 pb-3"><Problem>{basket.error}</Problem></div>}
    {editing&&<StockCountInfo count={count} visible={visible} reset={reset}/>}
    <div>
      {active&&<div className="registry-results">
        <span role="status">Найдено {visible.length} из {rows.length}</span>
        {state!=='all'&&<Badge variant="secondary">{stockStates.find(([id])=>id===state)[1]}</Badge>}
        {lots!=='all'&&<Badge variant="secondary">{lotLabel}</Badge>}
        {unit!=='all'&&<Badge variant="secondary">{unit}</Badge>}
        <Button size="sm" variant="ghost" onClick={reset}>Сбросить фильтры</Button>
      </div>}
      <div className="border-t">
        {!visible.length?<Empty icon={SearchX} title="Материалы не найдены" message="Измените запрос или сбросьте фильтры."/>:
        <Table className="supply-lines stock-register" aria-label="Материалы на складе">
          <TableHeader><TableRow>
            <TableHead data-required={editing||undefined}>Материал</TableHead><TableHead>Артикул</TableHead>
            <TableHead data-required={editing||undefined}>На складе</TableHead><TableHead>В резерве</TableHead>
            {showBlocked&&<TableHead>Заблокировано</TableHead>}
            <TableHead>Доступно</TableHead><TableHead>Минимум</TableHead>
            <TableHead>Статус</TableHead><TableHead>Запас</TableHead>{basket&&<TableHead><span className="sr-only">Действия</span></TableHead>}
          </TableRow></TableHeader>
          <TableBody>{visible.map(row=><StockLine key={row.id} row={row} params={params} showBlocked={showBlocked} cart={basket} count={editing?count:null}/>)}</TableBody>
        </Table>}
      </div>
    </div>
  </>
}

export function SupplyRegisters({active,csrf,role,params,workspace}) {
  const [saved,setSaved]=useState(0)
  const cart=useStockCart(workspace,csrf,params)
  const count=useStockCount(csrf,n=>{setSaved(n);result.refresh()})
  // Start the requested list first. Keep data local to this workspace, not in browser storage.
  const [warm,setWarm]=useState(false)
  useEffect(()=>setWarm(true),[])
  const stock=active==='stock'
  const suppliers=active==='suppliers'
  const purchases=active==='purchases'
  const result=useRegisterQuery(stock||warm?'stock':null,{},30000,null,!stock||!!count.params)
  const directory=useRegisterQuery(role!=='storekeeper'&&(suppliers||warm)?'suppliers':null,{},30000,null,!suppliers)
  const register=usePurchaseRegister(role,params,purchases||warm,purchases)
  const units=useQuery(role!=='purchaser'&&warm?'stock-units':null)
  const create=role!=='purchaser'&&!count.params&&<NewMaterial csrf={csrf} units={units}/>
  const [title,description]=stock?['Склад','Материалы, доступный остаток и резерв']:
    suppliers?['Поставщики','Материалы и услуги для лаборатории']:
    role==='storekeeper'?['Приёмка поставок','Закупки и приёмка материалов']:['Закупки','Запросы поставщикам, счета и приёмка']
  return <>
    <Heading title={title} description={description}>
      {(!stock||!count.params)&&<SupplySwitch active={active} params={params} role={role}/>}
    </Heading>
    {suppliers?<SupplierRegister params={params} result={directory}/>:
      purchases?<ProcurementOverview register={register} csrf={csrf} params={params}
        renderReceipts={(rows,refresh)=><StandaloneReceipts rows={rows} refresh={refresh} csrf={csrf}/>}/>:<>
        {saved>0&&<div role="status" className="mb-3 flex items-center gap-2 text-sm text-emerald-800">
          <CircleCheck size={16}/>Остатки сохранены. Обновлено строк — {saved}.
          <Button variant="ghost" size="sm" onClick={()=>setSaved(0)}>Закрыть</Button>
        </div>}
        <section className="panel" aria-label="Остатки">
          <Result state={result}>{rows=>rows.length?<StockRegister rows={rows} params={params} create={create} cart={role==='storekeeper'?null:cart}
            count={count} begin={role==='purchaser'?null:()=>setSaved(0)}/>:
            <>{create&&<div className="flex justify-end px-5 pt-3">{create}</div>}<Empty icon={Boxes} title="Склад пока пуст" /></>}</Result>
        </section>
    </>}
  </>
}

function NewMaterial({ csrf,units }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={value=>{setOpen(value);mutation.setError('')}}>
        <DialogTrigger asChild><Button className="register-create"><Plus />Добавить материал</Button></DialogTrigger>
        <DialogContent>
          <DialogHeader><DialogTitle>Новый материал</DialogTitle><DialogDescription>Укажите единицу учёта и пороги пополнения.</DialogDescription></DialogHeader>
          <Result state={units}>{options=><form className="space-y-4" onSubmit={event=>{
            event.preventDefault()
            mutation.send('material',fields(event.currentTarget),response=>{window.location.hash='/stock/'+response.id})
          }}>
            <Field label="Название материала" name="name" required maxLength={120} />
            <div className="form-grid">
              <Field label="Артикул (SKU)" name="sku" required maxLength={48} />
              <Choice label="Единица учёта" name="unit" placeholder="Выберите единицу" options={options} required />
            </div>
            <div className="form-grid">
              <Field label="Минимальный остаток" name="minimum" defaultValue="0" inputMode="decimal" required />
              <Field label="Целевой остаток" name="target" defaultValue="0" inputMode="decimal" required />
            </div>
            <Problem>{mutation.error}</Problem>
            <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
              <Button type="submit" disabled={mutation.pending}>Сохранить</Button></DialogFooter>
          </form>}</Result>
        </DialogContent>
  </Dialog>
}

export function Material({ id, csrf,role='owner',params }) {
  const result=useQuery('material',{id})
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  const [operation,setOperation]=useState(null)
  const canReceive=role!=='purchaser'
  const canSupply=role!=='storekeeper'
  const hasPurchases=result.data?.lots?.some(lot=>lot.batch_id||lot.waybill_number)
  const [view,setView]=useState(!canReceive||canSupply&&params.get('tab')==='suppliers'?'suppliers':
    params.get('tab')==='movements'?'movements':'lots')
  return <Result state={result}>{row=><>
    <Heading title={row.name} description={'Артикул ' + row.sku + ' · Единица учёта: ' + row.unit} back={supplyRoute('#/stock',params)}/>
    <dl className="panel mb-4 grid grid-cols-2 gap-3 px-5 py-3 sm:flex sm:flex-wrap sm:gap-x-10">
      {[['На складе',row.stock],['В резерве',row.reserved],...(Number(row.blocked_quantity)>0?[['Заблокировано',row.blocked_quantity]]:[]),
        ['Доступно',available(row)],['Минимум',row.minimum]].map(([label,value])=>
        <div key={label} className="flex flex-col gap-0.5 sm:flex-row sm:items-baseline sm:gap-2">
          <dt className="text-sm text-muted-foreground">{label}</dt>
          <dd className={'font-semibold '+(label==='Доступно'&&(!value||value<row.minimum)?'text-red-700':'')}>{quantity(value)} {row.unit}</dd>
        </div>)}
    </dl>
    <Tabs value={view} onValueChange={setView} className="panel gap-0" data-register="">
      <div className="registry-toolbar gap-x-3 border-b">
        <TabsList className="line-tabs" aria-label="Материал">
          {canReceive&&<TabsTrigger value="lots">Партии</TabsTrigger>}
          {canReceive&&<TabsTrigger value="movements">Движения</TabsTrigger>}
          {canSupply&&<TabsTrigger value="suppliers">Поставщики</TabsTrigger>}
        </TabsList>
        {canReceive&&view==='lots'&&
        <div className="lot-actions ml-auto flex min-w-0 flex-wrap items-center justify-end gap-2 py-2">
          <PrintLabels labels={row.lots.filter(lot=>Number(lot.remaining)>0).map(lot=>({
            code:lotTag(lot.id),title:row.name,subtitle:lotName(lot)+(lot.expires_on?' · до '+date(lot.expires_on):''),
          }))} />
          {role==='owner'&&<Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>
            mutation.send('stock-expiry-policy',{material:id,block_expired:!row.block_expired},result.refresh)}>
            <Ban/>{row.block_expired?'Разрешить просроченные партии':'Блокировать просроченные партии'}
          </Button>}
          <span data-register-columns="" className="empty:hidden"/>
          <Dialog open={open} onOpenChange={value=>{setOpen(value);mutation.setError('')}}>
            <DialogTrigger asChild><Button type="button" className="register-create"><Plus />Зарегистрировать приход</Button></DialogTrigger>
            <DialogContent>
              <DialogHeader><DialogTitle>Приход материала</DialogTitle><DialogDescription>{row.name} · {row.unit}</DialogDescription></DialogHeader>
              <form className="space-y-4" onSubmit={event=>{
                event.preventDefault()
                mutation.send('stock-receipt',{material:id,...fields(event.currentTarget)},()=>{setOpen(false);result.refresh()})
              }}>
                <Field label={'Количество, '+row.unit} name="quantity" required inputMode="decimal" />
                <StockLotFields unit={row.unit} />
                <Field label="Основание прихода" name="note" maxLength={240} required />
                <Problem>{mutation.error}</Problem>
                <DialogFooter><Button type="submit" disabled={mutation.pending}>Сохранить приход</Button></DialogFooter>
              </form>
            </DialogContent>
          </Dialog>
        </div>}
      </div>
      {canReceive&&<TabsContent value="lots">
      {!open&&<div className="px-5"><Problem>{mutation.error}</Problem></div>}
      {row.lots.length?<Table className="supply-lines lot-register register-table" aria-label="Партии материала">
        <TableHeader><TableRow><TableHead>Партия</TableHead><TableHead>Бирка</TableHead>
          {hasPurchases&&<TableHead>Закупка</TableHead>}
          <TableHead>Дата прихода</TableHead><TableHead>Учтено</TableHead><TableHead>Остаток</TableHead>
          <TableHead>Годен до</TableHead><TableHead>Цена за {row.unit}</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{row.lots.map(lot=><TableRow key={lot.id}>
          <TableCell data-label="Партия">{lotName(lot)}
            {lot.blank&&(role==='owner'?<Button type="button" variant="link" className="block h-auto max-w-52 whitespace-normal px-0 py-1 text-left [overflow-wrap:anywhere]"
              onClick={()=>setOperation({kind:'blank',lot})}>Заготовка {lot.blank}</Button>:
              <small className="block max-w-52 whitespace-normal [overflow-wrap:anywhere]">Заготовка {lot.blank}</small>)}
            {lot.quarantined&&<p className="max-w-56 whitespace-normal break-words text-sm text-amber-800">Карантин · {lot.review_reason}</p>}
          </TableCell>
          <TableCell data-label="Бирка" className="text-muted-foreground">{lotTag(lot.id)}</TableCell>
          {hasPurchases&&<TableCell data-label="Закупка">
            {!lot.batch_id&&!lot.waybill_number&&'—'}
            {lot.batch_id&&<a className="table-link" href={'#/purchases/'+lot.batch_id}>Закупка № {lot.batch_number}</a>}
            {lot.waybill_number&&<small className="block max-w-56 whitespace-normal break-words text-muted-foreground">Накладная № {lot.waybill_number} от {date(lot.waybill_date)}</small>}</TableCell>}
          <TableCell data-label="Дата прихода">{lot.opening_balance?'—':date(lot.received_at,true)}</TableCell>
          <TableCell data-label="Учтено">{quantity(lot.quantity)} {row.unit}</TableCell>
          <TableCell data-label="Остаток">{quantity(lot.remaining)} {row.unit}
            {lot.blank&&lot.remaining_cost!=null&&<small className="block text-muted-foreground">{rub(lot.remaining_cost)}</small>}</TableCell>
          <TableCell data-label="Годен до">{date(lot.expires_on)}{lot.expired&&Number(lot.remaining)>0&&<small className="block text-amber-800">{row.block_expired?'Заблокирована':'Просрочена'}</small>}</TableCell>
          <TableCell data-label={'Цена за '+row.unit}>{lot.unit_cost===null?'Нет данных':rub(lot.unit_cost)}</TableCell>
          <TableCell data-label="Действия" className="text-right"><Actions label={'Действия · '+lotName(lot)} disabled={mutation.pending}
            items={[...(Number(lot.remaining)>0?['count','waste','supplier_return']:['count']).map(kind=>({
              text:auditNames[kind],icon:({count:ClipboardCheck,waste:Trash2,supplier_return:Undo2})[kind],onSelect:()=>setOperation({kind,lot}),
            })),...(!lot.quarantined||role==='owner'?[{
              text:lot.quarantined?'Снять карантин':'На карантин',icon:lot.quarantined?CircleCheck:Ban,onSelect:()=>setOperation({kind:'hold',lot}),
            }]:[])]} /></TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty icon={Boxes} title="Партий пока нет" />}
    </TabsContent>}
    {canReceive&&<TabsContent value="movements">
      {row.movements.length?<Table className="supply-lines stock-history" aria-label="Журнал движений">
        <TableHeader><TableRow><TableHead>Операция</TableHead><TableHead>Количество</TableHead><TableHead>Куда</TableHead>
          <TableHead>Заказ</TableHead><TableHead>Основание</TableHead><TableHead>Партии</TableHead><TableHead>Дата</TableHead><TableHead>Сотрудник</TableHead></TableRow></TableHeader>
        <TableBody>{row.movements.map(item=><TableRow key={item.id}><TableCell>{movementNames[item.kind]}</TableCell>
          <TableCell data-label="Количество">{quantity(item.quantity)} {row.unit}</TableCell>
          <TableCell data-label="Куда">{movementDestinations[item.kind]}{item.clinic&&['reserve','consume','usage_return'].includes(item.kind)&&<div className="mt-1 text-xs text-muted-foreground">{item.clinic}</div>}
            {item.return_supplier&&<small className="block max-w-52 whitespace-normal break-words">{item.return_supplier}</small>}
            {item.return_batch&&<a href={'#/purchases/'+item.return_batch} className="table-link block text-xs">Закупка № {item.return_batch_number}</a>}
            {item.item_name&&<div className="max-w-52 whitespace-normal text-sm">{[item.item_name,item.item_teeth,item.task_name].filter(Boolean).join(' · ')}</div>}</TableCell>
          <TableCell data-label="Заказ">{item.order_id?<><a data-row-link="" className="table-link" href={'#/orders/'+item.order_id}>Заказ № {item.order_number}</a>
            <div className="mt-1 max-w-48 truncate text-xs text-muted-foreground" title={item.order_title}>{item.order_title}</div></>:
            item.order_number?'Заказ № '+item.order_number:'—'}</TableCell>
          <TableCell data-label="Основание" className="whitespace-normal [overflow-wrap:anywhere]">{item.correction_revision&&<small className="block text-muted-foreground">Исправление № {item.correction_revision}</small>}{item.note || '—'}
            {item.model_revision&&<small className="block">Модель v{item.model_revision} · {item.usage_basis==='report'?'по отчёту':'измерено'}
              {item.blank&&' · заготовка '+item.blank}{item.loss>0&&' · потери '+quantity(item.loss)+' '+row.unit}</small>}
            {item.manual_origin&&<small className="block">{usageLabel(item.manual_origin)}</small>}
            {item.run_reference&&<small className="block">Отчёт № {item.run_reference}</small>}
            {item.estimate!=null&&<small className="block text-muted-foreground">{estimateLabel(item,row.unit)}</small>}
            {item.return_number&&<small className="block break-words">Возвратная накладная № {item.return_number}</small>}
          </TableCell>
          <TableCell data-label="Партии">{!item.lots.length&&'—'}
            {item.lots.map(lot=><small className="block text-muted-foreground" key={lot.id}>
              {lotName(lot)} · {lotTag(lot.id)} · {quantity(lot.quantity)} {row.unit} · {lot.cost===null?'Стоимость неизвестна':rub(lot.cost)}
            </small>)}
          </TableCell>
          <TableCell data-label="Дата">{date(item.created_at,true)}</TableCell>
          <TableCell data-label="Сотрудник">{item.author}</TableCell></TableRow>)}</TableBody>
      </Table>:<Empty icon={Boxes} title="Движений ещё нет" />}
    <LotAuditHistory material={row} openReverse={(audit,lot)=>setOperation({kind:'reverse',lot,audit})} />
    {!!row.lot_reviews?.length&&<details className="panel mb-4 p-4 text-sm">
      <HistorySummary>История карантина</HistorySummary>
      <ul className="divide-y">{row.lot_reviews.map((event,i)=><li key={i} className="py-2">
        <p>{event.quarantined?'Карантин':'Карантин снят'} · {event.label} {lotTag(event.lot_id)} · {event.reason}</p>
        <p className="text-muted-foreground">{event.author} · {date(event.created_at,true)}</p>
      </li>)}</ul>
    </details>}
    </TabsContent>}
    {canSupply&&<TabsContent value="suppliers"><MaterialVendors material={row} csrf={csrf} refresh={result.refresh} role={role} /></TabsContent>}
    </Tabs>
    {operation?.kind==='blank'?<BlankAllocation material={row} lot={operation.lot} close={()=>setOperation(null)} />:
      operation?.kind==='hold'?<LotHold material={row} lot={operation.lot} csrf={csrf}
      close={()=>setOperation(null)} refresh={result.refresh} />:operation&&<LotAuditDialog material={row} operation={operation} csrf={csrf}
      close={()=>setOperation(null)} refresh={result.refresh} />}
  </>}</Result>
}

const balanceStates={
  balanced:'Количество и стоимость сходятся',
  review:'Расхождение в движениях. Проверьте партию.',
  unpriced:'Количество сходится. Для сверки стоимости не хватает данных.',
  missing:'Нет записи о приходе. Сверить остаток пока нельзя.',
}

function BlankAllocation({material,lot,close}) {
  const [page,setPage]=useState(1)
  const result=useQuery('blank-allocation',{material:material.id,lot_id:lot.id,page})
  const amount=entry=>entry.quantity==null?'Нет данных':quantity(entry.quantity)+' '+material.unit
  const cost=entry=>entry.cost==null?'Цена неизвестна':rub(entry.cost)
  return <Dialog open onOpenChange={v=>{if(!v)close()}}>
    <DialogContent className="max-h-[90dvh] overflow-y-auto p-4 [overflow-wrap:anywhere] sm:max-w-3xl sm:p-6">
      <DialogHeader className="pr-6 text-left">
        <DialogTitle>Заготовка {lot.blank}</DialogTitle>
        <DialogDescription>{material.name} · Партия {lotName(lot)} · {lotTag(lot.id)}</DialogDescription>
      </DialogHeader>
      <Result state={result.data&&result.data.page!==page?{loading:true}:result}>{data=><>
        <dl className="grid grid-cols-2 gap-4 rounded-lg border bg-muted/40 p-4 text-sm sm:grid-cols-4">
          {[['received','Приход'],['allocated','На наряды'],['other','Прочий расход'],['remaining','Остаток']].map(([key,label])=>
            <div key={key} className="space-y-1">
              <dt className="text-muted-foreground">{label}</dt>
              <dd className="font-semibold">{amount(data.totals[key])}</dd>
              <dd>{cost(data.totals[key])}</dd>
            </div>)}
        </dl>
        <div className="space-y-1 text-sm">
          <p className={data.state==='balanced'?'font-medium text-emerald-800':'font-medium text-amber-800'}>{balanceStates[data.state]}</p>
          <p className="text-muted-foreground">Расчёт стоимости по количеству и учётной стоимости партии. Возвраты и пополнения вычтены из расхода.</p>
        </div>
        <div>
          <h3 className="pb-3 font-semibold">Движений {data.movements} · Нарядов {data.orders}</h3>
          <ul className="divide-y border-y text-sm">{data.entries.map(entry=>
            <li key={entry.id} className="flex flex-wrap items-center justify-between gap-3 py-4">
              <div className="min-w-0 flex-[1_1_15rem] space-y-1">
                {entry.order_id?<p><a className="table-link" href={'#/orders/'+entry.order_id+'?tab=work'}>Наряд № {entry.order_number}</a>
                  {entry.item_name&&' · '+entry.item_name}{entry.teeth&&' · FDI '+entry.teeth}</p>:<p>{movementNames[entry.kind]}</p>}
                {entry.job?<p>{entry.task_name} · {entry.job} / {entry.run} · Модель v{entry.revision} · {entry.outcome==='failed'?'Сбой':'Выполнено'}</p>:
                  entry.order_id&&<p>{[entry.task_name,movementNames[entry.kind],entry.correction&&'Исправление № '+entry.correction].filter(Boolean).join(' · ')}</p>}
                <p className="text-muted-foreground">{date(entry.created_at,true)}
                  {entry.basis&&(entry.basis==='measured'?' · Измерено':' · По отчёту')}</p>
              </div>
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1 proportional-nums sm:flex-col sm:items-end">
                <p className="font-semibold">{amount(entry)}</p><p>{cost(entry)}</p>
              </div>
            </li>)}</ul>
        </div>
        {data.pages>1&&<div className="flex flex-wrap items-center justify-between gap-2 text-sm">
          <Button variant="outline" disabled={page<=1} onClick={()=>setPage(page-1)}>Назад</Button>
          <span>{page} из {data.pages}</span>
          <Button variant="outline" disabled={page>=data.pages} onClick={()=>setPage(page+1)}>Далее</Button>
        </div>}
      </>}</Result>
    </DialogContent>
  </Dialog>
}

function LotHold({material,lot,csrf,close,refresh}) {
  const action=useMutation(csrf)
  return <Dialog open onOpenChange={v=>{if(!v&&!action.pending)close()}}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{lot.quarantined?'Снять карантин':'Отправить партию на карантин'}</DialogTitle>
        <DialogDescription>{material.name} · {lotName(lot)} · {lotTag(lot.id)} · {quantity(lot.remaining)} {material.unit}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        action.send('stock-lot-quarantine',{material:material.id,lot_id:lot.id,revision:lot.review_revision,
          quarantined:!lot.quarantined,...fields(event.currentTarget)},()=>{close();refresh()})
      }}>
        <p className="text-sm">{lot.quarantined?'Пригодный остаток вернётся в распределение по заказам.':
          'Расход из партии будет заблокирован. Если других партий не хватит, задания будут ждать материал.'}</p>
        <Field name="reason" label="Причина решения" required maxLength={240} />
        <Problem>{action.error}</Problem>
        <DialogFooter><Button type="button" variant="outline" disabled={action.pending} onClick={close}>Отмена</Button>
          <Button type="submit" disabled={action.pending}>Подтвердить</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

function LotAuditHistory({ material,openReverse }) {
  if (!material.lot_audits.length) return null
  return <section className="panel mt-4">
    <h2 className="px-5 py-3 font-[650]">Инвентаризация, брак и возвраты</h2>
    <Table aria-label="История операций по партиям">
      <TableHeader><TableRow><TableHead>Операция</TableHead><TableHead>Остаток до и после</TableHead>
        <TableHead>Основание</TableHead><TableHead>Дата</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
      <TableBody>{material.lot_audits.map(audit=>{
        const lot=material.lots.find(row=>String(row.id)===String(audit.lot_id))
        return <TableRow key={audit.id}>
          <TableCell>{auditHistoryNames[audit.kind]}
            <small className="block text-muted-foreground">{lotName({...audit,id:audit.lot_id})}</small>
            {audit.supplier&&<small className="block text-muted-foreground">{audit.supplier}</small>}
            {audit.return_number&&<small className="block">Возврат № {audit.return_number}</small>}
            {audit.batch_id&&<a className="table-link block text-xs" href={'#/purchases/'+audit.batch_id}>Закупка № {audit.batch_number}</a>}
          </TableCell>
          <TableCell>{quantity(audit.before_quantity)} → {quantity(audit.after_quantity)} {material.unit}</TableCell>
          <TableCell className="whitespace-normal">{audit.reason}</TableCell>
          <TableCell>{date(audit.created_at,true)}<small className="block text-muted-foreground">{audit.author}</small></TableCell>
          <TableCell className="text-right">{audit.reversible&&lot&&<Actions label={'Действия · '+auditHistoryNames[audit.kind]+' · '+lotName(lot)}
            items={[{text:'Исправить',icon:Pencil,onSelect:()=>openReverse(audit,lot)}]}/>}</TableCell>
        </TableRow>
      })}</TableBody>
    </Table>
  </section>
}

function LotAuditDialog({ material,operation,csrf,close,refresh }) {
  const mutation=useMutation(csrf)
  const {kind,lot,audit}=operation
  if (kind==='supplier_return'&&lot.batch_id) return <PurchaseReturnDialog csrf={csrf} close={close} refresh={refresh}
    material={material} lots={[lot]} supplier={lot.supplier} number={lot.batch_number}/>
  return <Dialog open onOpenChange={open=>{if(!open)close()}}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto">
      <DialogHeader><DialogTitle>{auditNames[kind]}</DialogTitle>
        <DialogDescription>{lotName(lot)} · Остаток {quantity(lot.remaining)} {material.unit}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('stock-lot-audit',{
          ...fields(event.currentTarget),material:material.id,lot_id:lot.id,expected_remaining:lot.remaining,kind,audit_id:audit?.id,
        },()=>{close();refresh()})
      }}>
        {kind==='supplier_return'&&(lot.supplier?<p className="text-sm">Поставщик · {lot.supplier}</p>:
          <Choice label="Поставщик" name="supplier_id" required options={material.suppliers.map(row=>[row.supplier_id,row.name])} />)}
        {kind==='supplier_return'&&!lot.supplier&&!material.suppliers.length&&
          <p className="text-sm text-muted-foreground">Привяжите поставщика к материалу, чтобы зарегистрировать возврат.</p>}
        {kind==='reverse'?<p className="text-sm">Остаток после исправления · {quantity(audit.before_quantity)} {material.unit}</p>:
          <Field label={(kind==='count'?'Фактический остаток, ':'Количество, ')+material.unit}
            name="quantity" required inputMode="decimal" defaultValue={kind==='count'?String(Number(lot.remaining)/1000):undefined} />}
        <Field label="Основание" name="reason" maxLength={240} required />
        <Problem>{mutation.error}</Problem>
        <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
          <Button type="submit" disabled={mutation.pending||(kind==='supplier_return'&&!lot.supplier&&!material.suppliers.length)}>Сохранить</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

function ManualReserve({order,csrf,refresh}) {
  const stock=useQuery('stock')
  const mutation=useMutation(csrf)
  const [kind,setKind]=useState('stock-reserve')
  return <><Result state={stock}>{rows=>rows.length?<form className="flex flex-wrap items-end gap-3" onSubmit={event=>{
      event.preventDefault()
      mutation.send(kind,{id:order.id,...fields(event.currentTarget)},()=>refresh())
    }}>
      <Choice label="Действие" options={[['stock-reserve','Зарезервировать'],['stock-release','Снять резерв']]} value={kind} onValueChange={setKind} />
      <Choice required label="Материал" name="material" options={rows.map(row=>[row.id,row.name+' · '+row.unit])} />
      <Field label="Количество" name="quantity" required inputMode="decimal" />
      <Button type="submit" disabled={mutation.pending}>Применить</Button>
    </form>:<Button asChild variant="outline"><a href="#/stock">Перейти на склад</a></Button>}</Result>
    <Problem>{mutation.error}</Problem>
  </>
}

function TaskReserves({order,csrf,refresh}) {
  const [editing,edit]=useState(null)
  const steps=new Map(order.team.map(t=>[t.task_id,t]))
  const lines=order.tasks.filter(t=>!t.finished_at&&!t.item_canceled_at&&!t.outsourced)
    .flatMap(task=>supplies(task).map(line=>({task,line,gap:steps.get(task.id)?.supply_gaps?.find(g=>g.material_id===line.material_id)})))
    .filter(({line})=>outstanding(line)>0)
    .sort((a,b)=>Number(deficit(b.line)>0)-Number(deficit(a.line)>0))
  if (!lines.length) return <p className="text-sm text-muted-foreground">Для открытых заданий материалы не требуются.</p>
  return <section aria-label="Резерв по заданиям" className="space-y-3 text-sm [overflow-wrap:anywhere]">
    <p className="text-muted-foreground">После приёмки на складе Dental сам распределит материал по очереди нарядов.</p>
    <ul className="divide-y rounded-lg border">
      {lines.map(({task,line,gap})=>{
        const missing=deficit(line)
        const canChange=missing>0&&!task.started_at&&!order.production_paused_at
        return <li key={task.id+':'+line.material_id} className="flex flex-wrap items-center justify-between gap-3 p-4">
          <div className="min-w-0 flex-1 basis-64 space-y-1">
            <p className="font-semibold">{[task.item_name,task.item_teeth,task.name].filter(Boolean).join(' · ')}</p>
            <a className="table-link" href={'#/stock/'+line.material_id}>{line.material} · {line.material_sku}</a>
            <p>В резерве {quantity(line.reserved_quantity)} из {quantity(outstanding(line))} {line.unit}</p>
            {missing>0?<p className="font-medium text-amber-800">Не хватает {quantity(missing)} {line.unit}
              {gap&&' · '+supplyTiming(gap)}</p>:(line.primary_expired_short??line.expired_short)&&!task.started_at?
              <p className="text-amber-800">Проверьте срок годности и карантин партий.</p>:
              <p className="text-emerald-800">Весь объём в резерве</p>}
            {gap?.deliveries?.map(d=><a key={d.id} href={'#/purchases/'+d.id} className="table-link block">
              Закупка № {d.number} · {quantity(d.amount)} {line.unit} · {date(d.expected_on)}
            </a>)}
          </div>
          {missing>0&&<div className="flex flex-wrap gap-2">
            {gap&&!gap.expected_on&&<Button size="sm" variant="outline" asChild><a href="#/purchases">Проверить закупки</a></Button>}
            {canChange&&<Button size="sm" variant="outline" onClick={()=>edit(asMaterialLine(task,line))}>
              {line.material_options?.length===1?'Уточнить норму':'Проверить замену'}
            </Button>}
          </div>}
        </li>
      })}
    </ul>
    <Dialog open={!!editing} onOpenChange={open=>{if (!open) edit(null)}}>
      {editing&&<ProductionMaterialForm orderId={order.id} task={editing} csrf={csrf}
        onSaved={()=>{edit(null);refresh()}}/>}
    </Dialog>
  </section>
}

export function Reserve({order,csrf,refresh}) {
  const active=['accepted','modeling','production','quality'].includes(order.status)
  return <div className="space-y-4 p-5">
    <h2 className="font-[650]">Резерв заказа</h2>
    {order.planned_production&&active?<TaskReserves order={order} csrf={csrf} refresh={refresh}/>:<>
      {order.reserves.length ? <ul className="divide-y rounded-lg border">
        {order.reserves.map(row=><li className="flex justify-between gap-3 px-3 py-2 text-sm" key={row.id}><span>{row.name}</span><strong>{quantity(row.quantity)} {row.unit}</strong></li>)}
      </ul>:<p className="text-sm text-muted-foreground">Материалы пока не зарезервированы.</p>}
      {active&&<ManualReserve order={order} csrf={csrf} refresh={refresh}/>}
    </>}
    {order.material_costs.length>0&&<section>
      <h2 className="mb-2 font-[650]">Себестоимость списанных материалов</h2>
      <Table aria-label="Себестоимость материалов">
        <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>Списано</TableHead><TableHead>Учтённая стоимость</TableHead></TableRow></TableHeader>
        <TableBody>{order.material_costs.map(row=><TableRow key={row.id}>
          <TableCell><a className="table-link" href={'#/stock/'+row.id}>{row.name}</a></TableCell>
          <TableCell>{quantity(row.quantity)} {row.unit}</TableCell>
          <TableCell>{Number(row.unknown_quantity)<Number(row.quantity)?rub(row.known_cost):'Нет данных'}
            {Number(row.unknown_quantity)>0&&<small className="block text-muted-foreground">Без цены: {quantity(row.unknown_quantity)} {row.unit}</small>}
          </TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>}
  </div>
}

// Preserve receipt access for confirmed deliveries created before the cart.
function StandaloneReceipts({rows,refresh,csrf}) {
  const mutation=useMutation(csrf)
  const [selected,select]=useState(null)
  const [parts,setParts]=useState(()=>[blankLot()])
  const line=selected?receiptLine(parts,selected.quantity-selected.received):null
  return <>
    <section className="panel" aria-label="Отдельные поставки">
      <h2 className="px-5 py-3 font-[650]">Отдельные поставки</h2>
      <Table className="supply-lines stock-purchases">
        <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>Артикул</TableHead><TableHead>Потребность</TableHead><TableHead>Получено</TableHead><TableHead>Поставщик</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(row=><TableRow key={row.id}>
          <TableCell className="font-medium">{row.material}</TableCell>
          <TableCell data-label="Артикул">{row.sku}</TableCell>
          <TableCell data-label="Потребность">{quantity(row.quantity)} {row.unit}
          </TableCell><TableCell data-label="Получено">{quantity(row.received)} {row.unit}</TableCell>
          <TableCell data-label="Поставщик">{row.supplier || row.preferred_supplier || '—'}
            {row.legacy_reference&&<small className="block text-muted-foreground">До переноса · № {row.legacy_reference}</small>}
          </TableCell>
          <TableCell className="text-right">
            <Actions label={'Действия · '+row.material}
              items={[{text:'Принять поставку',icon:PackageCheck,onSelect:()=>{mutation.setError('');setParts([blankLot()]);select(row)}}]}/>
          </TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>
    <Dialog open={selected!==null} onOpenChange={open=>{if(!open)select(null)}}>
      {selected&&<DialogContent className="max-h-[90dvh] overflow-y-auto">
        <DialogHeader><DialogTitle>Приёмка поставки</DialogTitle>
          <DialogDescription>{selected.material} · Осталось {quantity(selected.quantity-selected.received)} {selected.unit}</DialogDescription></DialogHeader>
        <form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          if (line?.error) return
          const {waybill_number,waybill_date}=fields(event.currentTarget)
          mutation.send('purchase-receive',{id:selected.id,waybill_number,waybill_date,quantity:line.quantity,expected:line.expected,...line.details},
            ()=>{select(null);refresh()})
        }}>
          <WaybillFields />
          <ReceiptLots line={line} unit={selected.unit} onChange={values=>{setParts(values);mutation.setError('')}} />
          <Problem>{mutation.error}</Problem>
          <DialogFooter><Button type="submit" disabled={mutation.pending||!!line?.error}>Зарегистрировать приход</Button></DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </>
}
