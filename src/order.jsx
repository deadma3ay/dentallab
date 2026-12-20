import { ConstructionMaterials } from './construction-materials'
import { RepeatWorks } from './repeat-works'
import { OrderRemoval, orderRemovalItems } from './order-removal'
import { OrderEditDialog, OrderEditHistory, OrderEditPage } from './order-edit'

import { OrderPrices } from './order-prices'
import { OrderPaymentButton, OrderPaymentDialog, RecordedPayment } from './invoice-payment'
import { OrderSamples } from './samples'
import { pointLabel } from './delivery-point'
import { ruleText, workTotal } from './journal-amounts'
import { IntakeDecision } from './auto-intake'
import { Ask, OrderQuestions } from './clarifications'
import { itemExecution } from './order-team'
import { CardDescription, CardStatus, CardTimeline, OrderOverview } from './order-overview'
import { useEffect, useRef, useState } from 'react'
import { Fittings } from './fittings'
import { ArrowRight, Building2, CalendarDays, Check, Copy, File, FileText, Flag, MapPin, Pencil } from 'lucide-react'
import { Button } from '@/components/ui/button'

import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'

import { Reserve, quantity } from './stock'
import { PlanHint } from './catalog'
import { AppendWorks } from './portal-basket'
import { HandoffPapers, IssueDocuments } from './document-preview'
import { Documents } from './document-register'
import { IssueWorkOrder } from './work-order'
import { OrderProduction } from './production'

import { OrderCosts } from './order-costs'

import { WarrantyPanel, WarrantySourceForm } from './warranty'
import { CadFiles } from './cad'
import { isClinicActivityPath } from './clinic-sections'

import { Actions, Empty, Heading, Problem, Result, Status, date, managesClinics, rub, sourceName } from './ui'

function ReferenceNumber({value,label}) {
  const [notice,setNotice]=useState('')
  const number=useRef(null)
  useEffect(()=>{
    if (!notice) return
    const id=setTimeout(()=>setNotice(''),2500)
    return ()=>clearTimeout(id)
  },[notice])
  if (!value) return '—'
  async function copy() {
    try {
      await navigator.clipboard.writeText(value)
      setNotice('Скопировано')
    } catch {
      if (!number.current) return
      window.getSelection()?.selectAllChildren(number.current)
      setNotice('Скопируйте выделенный номер')
    }
  }
  const Icon=notice==='Скопировано'?Check:Copy
  return <span className="order-reference">
    <span ref={number}>{value}</span>
    <Button type="button" variant="ghost" size="icon-xs" aria-label={'Скопировать '+label.toLowerCase()} title="Скопировать"
      onClick={copy} className="text-accent-foreground">
      <Icon aria-hidden="true" className={'size-4 '+(notice==='Скопировано'?'text-emerald-700':'')}/>
    </Button>
    <span role="status">{notice}</span>
  </span>
}

function OrderFacts({order,canManage}) {
  const [last,first]=(order.doctor||'').trim().split(/\s+/)
  const initials=((first?.[0]??'')+(last[0]??'')).toLocaleUpperCase('ru')
  const urgent=order.priority==='urgent'
  const code=order.handover_mode||/^DL-[A-F0-9]{12}$/.test(order.case_code)
  const reference=order.clinic_reference||(!code&&order.case_code)
  const label=reference?'Номер работы в клинике':'Код наряда'
  const extraCode=order.clinic_reference&&order.case_code&&order.case_code!==order.clinic_reference
  return <div className="order-data">
    <dl className="order-facts" aria-label="Данные наряда">
      <div className="fact-doctor">
        <dt><span aria-hidden="true">{initials||'—'}</span>Врач:</dt>
        <dd>{order.doctor||'—'}</dd>
      </div>
      <div>
        <dt><File aria-hidden="true"/>От клиники:</dt>
        <dd>{order.source==='digital'?'Скан или файл':order.source==='physical'?'Слепок или модель':sourceName(order.source)}</dd>
      </div>
      <div>
        <dt><CalendarDays aria-hidden="true"/>Срок сдачи:</dt>
        <dd className="text-primary proportional-nums">{date(order.due_on)}</dd>
      </div>
      <div>
        <dt><Flag aria-hidden="true"/>Приоритет:</dt>
        <dd><span className="order-priority" data-urgent={urgent}>{urgent?'Срочный':'Обычный'}</span></dd>
      </div>
      <div className="fact-number">
        <dt>{label}:</dt>
        <dd><ReferenceNumber key={reference||order.case_code} label={label} value={reference||order.case_code}/>
          {canManage&&order.clinic_reference&&order.reference_duplicate_of&&<a className="table-link block text-sm" href={'#/orders/'+order.reference_duplicate_of}>Предыдущий наряд с этим номером</a>}
        </dd>
      </div>
    </dl>
    {(order.branch||order.result_point||extraCode)&&<dl className="order-fact-extras">
      {order.branch&&<div><dt><Building2 aria-hidden="true"/>Филиал:</dt>
        <dd>{[order.branch.name,order.branch.address].filter(Boolean).join(' · ')}</dd></div>}
      {order.result_point&&<div><dt><MapPin aria-hidden="true"/>Точка выдачи:</dt><dd>{pointLabel(order.result_point)}</dd></div>}
      {extraCode&&<div><dt>Код наряда:</dt><dd><ReferenceNumber label="Код наряда" value={order.case_code}/></dd></div>}
    </dl>}
  </div>
}

