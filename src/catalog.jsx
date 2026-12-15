import { lazy, Suspense, useEffect, useId, useState } from 'react'
import { Archive, ArchiveRestore, ChevronLeft, ChevronRight, ListPlus, Package, Pencil, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api, useMutation, useQuery } from './api'
import { ClinicSections } from './clinic-sections'
import { ruleText } from './journal-amounts'
import { labDay } from './lab-time'
import { PresetField } from './dental-presets'
import { PriceToolbar, defaultPrices } from './price-filters'
import { DeleteButton, Actions, Choice, Empty, Field, Heading, Loading, Problem, Result, fields, rub } from './ui'

const TemplateEditor=lazy(()=>import('./production').then(module=>({default:module.ProductionTemplate})))
function ProductionTemplate(props) {
  return <Suspense fallback={<Loading/>}><TemplateEditor {...props}/></Suspense>
}

export function PlanHint({steps}) {
  if (steps==null) return null
  const count=steps===1?'1 операция':steps<=4?steps+' операции':steps+' операций'
  return <span className="mt-1 block whitespace-normal text-xs font-normal text-muted-foreground">
    {steps?'По шаблону · '+count:'Без шаблона · план вручную'}
  </span>
}

function useCatalogSearch(active,clinic,doctor,filters) {
  const [query,setQuery] = useState('')
  const [page,setPage] = useState(1)
  const [committed,setCommitted] = useState('')
  useEffect(()=>{
    const timer=setTimeout(()=>{setCommitted(query.trim());setPage(1)},200)
    return ()=>clearTimeout(timer)
  },[query])
  const params={active:active?'1':'0',q:committed,page,clinic,...(filters?{register:'1',...filters}:{}),...(active?{portal:'1'}:clinic?{clinic_context:1}:{}),...(doctor?{doctor_id:doctor}:{})}
  const state=useQuery('catalog',params)
  const pending=query.trim()!==committed||state.loading||(!state.error&&state.dataKey!==JSON.stringify(params))
  const count=state.data?.count
  useEffect(()=>{
    if (filters&&!pending&&count!=null&&page>1&&count<=(page-1)*30) setPage(Math.max(1,Math.ceil(count/30)))
  },[filters,pending,page,count])
  return {query,setQuery,page,setPage,state,pending,params}
}

