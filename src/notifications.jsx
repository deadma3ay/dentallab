import { useEffect, useState } from 'react'
import {
  AlarmClock, ArrowLeftRight, ArrowRight, Bell, Boxes, CalendarDays, Check, ChevronLeft, ChevronRight,
  CircleCheck, CircleX, ClipboardList, Clock3, LifeBuoy, MailWarning, MapPin, MessageSquare, PackageCheck,
  PackageMinus, Pause, Pencil, ReceiptText, RotateCcw, Route, ScanLine, TriangleAlert, Truck, UserCheck, Wallet, Wrench
} from 'lucide-react'
import { Popover, PopoverContent, PopoverTitle, PopoverTrigger } from '@/components/ui/popover'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Heading, Problem, Result, date } from './ui'
import { DocumentKind } from './document-kind'

const descriptions={
  project_review:'Сверить работы DentalCAD',project_approved:'Техник подтвердил состав DentalCAD',
  project_rejected:'Техник вернул проект с замечанием',project_transfer:'Выбрать нового техника для сверки DentalCAD',
  order_lead:'Вы назначены главным техником',
  wait_lead_question:'Проконтролировать ответ врача',wait_backup_question:'Истёк срок ответа врача',
  wait_lead_stock:'Проверить дефицит по наряду',wait_backup_stock:'Материал всё ещё в дефиците',
  wait_lead_cad:'Проконтролировать согласование CAD',wait_backup_cad:'Истёк срок согласования CAD',
  courier_review:'Нужно сверить отметку курьера',
  route_morning:'Проверьте заявки на рейс',
  fitting_planned:'Назначена примерка',fitting_moved:'Примерка перенесена',fitting_canceled:'Примерка отменена',
  fitting_location:'Изменилась точка примерки',
  fitting_conflict:'Срок примерки не укладывается в план',fitting_doctor:'Передано врачу на примерку',
  fitting_feedback:'Получен результат примерки',fitting_received:'Примерка завершена',
  order_edited:'В наряд внесены изменения',order_new:'Создан заказ',order_waiting:'Запрошены исходные данные',order_accepted:'Заказ принят',
  clarification_question:'Лаборатория просит уточнить данные',clarification_answer:'Врач ответил на запрос',
  order_ready:'Заказ готов',order_delivered:'Заказ доставлен',order_canceled:'Заказ отменён',
  order_paused:'Производство поставлено на паузу',order_resumed:'Производство возобновлено',
  message:'Новое сообщение в заказе',clinic_message:'Новое сообщение в чате клиники',due:'Срок заказа приближается',overdue:'Заказ просрочен',
  shift_offer:'Вам предлагают принять смену',shift_declined:'Техник отклонил передачу смены',
  task:'Назначено производственное задание',task_material_reserved:'Материал для задания зарезервирован',
  scan_verified:'Скан для вашего задания проверен',
  task_material_changed:'Изменён план материала в задании',
  task_reserve_requested:'Запрошен дополнительный материал',
  task_help:'Технику нужна помощь',task_help_reply:'Владелец ответил на ваш вопрос',
  reserve_review:'Согласовать расход сверх допуска',
  task_reserve_approved:'Дополнительный материал согласован',
  task_reserve_rejected:'Запрос дополнительного материала отклонён',
  stock:'Материал ниже минимального остатка',
  purchase:'Подготовлен закупочный лист',purchase_short:'Недопоставка при приёмке',purchase_paid:'Закупка передана на приёмку',
  purchase_invoice_received:'Пришёл счёт поставщика на проверку',
  purchase_mail_failed:'Запрос счёта не отправлен',
  purchase_mail_unknown:'Проверьте, отправлен ли запрос счёта',
  purchase_reply_review:'Нужно разобрать ответ поставщика',
  purchase_short_closed:'Недопоставка согласована и закрыта',
  purchase_return:'Возврат поставщику ждёт сверки',purchase_return_closed:'Возврат поставщику согласован',
  logistics_new:'Новая логистическая заявка',logistics_scheduled:'Назначен визит',
  branch_check:'Изменился филиал. Сверьте визит',branch_hold:'До выезда уточните адрес у лаборатории',
  logistics_picked_up:'Курьер забрал отправление',logistics_completed:'Логистический визит завершён',
  logistics_failed:'Проблема на точке',logistics_rescheduled:'Визит перенесён',route:'Опубликован маршрут',
  logistics_routing_delay:'Курьер сообщил о задержке',
  shipment_lost:'Утрата места в пути',shipment_damaged:'Повреждение места в пути',shipment_resolved:'Инцидент с отправлением закрыт',
  document_invoice:'Выставлен счёт',document_act:'Выпущен акт',document_detail:'Выпущена детализация',
  document_work_order:'Выпущен заказ-наряд',
  invoice_correction:'Выпущена корректировка начисления',
  invoice_cancel:'Счёт отменён',
  payment:'Оплата зарегистрирована',payment_transfer:'Переплата перенесена на счёт',payment_transfer_reversal:'Перенос оплаты отменён',
  payment_refund:'Возврат оплаты зарегистрирован',warranty:'Получена рекламация',
  advance_allocate:'Аванс зачтён в оплату счёта',advance_release:'Зачёт аванса снят со счёта',
  cad_uploaded:'Загружена новая версия исходника',cad_approved:'Исходник согласован',cad_rejected:'Исходник отклонён',
  cad_set_uploaded:'Получен комплект сканов',cad_set_approved:'Комплект сканов согласован',
  support_reply:'Поддержка ответила на обращение',support_status:'Статус обращения изменён',
  subscription_payment:'Оплата подписки подтверждена',subscription_renewal_failed:'Продление подписки не удалось',
}