const transitionLabels = {
  waiting: 'Запросить исходные данные', accepted: 'Принять наряд', modeling: 'Начать моделирование',
  production: 'Передать в производство', quality: 'Передать на контроль', ready: 'Отметить готовым',
  transferred: 'Отметить передачу', delivered: 'Отметить доставку', closed: 'Завершить наряд', canceled: 'Отменить наряд',
}
const activeWork = ['accepted','modeling','production','quality']
const positionState = {unplanned:'Нужен план',queued:'В очереди',blocked:'Ожидает материал',active:'В работе',finished:'Ожидает контроль',
  ready:'Готова',delivery_scheduled:'Доставка назначена',transferred:'Передана в доставку',delivery_failed:'Проблема при доставке',
  delivered:'Доставлена',canceled:'Отменена'}
const priceLabels={doctor:'Тариф врача',contract:'Индивидуальный прайс',discount:'Прайс со скидкой',override:'Ручная корректировка'}

function MissingPlan({order,owner,open}) {
  if (!order.planned_production||!['accepted','production'].includes(order.status)) return null
  const missing=order.items.filter(item=>item.production_state==='unplanned'&&!item.canceled_at)
  if (!missing.length) return null
  return <section aria-label="Нужен план" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-4 text-sm">
    <div className="min-w-0 flex-1 basis-64">
      <h2 className="font-semibold">Нужен план работ</h2>
      <ul className="my-1.5 space-y-1 [overflow-wrap:anywhere]">{missing.map(item=><li key={item.id}>
        {item.name}{item.teeth?' · '+item.teeth:''}{item.template_steps>0?' · доступен шаблон':''}
      </li>)}</ul>
      <p className="text-muted-foreground">
        {order.production_paused_at?'Производство на паузе. Продолжить планирование можно после возобновления.':
          owner?'Задайте операции для каждой позиции. После выполнения работ понадобится контроль качества.':
          'Владелец лаборатории должен назначить операции на вкладке «Работы».'}
      </p>
    </div>
    {owner&&!order.production_paused_at&&<Button size="sm" onClick={open}>Составить план</Button>}
  </section>
}

function OfficeRequest({order,owner,busy,accept,price,refresh}) {
  if (!order.inquiry) return null
  const items=order.items.filter(item=>!item.canceled_at)
  const unpriced=items.some(item=>!item.unit_price&&!item.no_charge)
  const missing=items.filter(item=>!item.template_steps)
  const templates=new Map(missing.filter(item=>item.catalog_item_id).map(item=>[item.catalog_item_id,item.name]))
  const canAccept=order.next.includes('accepted')
  if (order.inquiry.tooth_conflict) return <section aria-label="Проверка состава" className="mb-4 space-y-3 rounded-xl border bg-card p-4 text-sm">
    <Problem>{order.inquiry.tooth_conflict}</Problem>
    <p>Сверьте номера зубов с врачом. Разрешённые сочетания проверяет владелец в прайсе, в разделе «Работы на одном зубе».</p>
    <div className="flex flex-wrap gap-2">
      {owner&&[...new Map(items.filter(i=>i.catalog_item_id&&i.teeth).map(i=>[i.catalog_item_id,i.name]))].map(([id,name])=>
        <Button key={id} size="sm" variant="outline" asChild><a className="max-w-full" href={'#/catalog/'+id+'?order='+order.id}>
          <span className="truncate">{name} · Прайс</span></a></Button>)}
      <Button size="sm" onClick={refresh} disabled={busy}>Проверить ещё раз</Button>
    </div>
  </section>
  if (!canAccept&&!templates.size&&!unpriced) return null
  return <section aria-label="Приёмка наряда" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-4 text-sm">
    <div className="min-w-0 flex-1 basis-64">
      <h2 className="font-semibold">{unpriced?'Нужно согласовать цену':missing.length?'Нужен план работ':'Заявка готова к приёмке'}</h2>
      <p className="mt-1 text-muted-foreground [overflow-wrap:anywhere]">{unpriced?
        'Владелец назначает цену или подтверждает бесплатную работу.':templates.size?
        'Владелец может добавить план в прайсе. Он будет действовать и для следующих нарядов.':missing.length?
        'После приёмки владелец назначит операции вручную. Без плана — '+[...new Set(missing.map(item=>item.name))].join(', ')+'.':
        'После приёмки появятся задания и резерв материалов.'}</p>
    </div>
    {unpriced?owner&&<Button size="sm" disabled={busy} onClick={price}>Указать цену</Button>:
      canAccept&&<Button size="sm" variant={owner&&templates.size?'outline':'default'} disabled={busy} onClick={accept}>
        {missing.length?'Принять с ручным планированием':'Принять наряд'}</Button>}
    {!!templates.size&&<div className="w-full space-y-2 border-t pt-3">
      {[...templates].map(([id,name])=><div key={id} className="flex flex-wrap items-center justify-between gap-2">
        <span className="min-w-0 [overflow-wrap:anywhere]">{name} · Нет плана работ</span>
        {owner&&<Button asChild size="sm"><a href={'#/catalog/'+id+'?order='+order.id}>Открыть в прайсе</a></Button>}
      </div>)}
      {!owner&&<Button size="sm" variant="outline" disabled={busy} onClick={refresh}>Проверить ещё раз</Button>}
    </div>}
  </section>
}