export function QuickWork({clinic,doctor,onAdd,label='Работа из прайса'}) {
  const {state,pending,setQuery}=useCatalogSearch(true,clinic,doctor)
  const rows=pending?[]:state.data?.rows||[]
  return <Choice label={label} placeholder="Название или артикул" value="" maxLength={100}
    onSearchChange={setQuery} pending={pending} emptyMessage={state.error||'Работа не найдена. Проверьте название или артикул.'}
    options={rows.map(row=>[row.id,[row.name,row.sku,row.pricing_source==='doctor'&&'Тариф врача',Number(row.price)?rub(row.price)+' / '+row.unit:'Нужна оценка'].filter(Boolean).join(' · ')])}
    onValueChange={id=>{
      const item=rows.find(row=>row.id===id)
      if (item) onAdd([item])
    }} />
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

function ClinicPrices({clinic,setClinic}) {
  const clinics=useQuery('clinics')
  return <Result state={clinics}>{rows=><Choice label="Цены для" className="w-full max-w-sm min-w-0 grid-cols-1"
    value={clinic} onValueChange={id=>setClinic(id,rows.find(row=>row.id===id)?.name)} options={[['base','Базовый прайс'],...rows.map(c=>[c.id,c.name])]} />}</Result>
}

export function Catalog({csrf,office=false,owner=true,journal=false}) {
  const [clinic,setClinic]=useState('base')
  const [clinicName,setClinicName]=useState('')
  const target=clinic==='base'?undefined:clinic
  return <>
    <Heading title={office?'Прайс':'Каталог'} description={office?'Цены за единицу для новых нарядов':'Конструкции и цены для новых заказов'}>
      {office&&<Button variant="outline" asChild><a href={journal?'#/journal/new?fresh=1':'#/orders/new'}><Plus/>Новый наряд</a></Button>}
      {owner&&<Button asChild size="lg"><a href="#/catalog/new"><Plus />{target?'Добавить в общий прайс':'Добавить позицию'}</a></Button>}
    </Heading>
    {office&&<div className="mb-4 flex flex-wrap items-end gap-3">
      <ClinicPrices clinic={clinic} setClinic={(id,name)=>{setClinic(id);setClinicName(name)}}/>
      {owner&&target&&<Button variant="outline" asChild><a href={'#/clinics/'+target+'?mode=pricing'}>Настроить тарифы</a></Button>}
    </div>}
    <PriceTable key={clinic} clinic={target} clinicName={clinicName} office={office&&journal} owner={owner} csrf={csrf}/>
    {office&&journal&&<p className="mt-3 text-sm text-muted-foreground">После выбора врача в наряде проверим его тариф. Цены принятых нарядов сохранятся.</p>}
  </>
}

function PriceTable({clinic,clinicName,office,owner,csrf}) {
  const [editing,setEditing]=useState(null)
  const [saved,setSaved]=useState('')
  const individual=owner&&!!clinic
  const [filters,setFilters]=useState(defaultPrices)
  const search=useCatalogSearch(!owner,clinic,null,filters)
  const mutation=useMutation(csrf)
  return <>
    <Problem>{mutation.error}</Problem>
    {saved&&<p role="status" className="mb-3 text-sm text-muted-foreground">{saved}</p>}
    {individual&&editing&&<RateEditor id={clinic} partyName={clinicName} item={editing} csrf={csrf}
      close={changed=>{setEditing(null);if(changed)setSaved('Цена для «'+clinicName+'» сохранена');search.state.refresh()}}/>}
    <section className="panel price-panel" aria-label="Каталог позиций">
      <PriceToolbar owner={owner} search={search} filters={filters}
        apply={next=>{setFilters(next);search.setPage(1)}}/>
      <Result state={search.state}>{data=><div className="border-t">
        {data.rows.length?<Table aria-label="Позиции каталога" className="price-list">
          <TableHeader><TableRow><TableHead>Работа</TableHead><TableHead>Артикул</TableHead>
            <TableHead>Материал</TableHead><TableHead>Ед.</TableHead><TableHead>План</TableHead>
            <TableHead className="text-right">Цена</TableHead>{(office||owner)&&<TableHead className="text-right"><span className="sr-only">Действия</span></TableHead>}</TableRow></TableHeader>
          <TableBody>{data.rows.map(item=><TableRow key={item.id}>
            <TableCell className="price-name">{individual?
              <button type="button" className="table-link cursor-pointer text-left" disabled={search.pending}
                onClick={()=>{setSaved('');setEditing(item)}}>{item.name}</button>:owner?<a className="table-link" href={'#/catalog/'+item.id}>{item.name}</a>:item.name}
              {!item.active&&<Badge variant="outline" className="ml-2">Архив</Badge>}
            </TableCell>
            <TableCell data-label="Артикул" className="text-muted-foreground">{item.sku||'—'}</TableCell>
            <TableCell data-label="Материал">{item.material||'—'}</TableCell>
            <TableCell data-label="Ед.">{item.unit}</TableCell>
            <TableCell data-label="План" className="text-sm" title={item.template_steps?
              'При приёмке Dental создаст задания. Операций в плане — '+item.template_steps:'Задания добавляются вручную после приёмки'}>
              {item.template_steps?'Автоматически':'Вручную'}
            </TableCell>
            <TableCell data-label="Цена" className="fin-value text-right">{rub(item.price)}
              {clinic&&<span className="block text-xs font-normal text-muted-foreground">
                {item.pricing_source==='contract'?'Договор клиники':item.clinic_adjusted||item.pricing_source==='discount'||item.list_price!=null&&item.list_price!==item.price?'Тариф клиники':'Базовый прайс'}
              </span>}</TableCell>
            {(office||owner)&&<TableCell className="price-actions text-right">
              {(owner||office&&item.active)&&<Actions label={'Действия '+item.sku} disabled={mutation.pending||search.pending} items={[
              ...(office&&item.active?[{text:'В наряд',icon:Plus,href:'#/journal/new?work='+item.id+(clinic?'&clinic='+clinic:'')}]:[]),
              ...(individual?[{text:'Изменить цену клиники',icon:Pencil,onSelect:()=>setEditing(item)}]:[]),
              ...(owner?[{text:individual?'Изменить базовый прайс':'Редактировать',href:'#/catalog/'+item.id,icon:Pencil}]:[]),
              ...(!owner||individual?[]:[{text:item.active?'В архив':'Восстановить',icon:item.active?Archive:ArchiveRestore,
                onSelect:()=>mutation.send('catalog-active',{id:item.id,active:!item.active,tariff_revision:item.tariff_revision},search.state.refresh,search.state.refresh)}]),
            ]} />}</TableCell>}
          </TableRow>)}</TableBody>
        </Table>:<Empty icon={Package} title={search.query||data.total>0?'Ничего не найдено':'Каталог пуст'} />}
        <CatalogPages search={search} count={data.count} />
      </div>}</Result>
    </section>
  </>
}

export function CatalogEditor({ id, csrf, request, order }) {
  const state=useQuery(id ? 'catalog' : null,id ? {id} : {})
  const back=id&&/^[a-f0-9-]{36}$/i.test(request||order)?(request?'#/journal/'+request:'#/orders/'+order):null
  return <>
    <Heading title={id?'Позиция каталога':'Новая позиция'} back={back||'#/catalog'}>
      {back&&<Button asChild variant="outline"><a href={back}>Вернуться к заявке</a></Button>}
    </Heading>
    <Result state={state}>{item=><>
    {back&&<div className="mb-4">
      <p className="text-sm"><strong>{item.name}</strong> · Шаблон будет действовать для всех новых нарядов с этой работой.</p>
      <ProductionTemplate key={id} item={item} csrf={csrf} onSaved={()=>{window.location.hash=back}}/>
    </div>}
    <Card className="max-w-3xl shadow-none">
      <CardHeader><CardTitle>Данные позиции</CardTitle>
        <p className="text-sm text-muted-foreground">Общий прайс. Цена применяется к новым нарядам всех клиник без индивидуального тарифа.</p>
      </CardHeader>
      <CardContent><CatalogForm item={id ? item : undefined} csrf={csrf} onSave={()=>{window.location.hash=back||'/catalog'}} /></CardContent>
    </Card>
    {id&&item.tooth_pairs&&<ToothPairs key={id+'-pairs'} item={item} csrf={csrf}/>}
    {id&&!back&&<ProductionTemplate key={id} item={item} csrf={csrf} />}</>}</Result>
  </>
}

const definedShape=row=>['single','bridge'].includes(row.journal_kind)

function ToothPairs({item,csrf}) {
  const [settings,setSettings]=useState(item)
  const [candidate,select]=useState(null)
  const [notice,setNotice]=useState('')
  const mutation=useMutation(csrf)
  const pairs=settings.tooth_pairs
  const available=item.active&&definedShape(item)
  const reason=row=>row.id===item.id?'Текущая работа':pairs.some(p=>p.id===row.id)?'Уже разрешено':
    !definedShape(row)?'Нужна заданная конструкция с зубами':''
  function choose(peer,allow) {
    setNotice('')
    mutation.setError('')
    select(peer?{peer,allow}:null)
  }
  function confirm() {
    const {peer,allow}=candidate
    mutation.send('journal-tooth-pair',{id:item.id,peer:peer.id,allow,tariff_revision:item.tariff_revision,
      peer_revision:peer.tariff_revision,tooth_revision:settings.tooth_revision},data=>{
        setSettings(data)
        select(null)
        setNotice((allow?'Разрешено сочетание с работой «':'Удалено разрешение для работы «')+peer.name+'».')
      },async error=>{
        if (error.status!==409) return
        try {
          const current=await api('catalog',{id:item.id})
          if (current.tariff_revision===item.tariff_revision) {
            setSettings(current)
            select(null)
            mutation.setError('Каталог изменился. Текущие разрешения загружены. Проверьте их и повторите выбор.')
          }
        } catch (failure) { mutation.setError(failure.message) }
      })
  }
  return <Card className="mt-4 max-w-3xl shadow-none">
    <CardHeader><CardTitle>Работы на одном зубе</CardTitle></CardHeader>
    <CardContent className="space-y-3 text-sm">
      <p className="text-muted-foreground">{available?
        'Разрешите сочетание для каждой пары отдельно. Обе работы сохранят свои цены и задания. Повтор одной работы останется запрещён.':
        'Доступно для активных позиций. Выберите «Отдельные изделия» или «Мост по звеньям» и сохраните позицию.'}</p>
      {pairs.length>0&&<ul className="divide-y rounded-lg border px-3" aria-label="Разрешённые сочетания">
        {pairs.map(peer=><li key={peer.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
          <span className="min-w-0 break-words">{peer.name} · {peer.sku}</span>
          <Button size="sm" variant="ghost" disabled={mutation.pending} onClick={()=>choose(peer,false)}>Запретить</Button>
        </li>)}
      </ul>}
      {candidate?<div className="space-y-2 rounded-lg border bg-muted/30 p-3">
        <p className="break-words font-medium">{item.name} · {item.sku} + {candidate.peer.name} · {candidate.peer.sku}</p>
        <p>Правило действует для обоих артикулов и заявок до приёмки. Принятые наряды сохранят прежний состав.</p>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" disabled={mutation.pending} onClick={confirm}>{candidate.allow?'Разрешить сочетание':'Запретить сочетание'}</Button>
          <Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>choose(null)}>Отмена</Button>
        </div>
      </div>:available&&<CatalogPicker clinic="" remaining={()=>1} addLabel="Выбрать работу" blockedReason={reason}
        onAdd={rows=>choose(rows[0],true)}/>}
      <Problem>{mutation.error}</Problem>
      {notice&&<p role="status">{notice}</p>}
    </CardContent>
  </Card>
}

const modeOptions=[['optional','По желанию'],['required','Обязательно'],['hidden','Не показывать']]
const shadeOptions=[['auto','По конструкции'],...modeOptions]
const implantMode=item=>item?.implant_mode||(item?.implant_required?'required':item?.implant_hidden?'hidden':'optional')
const tariffFields={name:'Наименование',sku:'Артикул',unit:'Единица',price:'Цена, ₽',material:'Материал',
  journal_kind:'Конструкция',implant_mode:'Система импланта',shade_rule:'Оттенок',material_rule:'Выбор материала',no_input_reason:'Работа без исходника'}
const tariffValues=item=>({...item,no_input_reason:item.no_input_reason??'',material:item.material??'',price:(item.price/100).toFixed(2),implant_mode:implantMode(item)})
const tariffText=(key,value)=>key==='journal_kind'?({repair:'Ремонт',kit:'Комплект',model:'Модель',bridge:'Мост',single:'Отдельные изделия',ask:'Выбор в наряде'})[value]:
  ['implant_mode','shade_rule','material_rule'].includes(key)?shadeOptions.find(([v])=>v===value)?.[1]:value||'—'

function CatalogConflict({before,latest,accept}) {
  const prior=tariffValues(before)
  const current=tariffValues(latest)
  return <section aria-label="Сверка каталога" className="space-y-3 rounded-lg border p-4 text-sm">
    <strong>Актуальная версия № {latest.tariff_revision}{!latest.active&&' · В архиве'}</strong>
    <p>Поля, которые вы не меняли, обновятся из каталога. Ваши правки останутся в форме до повторного сохранения.</p>
    {Object.keys(tariffFields).filter(k=>current[k]!==prior[k]).map(k=><p key={k} className="break-words">
      {tariffFields[k]} · {tariffText(k,prior[k])} → <strong>{tariffText(k,current[k])}</strong>
    </p>)}
    <Button type="button" variant="outline" size="sm" onClick={accept}>Сверить и обновить форму</Button>
  </section>
}

export function CatalogForm({ item:initial, csrf, onSave, dialog=false }) {
  const Footer=dialog?DialogFooter:'div'
  const reasonId=useId()
  const units=useQuery('stock-units')
  const mutation=useMutation(csrf)
  const [basis,setBasis]=useState(initial)
  const [item,setItem]=useState(initial)
  const [conflict,setConflict]=useState(null)
  async function compare(error) {
    if (error.status!==409||!item?.id) return
    try {
      const current=await api('catalog',{id:item.id})
      if (current.tariff_revision!==basis.tariff_revision) setConflict(current)
    }
    catch (failure) { mutation.setError(failure.message) }
  }
  function reconcile(form) {
    const current=tariffValues(basis)
    const edited=fields(form)
    const merged={...conflict}
    for (const k of Object.keys(tariffFields)) if (edited[k]!==current[k]) {
      merged[k]=edited[k]
    }
    setItem({...merged,typedPrice:edited.price===current.price?null:edited.price})
    setBasis(conflict)
    setConflict(null)
    mutation.setError('')
  }
  return <Result state={units}>{options=><form key={basis?.tariff_revision} className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    event.stopPropagation()
    if (!conflict) mutation.send('catalog-item',{...fields(event.currentTarget),id:item?.id,tariff_revision:basis?.tariff_revision},onSave,compare)
  }}>
    <Field label="Наименование" name="name" defaultValue={item?.name} required maxLength={120} />
    <div className="grid gap-4 sm:grid-cols-3">
      <Field label="Артикул" name="sku" defaultValue={item?.sku} required maxLength={48} />
      <Choice label="Единица учёта" name="unit" options={options} defaultValue={item?.unit ?? 'шт.'} required />
      <Field label="Цена, ₽" name="price" defaultValue={item ? item.typedPrice??(item.price/100).toFixed(2) : ''} inputMode="decimal" required />
    </div>
    <PresetField name="material" defaultValue={item?.material}/>
    <div className="form-grid">
      <Choice label="Конструкция в наряде" name="journal_kind" defaultValue={item?.journal_kind||'ask'}
        options={[['ask','Выбрать в наряде'],['single','Отдельные изделия'],['bridge','Мост по звеньям'],['model','Модель без зубов'],['repair','Ремонт'],['kit','Комплект']]} />
      <Choice label="Система импланта" name="implant_mode" defaultValue={item?implantMode(item):'hidden'} options={modeOptions} />
      <Choice label="Оттенок" name="shade_rule" defaultValue={item?.shade_rule||'auto'} options={shadeOptions} />
      <Choice label="Выбор материала" name="material_rule" defaultValue={item?.material_rule||'optional'} options={modeOptions} />
    </div>
    <p className="text-sm text-muted-foreground">По конструкции оттенок обязателен для отдельных изделий и мостов, скрыт для моделей и необязателен для остальных работ. Фиксированный материал подставляется из каталога.</p>
    <details className="space-y-3 rounded-lg border p-3 text-sm" open={!!item?.no_input_reason}>
      <summary className="cursor-pointer font-medium">Работа без исходника</summary>
      <p className="text-muted-foreground">Заполните основание, чтобы разрешить выбор «Без исходника» в наряде. Техник увидит его в задании и при печати. Для отмены разрешения очистите поле.</p>
      <div className="field">
        <Label htmlFor={reasonId}>Основание по шаблону</Label>
        <Textarea id={reasonId} name="no_input_reason" defaultValue={item?.no_input_reason}
          maxLength={240} placeholder="Например, стандартный комплект по артикулу" />
      </div>
    </details>
    <Problem>{mutation.error}</Problem>
    {conflict&&<CatalogConflict before={basis} latest={conflict} accept={e=>reconcile(e.currentTarget.form)}/>}
    <Footer className={dialog?undefined:'flex justify-end'}><Button type="submit" disabled={mutation.pending||!!conflict}>Сохранить</Button></Footer>
  </form>}</Result>
}