const blue='bg-[#e8eeff] text-primary', teal='bg-[#e5f0f1] text-[#145663]'
const amber='bg-amber-100 text-amber-900', red='bg-red-100 text-destructive'
const noticeIcons={
  purchase:[ClipboardList,blue],purchase_short:[PackageMinus,red],stock:[Boxes,amber],
  purchase_paid:[PackageCheck,teal],purchase_invoice_received:[ReceiptText,blue],
  purchase_mail_failed:[MailWarning,red],purchase_mail_unknown:[MailWarning,amber],
  purchase_reply_review:[MessageSquare,amber],purchase_short_closed:[CircleCheck,teal],
  purchase_return:[RotateCcw,amber],purchase_return_closed:[RotateCcw,teal],
  order:[ClipboardList,blue],order_edited:[Pencil,amber],order_lead:[UserCheck,blue],order_ready:[CircleCheck,teal],
  order_delivered:[PackageCheck,teal],order_paused:[Pause,amber],order_canceled:[CircleX,red],
  due:[Clock3,amber],overdue:[AlarmClock,red],wait:[Clock3,amber],warranty:[TriangleAlert,red],
  fitting:[CalendarDays,blue],fitting_conflict:[CalendarDays,amber],fitting_canceled:[CalendarDays,red],
  task:[Wrench,blue],shift:[ArrowLeftRight,blue],reserve:[Boxes,amber],
  task_help:[MessageSquare,amber],task_help_reply:[MessageSquare,teal],task_material_reserved:[Boxes,teal],
  project:[ScanLine,blue],cad:[ScanLine,blue],scan:[ScanLine,teal],
  message:[MessageSquare,blue],clinic_message:[MessageSquare,blue],clarification:[MessageSquare,blue],
  logistics:[Truck,blue],courier:[Truck,amber],route:[Route,blue],branch:[MapPin,amber],
  logistics_failed:[Truck,red],logistics_routing_delay:[Truck,amber],shipment:[TriangleAlert,red],shipment_resolved:[CircleCheck,teal],
  invoice:[ReceiptText,blue],payment:[Wallet,teal],advance:[Wallet,teal],
  support:[LifeBuoy,blue],subscription:[Wallet,teal],subscription_renewal_failed:[Wallet,red],
}

function NoticeIcon({row}) {
  const {type,read_at}=row
  const [Icon,tone]=noticeIcons[type]??noticeIcons[type.split('_')[0]]??[Bell,'bg-secondary text-secondary-foreground']
  return <span data-notification-icon={type} className="relative size-9 shrink-0">
    {type.startsWith('document_')?<DocumentKind kind={type.slice(9)}/>:
      <span aria-hidden="true" className={'grid size-9 place-items-center rounded-lg '+tone}><Icon size={16}/></span>}
    {!read_at&&<span className="absolute -right-0.5 -top-0.5 size-2 rounded-full bg-primary ring-2 ring-card">
      <span className="sr-only">Не прочитано</span>
    </span>}
  </span>
}