function displayOrderLines(order) {
  if (order.handover_mode) return order.items
  const lines=[]
  const repeated=new Map()
  for (const item of order.items) {
    if (item.construction!=='single'||item.canceled_at||item.fitting_id||!item.teeth||!item.sku||
      (order.team?.some(task=>String(task.item_id)===String(item.id))&&order.status!=='new')) {
      lines.push(item)
      continue
    }
    const key=JSON.stringify([item.name,item.sku,item.material,item.shade,item.implant_system,
      item.work_content,item.unit,item.unit_price,item.no_charge,item.production_state,item.applied_bp,item.no_input_reason])
    const previous=repeated.get(key)
    if (previous) {
      previous.quantity=Number(previous.quantity)+Number(item.quantity)
      previous.price_adjustment=Number(previous.price_adjustment||0)+Number(item.price_adjustment||0)
      previous.teeth+=', '+item.teeth
    } else {
      const row={...item}
      repeated.set(key,row)
      lines.push(row)
    }
  }
  return lines
}

export function Order({ id, params, user, csrf }) {
  const [recorded,setRecorded]=useState(null)
  const result = useQuery('order', { id },user.role==='owner'&&params.get('tab')==='stock'?30000:0)
  const update = useMutation(csrf)
  const canViewWarranty=user.role!=='administrator'
  const sections=[
    ['main','Основное'],['work','Работы'],
    ...(managesClinics(user.role)?[['stock','Материалы']]:[]),
    ...(user.role==='owner'?[['costs','Себестоимость']]:[]),
    ['files','Файлы'],['docs','Документы'],['history','История'],
    ...(canViewWarranty&&result.data?.warranty_item_ids?.length?[['warranty','Рекламации']]:[])
  ]
  const tab=sections.find(([key])=>key===params.get('tab'))?.[0]??'main'
  function setTab(value) {
    const next=new URLSearchParams(params)
    next.delete('sample')
    if (value==='main') next.delete('tab')
    else next.set('tab',value)
    window.location.hash='#/orders/'+id+(next.size?'?'+next:'')
  }
  const [removal,setRemoval]=useState(null)
  const [editing,setEditing]=useState(null)
  const [showWait, setShowWait] = useState(false)
  const [showPricing, setShowPricing] = useState(false)
  const [selectedPlaces,setSelectedPlaces]=useState([])
  const isOwner = user.role === 'owner'
  const canManage=managesClinics(user.role)
  const canOpenEditor=canManage&&result.data?.status!=='canceled'&&
    (result.data?.edit?.allowed||result.data?.edit?.reason)
  const from = params.get('from')
  const back = from === '#/' || (canManage && /^#\/analytics(?:\?|$)/.test(from ?? '')) || isClinicActivityPath(from) || /^#\/(?:orders|production|messages(?:\/clinic)?)(?:\?|$)/.test(from ?? '') ? from :
    user.journal?'#/journal/'+id:'#/orders'
  const places=result.data?.office_samples?.samples||[]
  const placeIds=places.filter(p=>places.length===1||selectedPlaces.includes(p.id)).map(p=>p.id)
  const save = (action, data, after) => update.send(action, { id, ...data,
    ...(action==='order-catalog'&&places.length?{sample_ids:placeIds}:{}) }, async response => {
    if (action==='order-catalog') setSelectedPlaces([])
    await after?.(response)
    if (action !== 'issue') result.refresh()
  })
  function openEditor(nextValue) {
    const next=new URLSearchParams(params)
    if (nextValue) next.set('mode','edit')
    else next.delete('mode')
    window.location.hash='#/orders/'+id+(next.size?'?'+next:'')
  }
  const editingPage=params.get('mode')==='edit'

  return <Result state={result}>{order => editingPage&&canManage&&order.edit?.allowed
    ? <OrderEditPage key={order.id} order={order} csrf={csrf} close={()=>openEditor(false)}
      saved={()=>{openEditor(false);update.setError('');setSelectedPlaces([]);result.refresh()}}/>
    : <>
    <Heading title={'Наряд № ' + order.number} description={<CardDescription order={order}/>} back={back}
      besideTitle={<div className="order-status-actions inline-flex min-w-0 max-w-full items-center gap-2">
        <CardStatus order={order} office={canManage}/>
        {(canOpenEditor||order.next.length>0||order.can_delete)&&<Actions label="Действия с нарядом" disabled={update.pending}
          items={[...(canOpenEditor?[{text:'Редактировать наряд',icon:Pencil,onSelect:()=>order.edit.allowed?openEditor(true):setEditing(order)}]:[]),
            ...order.next.filter(value=>value!=='canceled').map(value => ({
            text: transitionLabels[value], icon: ArrowRight,
            onSelect: () => value==='waiting' ? setShowWait(true) : value==='accepted'&&order.intake?.requires_handover?
              window.location.hash='#/journal/'+order.id:save('status',{status:value,intake_version:order.intake?.version,
                inquiry_version:value==='accepted'?order.inquiry?.version:undefined}),
          })),...orderRemovalItems(order,setRemoval)]} />}
      </div>}>
      {order.original_order&&<Button size="sm" variant="outline" asChild><a href={'#/orders/'+order.original_order.id+(canViewWarranty?'?tab=warranty':'')}>
        Рекламация к наряду № {order.original_order.number}</a></Button>}
    </Heading>
    <CardTimeline order={order}/>
    <div className="mb-3"><Problem>{update.error}</Problem>
      {canManage&&recorded?.id===id&&<RecordedPayment payment={recorded} clear={()=>setRecorded(null)}/>}
      <IntakeDecision order={order}/>
      {canManage&&tab==='main'&&<OfficeRequest order={order} owner={isOwner} busy={update.pending} refresh={result.refresh}
        price={()=>setShowPricing(true)} accept={()=>save('status',{status:'accepted',inquiry_version:order.inquiry.version})}/>}
      {canManage&&(!isOwner||tab!=='work')&&<MissingPlan order={order} owner={isOwner} open={()=>setTab('work')}/>}
      {canManage&&tab==='main'&&order.office_samples&&<div className="mb-4">
        <OrderSamples key={order.office_samples.version} order={order.office_samples} target={params.get('sample')} csrf={csrf} refresh={result.refresh}/>
      </div>}
      <OrderOverview hideScan order={order} owner={isOwner} office={canManage} main={tab==='main'} open={()=>setTab('files')}
        csrf={csrf} refresh={result.refresh}/>
      {(order.intake||order.inquiry)&&update.error&&<Button size="sm" variant="outline" onClick={()=>{update.setError('');result.refresh()}}>Обновить заявку</Button>}
    </div>
    <Tabs value={tab} onValueChange={setTab} className="panel gap-0">
      <div className="order-sections">
        <div className="section-picker border-b p-4">
          <Select value={tab} onValueChange={setTab}>
            <SelectTrigger aria-label="Раздел наряда"><SelectValue/></SelectTrigger>
            <SelectContent>{sections.map(([key,title])=><SelectItem key={key} value={key}>{title}</SelectItem>)}</SelectContent>
          </Select>
        </div>
        <TabsList className="line-tabs" aria-label="Разделы наряда">
          {sections.map(([key,title])=><TabsTrigger key={key} value={key}>{title}</TabsTrigger>)}
        </TabsList>
      </div>
      <TabsContent value="main">
        {order.comment&&<div className="border-b px-5 py-3 text-sm"><p className="font-medium">Комментарий к наряду</p>
          <p className="mt-1 whitespace-pre-wrap [overflow-wrap:anywhere]">{order.comment}</p></div>}
        <OrderQuestions order={order} csrf={csrf} refresh={result.refresh} office={canManage} ask={()=>setShowWait(true)}/>
        {order.intake?.tooth_conflict&&<div className="mx-5 mt-4"><Problem>{order.intake.tooth_conflict}</Problem></div>}
        {order.intake&&(!order.intake.priced||order.intake.missing_plans>0)&&<div className="mx-5 mt-4 space-y-1 rounded-lg border p-3 text-sm">
          {!order.intake.priced&&<p>В разделе «Скорректировать цены» владелец назначает цену или согласует бесплатную работу.</p>}
          {order.intake.missing_plans>0&&<p>Без шаблона · {order.intake.missing_plans}. {order.intake.request?
            'Для приёмки владелец добавляет план работ в прайсе.':'После приёмки владелец задаёт операции во вкладке «Работы».'}</p>}
        </div>}
        {order.handover_mode&&order.planned_production&&<div className="mx-5 mt-4">
          <Fittings orderId={order.id} csrf={csrf} onUpdate={result.refresh}/>
        </div>}
        <OrderFacts order={order} canManage={canManage}/>
        <TableToolbar className="border-t">
          <h2 className="font-[650]">Позиции</h2>
          <div className="flex flex-wrap gap-2">
            {canManage&&!user.journal&&!user.portal_pricing&&<RepeatWorks key={order.id} office order={order} csrf={csrf}/>}
            {!order.warranty&&['new','waiting'].includes(order.status)&&<>
              {!order.handover_mode&&<AppendWorks order={order} owner={isOwner} csrf={csrf} showPlan={canManage}
                disabled={update.pending||order.items.length>=20||order.clarification_pending||!!places.length&&!placeIds.length} save={save} error={update.error} onRefresh={()=>update.setError('')}/>}
              {isOwner&&<Button variant="outline" size="sm" onClick={()=>setShowPricing(true)}>Скорректировать цены</Button>}
            </>}
          </div>
        </TableToolbar>
        {places.length>0&&order.office_samples?.unaccepted&&<div className="space-y-2 px-5 pb-4 text-sm">
          {places.length===1?'Для новых работ будет использован тот же слепок.':<>
            <p>Перед добавлением работ выберите нужные для них слепки.</p>
            {places.map(p=><Label key={p.id}><Checkbox checked={placeIds.includes(p.id)} onCheckedChange={checked=>
              setSelectedPlaces(checked?[...placeIds,p.id]:placeIds.filter(id=>id!==p.id))}/>
              Место {p.number} · {p.contents}</Label>)}
          </>}
        </div>}
        {canManage&&!order.handover_mode&&['new','waiting'].includes(order.status)&&order.items.some(i=>i.template_steps!=null&&!i.canceled_at)&&<p className="px-5 pb-4 text-sm text-muted-foreground">
          При приёмке Dental создаст задания по шаблонам. Для остальных позиций владелец может составить план на вкладке «Работы».
        </p>}
        <Table aria-label="Позиции наряда" className="order-lines min-w-[590px]">
          <TableHeader><TableRow><TableHead>Конструкция</TableHead><TableHead>Зубы FDI</TableHead><TableHead>Материал</TableHead><TableHead>Оттенок</TableHead><TableHead>Количество</TableHead>
            {order.planned_production&&<TableHead>Состояние</TableHead>}<TableHead className="text-right">Сумма</TableHead></TableRow></TableHeader>
          <TableBody>{displayOrderLines(order).map(item => <TableRow key={item.id}>
            <TableCell className="order-item-name font-medium">{item.name}{item.sku&&<div className="text-xs text-muted-foreground">{item.sku}</div>}
              {!order.handover_mode&&item.construction&&<div className="text-xs text-muted-foreground">
                {{single:'Отдельное изделие',bridge:'Мост',model:'Модель без зубов'}[item.construction]}</div>}
              {canManage&&['new','waiting'].includes(order.status)&&!item.canceled_at&&<PlanHint steps={item.template_steps}/>}
              {item.no_input_reason&&<div className="whitespace-normal break-words text-xs text-muted-foreground">Без исходника · {item.no_input_reason}</div>}
              {item.work_content&&<div className="whitespace-normal break-words">{item.work_content}</div>}
              {item.implant_system&&<div className="text-xs text-muted-foreground">Система импланта · {item.implant_system}</div>}</TableCell>
            <TableCell data-label="Зубы FDI">{item.teeth || '—'}</TableCell><TableCell data-label="Материал">{item.material || '—'}</TableCell>
            <TableCell data-label="Оттенок">{item.shade || '—'}</TableCell><TableCell data-label="Количество">{item.quantity} {item.unit}</TableCell>
            {order.planned_production&&<TableCell data-label="Состояние" className="max-w-60 whitespace-pre-line [overflow-wrap:anywhere]">{item.fitting_id?'Назначена примерка':
              item.production_state==='delivered'&&order.handover_mode==='self'?'Выдана':
              order.team&&['queued','active','blocked'].includes(item.production_state)?
                itemExecution(order,item,positionState[item.production_state]):positionState[item.production_state]}</TableCell>}
            <TableCell data-label="Сумма" className="text-right">{item.canceled_at?'Не начислено':item.no_charge?'Без оплаты':order.unpriced&&!Number(item.unit_price)?'Нужна оценка':rub(workTotal(item))}
              {!!item.price_adjustment?<small className="block text-muted-foreground">{item.applied_bp?ruleText(item.applied_bp):
                item.price_adjustment<0?'Скидка':'Надбавка'} · {rub(Math.abs(item.price_adjustment))}</small>:
                !item.no_charge&&priceLabels[item.price_source||item.pricing_source]&&<small className="block text-muted-foreground">{priceLabels[item.price_source||item.pricing_source]}</small>}
            </TableCell>
          </TableRow>)}</TableBody>
        </Table>
        <div className="order-totals flex justify-end border-t px-5 py-4">
          {order.unpriced?<span className="text-sm font-medium">Итог после оценки всех позиций</span>:
            <OrderTotals order={order} csrf={csrf} refresh={result.refresh} onRecorded={setRecorded} />}
        </div>
      </TabsContent>
      <TabsContent value="work" data-register="">
        {isOwner&&order.warranty&&!order.has_cad_files&&!order.planned_production&&activeWork.includes(order.status)&&!order.warranty_source_ready&&
          <WarrantySourceForm order={order} csrf={csrf} onSave={result.refresh} />}
        {canManage&&<OrderProduction order={order} csrf={csrf} refresh={result.refresh} />}
      </TabsContent>
      {canManage&&<TabsContent value="stock"><ConstructionMaterials order={order} csrf={csrf}/>{isOwner&&<Reserve order={order}/>}</TabsContent>}
      {isOwner&&<TabsContent value="costs"><OrderCosts order={order} csrf={csrf} refresh={result.refresh} /></TabsContent>}
      <TabsContent value="files"><CadFiles orderId={id} csrf={csrf} onChange={result.refresh} /></TabsContent>
      <TabsContent value="docs" className="p-5">
        {order.warranty&&<p className="mb-4 text-sm text-muted-foreground">Работы выполняются по гарантии. Сумма к оплате {rub(0)}.</p>}
        <OrderDocuments key={order.id} user={user} order={order} canIssueDocuments={canManage} csrf={csrf} />
      </TabsContent>
      {canViewWarranty&&Boolean(order.warranty_item_ids?.length)&&<TabsContent value="warranty">
        <WarrantyPanel order={order} owner={isOwner} csrf={csrf} />
      </TabsContent>}
      <TabsContent value="history">
        {canManage&&<OrderEditHistory events={order.edit_history}/>}
        <TableToolbar><h2 className="font-semibold">История наряда</h2></TableToolbar>
        <Table aria-label="История наряда">
          <TableHeader><TableRow><TableHead>Статус</TableHead><TableHead>Автор</TableHead><TableHead>Дата и время</TableHead></TableRow></TableHeader>
          <TableBody>{order.history.map((entry,index) => <TableRow key={index}><TableCell><Status value={entry.status} />
            {entry.cancellation_reason&&<p className="mt-1 whitespace-normal break-words text-sm">{entry.cancellation_reason}</p>}
          </TableCell><TableCell>{entry.author}</TableCell><TableCell>{date(entry.created_at,true)}</TableCell></TableRow>)}</TableBody>
        </Table>

        {Boolean(order.operation_time_history?.length)&&<section className="border-t" aria-label="Исправления времени операций">
          <TableToolbar><h2 className="font-semibold">Исправления времени операций</h2></TableToolbar>
          <Table><TableHeader><TableRow><TableHead>Операция и причина</TableHead><TableHead>Время</TableHead>
            <TableHead>Начисление</TableHead><TableHead>Автор и дата</TableHead></TableRow></TableHeader>
            <TableBody>{order.operation_time_history.map(event=><TableRow key={event.id}>
              <TableCell className="whitespace-normal">{[event.name,event.item_name,event.teeth].filter(Boolean).join(' · ')}
                <small className="block text-muted-foreground">{event.reason}</small></TableCell>
              <TableCell>{event.previous_minutes} → {event.new_minutes} мин.</TableCell>
              <TableCell>{rub(event.previous_amount)} → {rub(event.new_amount)}</TableCell>
              <TableCell>{event.author} · {date(event.created_at,true)}</TableCell>
            </TableRow>)}</TableBody>
          </Table>
        </section>}
        {Boolean(order.material_change_history?.length)&&<section className="border-t" aria-label="Изменения материалов">
          <TableToolbar><h2 className="font-semibold">Изменения материалов</h2></TableToolbar>
          <Table><TableHeader><TableRow><TableHead>Операция и причина</TableHead><TableHead>До изменения</TableHead>
            <TableHead>После изменения</TableHead><TableHead>Автор и дата</TableHead></TableRow></TableHeader>
            <TableBody>{order.material_change_history.map(event=><TableRow key={event.id}>
              <TableCell className="whitespace-normal">{event.operation} · {event.item_name}
                <small className="block text-muted-foreground">{event.reason}</small></TableCell>
              <MaterialChangeCell snapshot={event.before_change} /><MaterialChangeCell snapshot={event.after_change} />
              <TableCell>{event.author} · {date(event.created_at,true)}</TableCell>
            </TableRow>)}</TableBody>
          </Table>
        </section>}
        {isOwner&&order.office_adjustments?.map((row,i)=><section key={i} aria-label="Условия при оформлении" className="space-y-2 border-t p-5 text-sm">
          <p className="font-semibold">При оформлении · {ruleText(row.clinic_bp)} → {ruleText(row.bp)}</p>
          <p className="break-words">{row.reason}</p>
          <p className="text-muted-foreground">{row.author} · {date(row.created_at,true)}</p>
        </section>)}
        {isOwner&&order.price_history?.length>0&&<section aria-label="История цен" className="border-t">
          <TableToolbar><h2 className="font-semibold">Корректировки цен</h2></TableToolbar>
          <Table className="order-price-history"><TableHeader><TableRow><TableHead>Позиция</TableHead><TableHead>Цена за ед.</TableHead>
            <TableHead>Причина</TableHead><TableHead>Автор и время</TableHead></TableRow></TableHeader>
            <TableBody>{order.price_history.map(row=><TableRow key={row.id}><TableCell>{[row.name,row.teeth].filter(Boolean).join(' · ')}</TableCell>
              <TableCell>{rub(row.previous_price)} → {row.no_charge?'Без оплаты':rub(row.new_price)}</TableCell><TableCell>{row.reason}</TableCell>
              <TableCell>{row.author} · {date(row.created_at,true)}</TableCell></TableRow>)}</TableBody>
          </Table>
        </section>}
      </TabsContent>
    </Tabs>
    <Dialog open={showWait} onOpenChange={setShowWait}>
      <DialogContent className="max-h-[90dvh] grid-cols-[minmax(0,1fr)] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Запросить исходные данные по наряду № {order.number}?</DialogTitle>
          <DialogDescription>{order.inquiry?.recipients.length?
            'В клинике запрос увидит только выбранный получатель. После отправки наряд перейдёт в ожидание ответа в Dental.':
            'При переводе в ожидание сотрудники клиники с доступом к наряду и администраторы лаборатории увидят уведомление в Dental.'}</DialogDescription>
        </DialogHeader>
        {order.inquiry&&!order.inquiry.pending&&<Ask key={order.inquiry.version} order={order} csrf={csrf}
          refresh={()=>{setShowWait(false);setTab('main');result.refresh()}}/>}
        {!order.inquiry&&<p className="text-sm">Вопрос клинике можно написать в переписке.</p>}
        <Problem>{update.error}</Problem>
        <DialogFooter className="border-t pt-4">
          <Button variant="outline" disabled={update.pending} onClick={()=>{setShowWait(false);setTab('chat')}}>Открыть переписку</Button>
          {order.status==='new'&&!order.inquiry?.recipients.length&&<Button disabled={update.pending}
            onClick={()=>save('status',{status:'waiting'},()=>setShowWait(false))}>Перевести в ожидание</Button>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
    {editing?.id===id&&<OrderEditDialog order={editing} csrf={csrf} close={()=>setEditing(null)}
      saved={()=>{setEditing(null);update.setError('');setSelectedPlaces([]);result.refresh()}}
      openTab={value=>{setEditing(null);setTab(value)}}/>}
    {removal&&<OrderRemoval decision={removal} close={()=>setRemoval(null)} csrf={csrf}
      onDone={deleted=>{if(deleted)window.location.hash=back;else result.refresh()}}/>}
    {showPricing&&<OrderPrices key={order.id} order={order} csrf={csrf} onClose={refresh=>{
      setShowPricing(false)
      if (refresh) result.refresh()
    }}/>}
  </>}</Result>
}

function MaterialChangeCell({ snapshot }) {
  return <TableCell className="whitespace-normal">{snapshot.name?<>{snapshot.name} · {snapshot.sku}
    {snapshot.approved_replacement&&<small className="block text-primary">Замена по шаблону</small>}
    <small className="block text-muted-foreground">
      Резерв {quantity(snapshot.reserved)} из {quantity(snapshot.quantity)} {snapshot.unit}
    </small></>:'Без материала'}</TableCell>
}

function OrderTotals({ order,csrf,refresh,onRecorded }) {
  const [payment,setPayment]=useState(null)
  const bill=order.settlement
  const active=order.items.filter(i=>!i.canceled_at)
  const handed=active.filter(i=>i.production_state==='delivered').length
  const partial=bill?.basis==='handoff'&&handed>0&&handed<active.length
  const billing=order.invoice_breakdown
  const rows=[['Стоимость работ и позиций',order.total]]
  const delta=order.items.reduce((sum,i)=>sum+(i.canceled_at?0:Number(i.price_adjustment||0)),0)
  if (delta) rows.unshift(['По тарифу',order.total-delta],[delta<0?'Скидка по наряду':'Надбавка по наряду',delta])
  if (billing) {
    if (Number(billing.base)!==Number(order.total)) rows.push(['Стоимость позиций по редакции счёта',billing.base])
    if (Number(billing.discount)>0) rows.push(['Скидка по счёту',-Number(billing.discount)])
    if (Number(billing.delivery)>0) rows.push(['Доставка по счёту',billing.delivery])
  }
  if (order.invoice_total!==false) {
    if (Number(order.invoice_adjustment)) rows.push(['Корректировка по сводному счёту',order.invoice_adjustment])
    const label=order.period_billed?'Сумма наряда в сводном счёте':'Итого по счёту'
    rows.push([order.invoice_id?<a className="table-link" href={'#/documents/'+order.invoice_id+'?from='+encodeURIComponent(location.hash)}>{label}</a>:label,order.invoice_total])
  }
  if (bill) {
    if (!order.invoice_id) rows.push([partial?'Начислено за сданные работы':'Начислено',bill.amount])
    if (bill.balance<bill.amount) rows.push(['Зачтено',bill.amount-bill.balance])
    if (bill.balance!==0) rows.push([bill.balance>0?'Долг по наряду':'Переплата',Math.abs(bill.balance)])
  }
  return <div className="min-w-0">
    <dl className="grid grid-cols-[1fr_auto] items-baseline gap-x-4 gap-y-1 text-sm">
    {rows.map(([label,amount],index)=><div className="contents" key={index}>
      <dt className="text-muted-foreground">{label}</dt><dd className="fin-value text-right font-semibold">{rub(amount)}</dd>
    </div>)}
    </dl>
    {bill&&<div className="mt-2 flex justify-end text-sm font-medium">
      {bill.balance===0&&bill.amount>0?(partial?'Сданное оплачено':'Оплачено'):<OrderPaymentButton row={order} onPay={setPayment}/>}
    </div>}
    {payment&&<OrderPaymentDialog row={payment} csrf={csrf} close={()=>setPayment(null)} refresh={refresh} onRecorded={onRecorded}/>}
  </div>
}

function OrderDocuments({ order, user, canIssueDocuments, csrf }) {
  const from=location.hash
  const register=<div className="mb-4"><Documents csrf={csrf} user={user} order={order.id}/></div>
  const canIssueWorkOrder=order.status!=='canceled'&&order.items.some(item=>!item.canceled_at)
  if (canIssueDocuments&&order.handover_mode&&!order.warranty) {
    return <HandoffPapers key={order.id} orderId={order.id} csrf={csrf} from={from} register={register}
      workOrder={canIssueWorkOrder&&<IssueWorkOrder orderId={order.id} csrf={csrf} from={from}/>}/>
  }
  return <OrderDocumentList {...{order,canIssueDocuments,csrf,from,canIssueWorkOrder,register}}/>
}

function OrderDocumentList({order,canIssueDocuments,csrf,from,canIssueWorkOrder,register}) {
  const result = useQuery('order-documents',{id:order.id})
  return <>
    <Result state={result}>{docs => docs.length
      ? register
      : <Empty icon={FileText} title="Документы ещё не выпущены" />}</Result>
    <div className="space-y-4">
      {canIssueDocuments&&canIssueWorkOrder&&result.data&&!result.data.some(doc=>doc.kind==='work_order')&&
        <IssueWorkOrder orderId={order.id} csrf={csrf} from={from} />}
      {canIssueDocuments&&!order.warranty&&!order.period_billed&&!order.unpriced&&order.status!=='canceled'&&
        <IssueDocuments orderId={order.id} csrf={csrf} from={from} prepared actOnly={!order.total&&order.items.some(i=>i.no_charge&&!i.canceled_at)} />}
    </div>
  </>
}
