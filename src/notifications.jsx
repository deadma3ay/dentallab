import { useState } from 'react'
import { Bell, Check, ChevronLeft, ChevronRight } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Heading, Problem, Result, date } from './ui'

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
  order_new:'Создан заказ',order_waiting:'Запрошены исходные данные',order_accepted:'Заказ принят',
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

export function NotificationLink({ unread }) {
  return <Button asChild size="sm" variant="ghost" className="ml-auto">
    <a href="#/notifications" aria-label={unread?'Уведомления, непрочитанных '+unread:'Уведомления'}>
      <Bell />{unread>0&&<span className="rounded-full bg-primary px-2 text-xs text-primary-foreground">{unread>99?'99+':unread}</span>}
    </a>
  </Button>
}

export function Notifications({ csrf,refreshCount,journal }) {
  const [unread,setUnread]=useState(false)
  const [page,setPage]=useState(1)
  const result=useQuery('notifications',{unread:unread?'1':'0',page},15000)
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
        <div><a className="table-link" href={target(row,journal)} onClick={async event=>{
          if (row.read_at||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey) return
          event.preventDefault()
          await mutation.send('notification-read',{id:row.id},refreshCount)
          window.location.hash=target(row,journal)
        }}>{descriptions[row.type]??'Обновление в Dental'}</a>
          <p className="text-sm text-muted-foreground">{[row.wait_label,row.wait_label&&row.target==='order'?null:row.reference_label,date(row.deliver_at,true)].filter(Boolean).join(' · ')}</p></div>
        {!row.read_at&&<Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>{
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