export function CatalogPicker({ owner, csrf, clinic, doctor, onAdd, remaining, disabled=false, addLabel='Добавить в заказ', triggerLabel='Каталог', blockedReason, showPlan=false }) {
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
      <PopoverTrigger asChild><Button type="button" variant="outline" disabled={disabled}><ListPlus />{triggerLabel}</Button></PopoverTrigger>
      <PopoverContent align="end" sideOffset={4} aria-label="Подбор позиций" className="catalog-picker">
        <CatalogPickerList selected={selected} setSelected={setSelected} limit={limit} clinic={clinic} doctor={doctor} blockedReason={blockedReason} showPlan={showPlan} />
        <div className="flex flex-wrap items-center justify-between gap-2 border-t p-2">
          {owner?<Button type="button" variant="ghost" size="sm" onClick={()=>{setOpen(false);setNewItem(true)}}><Plus />Добавить в каталог</Button>:<span />}
          <Button type="button" size="sm" disabled={!count || disabled} onClick={()=>add(Object.values(selected))}>
            {addLabel}{count?' · '+count:''}
          </Button>
        </div>
      </PopoverContent>
    </Popover>
    {owner && <Dialog open={newItem} onOpenChange={setNewItem}>
      {newItem && <DialogContent>
        <DialogHeader><DialogTitle>Новая позиция каталога</DialogTitle><DialogDescription>Укажите артикул, единицу и цену.</DialogDescription></DialogHeader>
        <CatalogForm dialog csrf={csrf} onSave={async result=>{
          try {
            const item=await api('catalog',{id:result.id,portal:1,...(clinic?{clinic}:{}),...(doctor?{doctor_id:doctor}:{})})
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

function CatalogPickerList({ selected,setSelected,limit,clinic,doctor,blockedReason,showPlan }) {
  const search=useCatalogSearch(true,clinic,doctor)
  const baseId=useId()
  const count=Object.keys(selected).length
  return <>
    <div className="p-2"><CatalogSearch search={search} /></div>
    <div className="max-h-80 overflow-y-auto">
      <Result state={search.state}>{data=>data.rows.length?<ul className="divide-y">
        {data.rows.map(item=>{
          const checked=Boolean(selected[item.id])
          const reason=blockedReason?.(item)
          const id=baseId+item.id
          return <li className="flex items-center gap-3 px-3 py-2.5 hover:bg-muted" key={item.id}>
            <Checkbox id={id} checked={checked} disabled={!!reason||(!checked&&count>=limit)} aria-label={'Выбрать '+item.name}
              onCheckedChange={next=>setSelected(current=>{
                const updated={...current}
                if (next) updated[item.id]=item
                else delete updated[item.id]
                return updated
              })} />
            <label htmlFor={id} className="min-w-0 flex-1 cursor-pointer text-sm">
              <span className="block font-medium">{item.name}</span>
              <span className="block text-xs text-muted-foreground">{item.sku} · {item.pricing_source==='doctor'&&'Тариф врача · '}
                {reason||(!Number(item.price)?'Нужна оценка':rub(item.price)+' / '+item.unit)}</span>
              {showPlan&&<PlanHint steps={item.template_steps}/>}
            </label>
          </li>
        })}
      </ul>:<Empty icon={Package} title={search.query?'Ничего не найдено':'Каталог пока пуст'} />}</Result>
    </div>
    <CatalogPages search={search} count={search.state.data?.count ?? 0} />
  </>
}

function ClinicRule({party,mutation,onSaved,reload}) {
  const [direction,choose]=useState(party.catalog_markup?'markup':party.catalog_discount?'discount':'none')
  const [conflict,setConflict]=useState(false)
  return <Card className="mb-4 shadow-none">
    <CardHeader><CardTitle>Общий прайс · {ruleText(party.catalog_markup-party.catalog_discount)}</CardTitle></CardHeader>
    <CardContent className="space-y-3">
      <form className="flex flex-wrap items-end gap-3" onSubmit={event=>{
        event.preventDefault()
        mutation.send('clinic-discount',{clinic:party.id,direction,revision:party.pricing_revision,...fields(event.currentTarget)},
          ()=>{onSaved();reload()},failure=>setConflict(failure.status===409))
      }}>
        <Choice label="Правило клиники" value={direction} onValueChange={choose}
          options={[['none','Без корректировки'],['discount','Скидка'],['markup','Надбавка']]} />
        {direction!=='none'&&<Field label="Процент, %" name="percent" required inputMode="decimal"
          defaultValue={((party.catalog_discount||party.catalog_markup)/100)||''} />}
        <Button type="submit" disabled={mutation.pending||conflict}>Сохранить правило</Button>
        {conflict&&<Button type="button" variant="outline" onClick={()=>{mutation.setError('');reload()}}>Загрузить сохранённое правило</Button>}
      </form>
      <p className="text-sm text-muted-foreground">Процент считается один раз за наряд, только по работам из общего прайса. Сначала применяется цена врача, если её нет — цена клиники.</p>
    </CardContent>
  </Card>
}

export function ClinicPricing({ id,csrf }) {
  const clinic=useQuery('clinic-pricing',{clinic:id})
  const doctors=useQuery('clinic-doctors',{clinic:id})
  const [doctor,selectDoctor]=useState('')
  const search=useCatalogSearch(false,id,doctor)
  const mutation=useMutation(csrf)
  const [editing,setEditing]=useState(null)
  const [saved,setSaved]=useState('')
  function refresh() {
    setEditing(null)
    setSaved('Прайс сохранён')
    search.state.refresh()
  }
  return <Result state={clinic}>{party=><>
    <Heading title="Прайс клиники" description={party.name} back="#/clinics" />
    <ClinicSections id={id} current="pricing" />
    <ClinicRule key={party.id+party.pricing_revision} party={party} mutation={mutation} onSaved={refresh} reload={clinic.refresh} />
    {!editing&&<Problem>{mutation.error}</Problem>}
    {saved&&<p role="status" className="mb-3 text-sm text-muted-foreground">{saved}</p>}
    <section className="panel" aria-label="Прайс клиники">
      <div className="flex flex-wrap items-end gap-4 p-4">
        <Result state={doctors}>{rows=>rows.length>0&&<Choice className="w-full max-w-sm" label="Цены для"
          value={doctor||'all'} options={[['all','Вся клиника'],...rows.map(d=>[d.id,[d.name,d.specialty].filter(Boolean).join(' · ')])]}
          onValueChange={value=>{selectDoctor(value==='all'?'':value);search.setPage(1);setSaved('')}}/>}</Result>
        <CatalogSearch search={search} className="max-w-sm"/>
      </div>
      <Result state={search.state}>{data=>data.rows.length?<Table className="min-w-[590px]">
        <TableHeader><TableRow><TableHead>Позиция</TableHead><TableHead>Общий прайс</TableHead><TableHead>Цена клиники</TableHead>
          <TableHead>К оплате за ед.</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{data.rows.map(item=>{
          const disabled=search.pending||!!doctor&&!item.active
          const edit=()=>{setSaved('');mutation.setError('');setEditing(item)}
          return <TableRow key={item.id}>
          <TableCell><button type="button" className="table-link text-left" disabled={disabled} onClick={edit}>{item.name}</button>
            <small className="block text-muted-foreground">{item.sku}{!item.active&&' · В архиве'}</small></TableCell>
          <TableCell>{rub(item.list_price)}</TableCell><TableCell>{item.clinic_price===null?'—':rub(item.clinic_price)}</TableCell>
          <TableCell className="font-medium">{rub(item.price)}
            {doctor&&<small className="block text-muted-foreground">{item.pricing_source==='doctor'?'Тариф врача':
              item.doctor_rate?'Вне срока тарифа врача':item.clinic_price!==null?'Прайс клиники':'Общий прайс'}</small>}
          </TableCell>
          <TableCell className="text-right"><Actions label={'Действия '+item.sku} disabled={disabled} items={[
            {text:doctor?'Цена врача':'Изменить',icon:Pencil,onSelect:edit},
          ]}/></TableCell>
        </TableRow>})}</TableBody>
      </Table>:<Empty icon={Package} title="Позиции не найдены" />}</Result>
      <CatalogPages search={search} count={search.state.data?.count??0} />
    </section>
    {editing&&<RateEditor id={id} partyName={party.name} item={editing} doctor={doctor}
      doctorName={doctors.data?.find(d=>d.id===doctor)?.name} csrf={csrf}
      close={changed=>{if(changed)refresh();else {setEditing(null);search.state.refresh()}}}/>}
  </>}</Result>
}

function RateEditor({id,partyName,item,doctor,doctorName,csrf,close}) {
  const [editing,setEditing]=useState(item)
  const mutation=useMutation(csrf)
  const refresh=()=>close(true)
  const [comparison,setComparison]=useState(null)
  function savePrice(input) {
    if (comparison) return
    if (doctor) {
      mutation.send('clinic-doctor-rate',{clinic:id,doctor_id:doctor,catalog_id:editing.id,
        revision:editing.doctor_rate?.revision??0,...input},refresh)
      return
    }
    const {tariff_revision,contract_revision,pricing_revision}=editing
    mutation.send('clinic-catalog-price',{clinic:id,item:editing.id,tariff_revision,contract_revision,pricing_revision,...input},
      refresh,async error=>{
        if (error.status!==409) return
        try {
          const current=await api('catalog',{clinic:id,id:editing.id,clinic_context:1})
          setComparison(current)
        } catch (failure) { mutation.setError(failure.message) }
      })
  }
  return <Dialog open onOpenChange={open=>{if(!open&&!mutation.pending)close(false)}}>
      {editing&&<DialogContent>
        <DialogHeader><DialogTitle>{doctor?'Цена врача':'Индивидуальная цена'}</DialogTitle><DialogDescription>
          {partyName} · {doctor&&doctorName+' · '}{editing.name}</DialogDescription></DialogHeader>
        <form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          savePrice(fields(event.currentTarget))
        }}>
          <div className="space-y-1 rounded-lg border p-3 text-sm">
            <p>Общий прайс · {rub(editing.list_price)}</p>
            <p>Клиника · {editing.clinic_price==null?'По условиям общего прайса':rub(editing.clinic_price)}</p>
            {doctor&&<p>Врач · {editing.doctor_rate?rub(editing.doctor_rate.price):'Без отдельного тарифа'}</p>}
            <p className="font-semibold">Сейчас за единицу · {rub(editing.price)}</p>
            <p className="text-muted-foreground">Изменится только цена {doctor?'врача':'этой клиники'} для новых нарядов.</p>
          </div>
          <Field label="Цена за единицу, ₽" name="price" required inputMode="decimal" defaultValue={((editing.doctor_rate?.price??editing.price)/100).toFixed(2)} />
          {doctor&&<>
            <div className="grid gap-3 sm:grid-cols-2">
              <Field type="date" label="Действует с" name="valid_from" required defaultValue={editing.doctor_rate?.valid_from||labDay()}/>
              <Field type="date" label="По включительно" name="valid_to" defaultValue={editing.doctor_rate?.valid_to||''}/>
            </div>
            <p className="text-sm text-muted-foreground">Без даты окончания цена действует бессрочно. После этой даты вернётся цена клиники или общего прайса. Сохранённые наряды не изменятся.</p>
          </>}
          <Problem>{mutation.error}</Problem>
          {comparison&&<section aria-label="Сверка прайса" className="space-y-2 rounded-lg border p-3 text-sm">
            <p>{comparison.name} · {comparison.sku} · {comparison.unit}</p>
            <p>Было {rub(editing.price)} · сейчас <strong>{rub(comparison.price)}</strong></p>
            <p>{comparison.clinic_price===null?'Сейчас действует общий прайс с условиями клиники.':'Сейчас действует индивидуальная цена.'} Введённая сумма сохранена в форме.</p>
            <Button type="button" variant="outline" onClick={()=>{setEditing(comparison);setComparison(null);mutation.setError('')}}>Сверить и продолжить</Button>
          </section>}
          <DialogFooter className="sm:flex-wrap">
            {!doctor&&editing.clinic_price!==null&&<DeleteButton className="h-auto min-h-9 whitespace-normal" disabled={mutation.pending||!!comparison}
              onClick={()=>savePrice({remove:true})}>Убрать индивидуальную цену</DeleteButton>}
            <Button type="submit" disabled={mutation.pending||!!comparison}>Сохранить</Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
}