function target(row,journal) {
  if (row.type==='route_morning') return '#/logistics/routes?date='+row.route_date+'&inputs=1'
  if (row.type==='courier_review') return '#/logistics/routes'
  const ref=row.reference_id
  if (row.target==='dental_project')
    return (row.type==='project_review'?'#/production?project=':'#/journal/dental?project=')+ref
  if (row.type==='clarification_answer'||row.type.startsWith('wait_')&&row.type.endsWith('_question'))
    return (journal?'#/journal/':'#/orders/')+ref
  if (row.type.startsWith('wait_')&&row.type.endsWith('_cad')) return '#/orders/'+ref+'?tab=files'
  if (row.target==='order') {
    const tab=row.type==='message'?'chat':row.type==='warranty'?'warranty':row.type.startsWith('cad_')?'files':
      row.type==='task_reserve_requested'?'work':''
    return '#/orders/'+ref+(tab?'?tab='+tab:'')
  }
  if (row.target==='production') return '#/production?order='+ref
  if (row.target==='material') return '#/stock/'+ref
  if (row.type==='purchase_reply_review') return '#/purchases?review='+ref
  if (row.target==='purchase') return '#/purchases/'+ref
  if (row.target==='logistics') return '#/logistics/'+ref
  if (row.target==='route') return '#/logistics?date='+row.route_date
  if (row.target==='document') return '#/documents/'+ref
  if (row.target==='clinic_chat') return '#/messages/clinic?clinic='+ref
  if (row.target==='support') return '#/support/'+ref
  if (row.target==='subscription') return '#/subscription'
  return '#/notifications'
}

function noticeDetails(row) {
  return [row.wait_label,row.wait_label&&row.target==='order'?null:row.reference_label,date(row.deliver_at,true)].filter(Boolean).join(' · ')
}

function openNotice(event,row,mutation,refreshCount,close) {
  if (event.ctrlKey||event.metaKey||event.shiftKey||event.altKey) return
  if (mutation.pending) { event.preventDefault();return }
  if (!row.read_at) mutation.send('notification-read',{id:row.id},refreshCount)
  close?.()
}

export function useNotificationQuery(params,interval,onCount) {
  const result=useQuery('notifications',params,interval)
  // Keep the last confirmed count while a list or the header is reloading.
  useEffect(()=>{
    if (result.data) onCount(result.data.unread)
  },[result.data,onCount])
  return result
}

function RecentNotifications({csrf,journal,refreshCount,onCount,close}) {
  const result=useNotificationQuery({page:1},15000,onCount)
  const mutation=useMutation(csrf)
  return <div className="min-h-0 overflow-y-auto overscroll-contain p-1">
    <Result state={result}>{list=>list.rows.length?
      <ul className="divide-y">{list.rows.slice(0,5).map(row=><li key={row.id}>
        <a href={target(row,journal)} onClick={event=>openNotice(event,row,mutation,refreshCount,close)}
          className="flex items-start gap-2.5 rounded-md px-3 py-2.5 text-sm hover:bg-accent focus-visible:bg-accent focus-visible:outline-none">
          <NoticeIcon row={row}/>
          <span className="min-w-0 [overflow-wrap:anywhere]">
            <span className={row.read_at?'font-normal':'font-semibold'}>{descriptions[row.type]??'Обновление в Dental'}</span>
            <span className="mt-0.5 block text-xs text-muted-foreground">{noticeDetails(row)}</span>
          </span>
        </a>
      </li>)}</ul>:<p className="px-3 py-6 text-center text-sm text-muted-foreground">Уведомлений пока нет</p>}</Result>
  </div>
}

export function NotificationLink({unread,csrf,journal,refreshCount,onCount}) {
  const [open,setOpen]=useState(false)
  const close=()=>setOpen(false)
  return <Popover open={open} onOpenChange={setOpen}>
    <PopoverTrigger asChild>
      <Button type="button" size="icon-sm" variant="ghost" className="notification-trigger relative size-8 shrink-0 gap-0 data-[state=open]:bg-accent"
        aria-label={unread?'Уведомления, непрочитанных '+unread:'Уведомления'}>
        <Bell />{unread>0&&<span data-notification-count="" aria-hidden="true"
          className="notification-count absolute right-0 top-0 inline-flex h-3.5 min-w-3.5 items-center justify-center rounded-full bg-destructive px-0.5 text-[9px] leading-none font-semibold text-white tabular-nums ring-2 ring-background">
          {unread>99?'99+':unread}
        </span>}
      </Button>
    </PopoverTrigger>
    <PopoverContent align="end" collisionPadding={8} aria-label="Последние уведомления"
      className="flex max-h-[var(--radix-popover-content-available-height)] w-[min(23rem,calc(100vw-16px))] flex-col overflow-hidden rounded-[10px] p-0">
      <PopoverTitle className="border-b px-4 py-3 font-semibold">Уведомления</PopoverTitle>
      <RecentNotifications csrf={csrf} journal={journal} refreshCount={refreshCount} onCount={onCount} close={close}/>
      <div className="border-t p-1">
        <Button asChild variant="ghost" className="w-full justify-between text-primary">
          <a href="#/notifications" onClick={close}>Все уведомления<ArrowRight/></a>
        </Button>
      </div>
    </PopoverContent>
  </Popover>
}

export function Notifications({ csrf,refreshCount,onCount,journal }) {
  const [unread,setUnread]=useState(false)
  const [page,setPage]=useState(1)
  const result=useNotificationQuery({unread:unread?'1':'0',page},15000,onCount)
  const mutation=useMutation(csrf)
  function refresh() { result.refresh();refreshCount() }
  return <><Heading title="Уведомления">
    <Button variant="outline" disabled={!result.data?.unread||mutation.pending} onClick={()=>{
      setPage(1)
      mutation.send('notification-read-all',{},refresh)
    }}><Check />Прочитать все</Button>
  </Heading>
    <Problem>{mutation.error}</Problem>
    <Result state={result}>{list=><section className="panel">
      <div className="flex flex-wrap items-end justify-between gap-3 border-b p-4">
        <Choice label="Показать" value={unread?'unread':'all'} onValueChange={value=>{setUnread(value==='unread');setPage(1)}}
          options={[[ 'all','Все' ],[ 'unread','Непрочитанные' ]]} />
        <Label><Checkbox checked={list.messages} disabled={mutation.pending} onCheckedChange={value=>{
          mutation.send('notification-settings',{messages:value===true},refresh)
        }} />Уведомлять о сообщениях</Label>
      </div>
      {list.rows.length?<ul className="divide-y">{list.rows.map(row=><li key={row.id} className="flex flex-wrap items-center justify-between gap-2 p-4">
        <div className="flex min-w-0 flex-1 basis-64 items-start gap-3">
          <NoticeIcon row={row}/>
          <div className="min-w-0 [overflow-wrap:anywhere]">
            <a className="table-link" href={target(row,journal)} onClick={event=>openNotice(event,row,mutation,refreshCount)}>
              {descriptions[row.type]??'Обновление в Dental'}</a>
            <p className="text-sm text-muted-foreground">{noticeDetails(row)}</p>
          </div>
        </div>
        {!row.read_at&&<Button size="sm" className="ml-auto" variant="outline" disabled={mutation.pending} onClick={()=>{
          if (unread&&list.rows.length===1&&page>1) setPage(page-1)
          mutation.send('notification-read',{id:row.id},refresh)
        }}>Отметить прочитанным</Button>}
      </li>)}</ul>:<Empty icon={Bell} title={unread?'Непрочитанных уведомлений нет':'Уведомлений пока нет'} />}
      {list.total>25&&<div className="flex items-center justify-between gap-2 border-t p-4 text-sm">
        <span>{(page-1)*25+1}–{Math.min(page*25,list.total)} из {list.total}</span>
        <div className="flex gap-2"><Button variant="outline" size="icon-sm" disabled={page<=1}
          aria-label="Предыдущая страница" onClick={()=>setPage(page-1)}><ChevronLeft /></Button>
          <Button variant="outline" size="icon-sm" disabled={page*25>=list.total}
            aria-label="Следующая страница" onClick={()=>setPage(page+1)}><ChevronRight /></Button></div>
      </div>}
    </section>}</Result>
  </>
}
