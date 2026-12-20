import { RegisterTools } from './register-tools'
import { useEffect, useState } from 'react'
import { Building2, Download, FileText, Link2, Pencil, Plus, Printer, Stethoscope } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { DocumentPaper, documentScopeLabel } from './document-preview'
import { InvoiceHeadingStatus } from './heading-status'
import { LabMail } from './lab-mail'
import { PartyEditor } from './party-editor'
import { ClinicAccrualRule, ClinicBillingRule, accrualLabels } from './billing'
import { IntakeRule, IntakeStatus } from './auto-intake'
import { InvoiceCorrections } from './invoice-corrections'
import { PaymentTransfer, ReverseTransfer } from './payment-transfer'
import { DocumentWithdrawal } from './document-withdrawal'
import { CancelInvoice, CancelledInvoice } from './invoice-cancellation'
import { InvoicePayment, PaymentRefund } from './invoice-payment'
import { paymentMethods } from './receipt-allocation'
import { InvoiceAdvances } from './clinic-advances'
import { CadHealth } from './cad-health'
import { clinicPath,isClinicActivityPath } from './clinic-sections'
import { ClinicMemberships, ClinicNewInvite } from './clinic-memberships'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, docLabels, fields, journalReturn, managesClinics, rub } from './ui'

function ExistingClinicEditor({id,mutation,onSave}) {
  const info=useQuery('clinic-overview',{clinic:id})
  return <Result state={info}>{data=><PartyEditor party={data.party} mutation={mutation} onSave={onSave}/>}</Result>
}

export function Clinics({ csrf,owner=true,journal=false,search,onSearch }) {
  const [term,setTerm]=useState(search.q)
  const result=useRegisterQuery('clinic-directory',search,30000,csrf)
  const pending=term.trim()!==search.q||result.dataKey&&result.dataKey!==JSON.stringify(search)
  useEffect(()=>{
    if (term.trim()===search.q) return
    const timer=setTimeout(()=>onSearch({...search,q:term.trim(),page:1}),160)
    return ()=>clearTimeout(timer)
  },[term,search,onSearch])
  const mutation = useMutation(csrf)
  const [dialog, openDialog] = useState(null)
  const [billing,setBilling] = useState(null)
  const [accrual,setAccrual] = useState(null)
  const [intake,setIntake]=useState(null)
  const [invite, setInvite] = useState(null)
  const [membershipClinic,setMembershipClinic]=useState(null)
  function edit(clinic) { mutation.setError(''); openDialog(clinic) }
  function saved() { openDialog(null);result.refresh() }
  const filtered=!!(search.activity||search.contacts)
  return <>
    <Heading title="Клиники" description="Контакты и заказы клиник за всё время" />
    {!dialog && <Problem>{mutation.error}</Problem>}
    <section className="panel clinic-directory" aria-label="Реестр клиник">
      <RegisterTools label="Найти клинику" placeholder="Название, реквизиты, врач или филиал" query={term} onSearch={setTerm}
        groups={[
          {key:'activity',label:'Наряды',options:[['all','Все'],['active','Есть в работе'],['completed','Есть выполненные'],['none','Без нарядов']]},
          {key:'contacts',label:'Контакты',options:[['all','Все'],['phone','Есть телефон'],['email','Есть почта'],['missing','Нет телефона и почты']]},
        ]}
        values={{activity:search.activity||'all',contacts:search.contacts||'all'}}
        onApply={({activity,contacts})=>onSearch({q:term.trim(),page:1,...(activity!=='all'&&{activity}),...(contacts!=='all'&&{contacts})})}
        summary={<><span role="status">{pending||result.loading?'Поиск…':
          result.data&&(search.q||filtered?'Найдено · ':'Всего · ')+result.data.count}</span>
          {term&&<Button size="sm" variant="link" onClick={()=>setTerm('')}>Сбросить</Button>}</>}
        columns={<span data-clinic-columns="" className="empty:hidden"/>}>
        <Button className="register-create" onClick={()=>edit({})}><Plus/>Добавить клинику</Button>
      </RegisterTools>
      <Result state={pending?{loading:true}:result}>{data=>data.rows.length ? <>
        <Table aria-label="Клиники" className="table-fixed">
        <TableHeader><TableRow>
          <TableHead className="clinic-name w-[28%]">Клиника</TableHead>
          <TableHead className="clinic-contacts">Контакты</TableHead>
          <TableHead className="clinic-active clinic-metric w-[12%] text-right whitespace-normal">В работе</TableHead>
          <TableHead className="clinic-completed clinic-metric w-[12%] text-right whitespace-normal">Выполнено</TableHead>
          <TableHead className="clinic-amount clinic-metric w-[18%] text-right whitespace-normal" title="За всё время, кроме отменённых заказов">Сумма заказов</TableHead>
          <TableHead className="clinic-actions w-20 text-right">Действия</TableHead>
        </TableRow></TableHeader>
        <TableBody>{data.rows.map(clinic=><TableRow key={clinic.id}>
          <TableCell className="clinic-name"><a className="table-link font-semibold" href={clinicPath(clinic.id)}>{clinic.name}</a>
            {clinic.legal_name&&clinic.legal_name!==clinic.name&&<div className="mt-1 text-xs text-muted-foreground">{clinic.legal_name}</div>}
            {clinic.inn&&<div className="mt-1 text-xs text-muted-foreground">ИНН {clinic.inn}</div>}
            {clinic.category&&<a className="mt-1 block text-sm text-primary hover:underline"
              href={clinicPath(clinic.id,clinic.category==='doctor'?'doctors':'branches')}>
              {clinic.category==='doctor'?'Врач':'Филиал'} · {clinic.label}{clinic.archived?' · В архиве':''}
            </a>}
            {journal&&clinic.accrual_revision>0&&<div className={clinic.accrual_basis==='review'?'text-xs font-medium text-amber-800':'text-xs text-muted-foreground'}>{accrualLabels[clinic.accrual_basis]}</div>}
            {owner&&journal&&<IntakeStatus clinic={clinic}/>}</TableCell>
          <TableCell className="clinic-contacts" data-label="Контакты">{[clinic.contact,clinic.phone,clinic.email].filter(Boolean).join(' · ') || '—'}</TableCell>
          <TableCell className="clinic-active clinic-metric text-right proportional-nums" data-label="В работе">{clinic.active_orders}</TableCell>
          <TableCell className="clinic-completed clinic-metric text-right proportional-nums" data-label="Выполнено">{clinic.completed_orders}</TableCell>
          <TableCell className="clinic-amount clinic-metric fin-value text-right" data-label="Сумма заказов">{rub(clinic.order_amount)}</TableCell>
          <TableCell className="clinic-actions text-right"><Actions label={'Действия: ' + clinic.name} disabled={mutation.pending} items={[
            {text:'Редактировать',icon:Pencil,onSelect:()=>edit(clinic)},
            {text:'Филиалы',icon:Building2,href:clinicPath(clinic.id,'branches')},
            {text:'Врачи',icon:Stethoscope,href:clinicPath(clinic.id,'doctors')},
            ...(owner?[{text:'Пригласить в кабинет',icon:Link2,onSelect:()=>setInvite(clinic)},
              {text:'Подключённые кабинеты',icon:Link2,onSelect:()=>setMembershipClinic(clinic)},
              {text:'Прайс',icon:FileText,href:clinicPath(clinic.id,'pricing')},
              ...(journal?[{text:'Основание начисления',icon:FileText,onSelect:()=>setAccrual(clinic)},
                {text:'Автоприём заявок',icon:FileText,onSelect:()=>setIntake(clinic)}]:[]),
              {text:'Правила документов',icon:FileText,onSelect:()=>{mutation.setError('');setBilling(clinic)}}]:[]),
          ]} /></TableCell>
        </TableRow>)}</TableBody>
      </Table>
        {data.count>data.size&&<div className="flex flex-wrap items-center justify-end gap-3 border-t px-5 py-3 text-sm">
          <Button size="sm" variant="outline" disabled={data.page<=1} onClick={()=>onSearch({...search,page:data.page-1})}>Назад</Button>
          <span>{data.page} из {Math.ceil(data.count/data.size)}</span>
          <Button size="sm" variant="outline" disabled={data.page*data.size>=data.count} onClick={()=>onSearch({...search,page:data.page+1})}>Далее</Button>
        </div>}
      </> : search.q||filtered?<Empty icon={Building2} title="Клиники не найдены" message="Попробуйте другую часть названия, ИНН или фамилию врача." />:
      <Empty icon={Building2} title="Клиник пока нет" message="Добавьте первую клинику, чтобы оформлять для неё заказы." />}</Result>
    </section>
    <Dialog open={Boolean(membershipClinic)} onOpenChange={open=>{if (!open) setMembershipClinic(null)}}>
      {membershipClinic&&<ClinicMemberships clinic={membershipClinic} csrf={csrf} />}
    </Dialog>
    <Dialog open={dialog!==null} onOpenChange={open=>{if(!open)openDialog(null)}}>
      {dialog && <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[560px]">
        <DialogHeader><DialogTitle>{dialog.id ? 'Карточка клиники' : 'Новая клиника'}</DialogTitle><DialogDescription>Контакты и реквизиты для заказов и документов.</DialogDescription></DialogHeader>
        {dialog.id?<ExistingClinicEditor id={dialog.id} mutation={mutation} onSave={saved} />:
          <PartyEditor party={dialog} mutation={mutation} onSave={created=>{window.location.hash=clinicPath(created.id)}} />}
      </DialogContent>}
    </Dialog>
    {accrual&&<ClinicAccrualRule clinic={accrual} csrf={csrf} close={()=>{setAccrual(null);result.refresh()}} />}
    {intake&&<IntakeRule clinic={intake} csrf={csrf} close={()=>{setIntake(null);result.refresh()}} />}
    <Dialog open={Boolean(billing)} onOpenChange={open=>{if(!open)setBilling(null)}}>
      {billing&&<DialogContent>
        <DialogHeader><DialogTitle>Правило подготовки для «{billing.name}»</DialogTitle>
          <DialogDescription>Действует для заказов, которые станут готовы после сохранения.</DialogDescription></DialogHeader>
        <ClinicBillingRule clinic={billing} mutation={mutation} onSave={()=>{setBilling(null);result.refresh()}} />
      </DialogContent>}
    </Dialog>
    <Dialog open={invite!==null} onOpenChange={open=>{if(!open)setInvite(null)}}>
      {invite&&<ClinicNewInvite clinic={invite} csrf={csrf} />}
    </Dialog>
  </>
}

export function Settings({ csrf, refreshSession, journal, scanner }) {
  const result = useQuery('settings')
  const mutation = useMutation(csrf)
  const [saved, setSaved] = useState(false)
  return <>
    <Heading title="Настройки">
      {journal&&<Button variant="outline" asChild><a href="#/settings/start">Первый запуск</a></Button>}
      <Button variant="outline" asChild><a href="#/settings/calendar">Календарь производства</a></Button>
    </Heading>
    <CadHealth health={scanner} />
    <Result state={result}>{lab=><><LabMail initial={lab.mailbox} csrf={csrf}/><Card className="max-w-3xl shadow-none">
      <CardHeader><CardTitle>Реквизиты лаборатории</CardTitle></CardHeader>
      <CardContent>
        <PartyEditor party={lab} mutation={mutation} lab onSave={async()=>{
          setSaved(true)
          await refreshSession()
        }} />
        {saved&&!mutation.error&&<p role="status" className="mt-2 text-right text-sm text-muted-foreground">Реквизиты сохранены</p>}
      </CardContent>
    </Card>
    <ScanViewerSetting csrf={csrf} initial={lab.viewer_enabled}/>
    <ReserveAllowance csrf={csrf} initial={lab.production_reserve_allowance} policy={lab.reserve_rule} /></>}</Result>
    {journal&&<Card className="mt-4 max-w-3xl shadow-none">
      <CardHeader><CardTitle>Пробный импорт</CardTitle>
        <CardDescription>Загрузите обезличенные наряды и сверьте остатки клиник в отдельной копии.</CardDescription></CardHeader>
      <CardContent><Button variant="outline" asChild><a href="#/settings/import">Проверить выгрузку</a></Button></CardContent>
    </Card>}
    {journal&&<Card className="mt-4 max-w-3xl shadow-none">
      <CardHeader><CardTitle>Замеры смены</CardTitle>
        <CardDescription>Сравните время и число действий в Dental и в привычной системе на одинаковых заданиях.</CardDescription></CardHeader>
      <CardContent><Button variant="outline" asChild><a href="#/settings/observations">Открыть замеры</a></Button></CardContent>
    </Card>}
    <Card className="mt-4 max-w-3xl shadow-none">
      <CardHeader><CardTitle>Выгрузка данных</CardTitle>
        <CardDescription>Наряды, документы с редакциями, оплаты, склад, закупки, переписка и исходные вложения.</CardDescription>
      </CardHeader>
      <CardContent><Button variant="outline" asChild><a href="/api.php?action=lab-export" download><Download />Скачать архив ZIP</a></Button></CardContent>
    </Card>
  </>
}

function ScanViewerSetting({csrf,initial}) {
  const [enabled,setEnabled]=useState(initial)
  const mutation=useMutation(csrf)
  return <Card role="region" aria-label="Просмотр сканов в 3D" className="mt-4 max-w-3xl shadow-none">
    <CardHeader>
      <CardTitle>Просмотр сканов в 3D</CardTitle>
      <CardDescription>Открывайте сканы прямо в Dental. Каждый сотрудник увидит только доступные ему файлы. Скачивать оригиналы можно и без просмотра.</CardDescription>
    </CardHeader>
    <CardContent className="space-y-2">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p role="status" className="text-sm font-medium">{enabled?'Просмотр включён':'Просмотр выключен'}</p>
        <Button type="button" className="max-lg:min-h-11" variant={enabled?'outline':'default'} disabled={mutation.pending}
          onClick={()=>mutation.send('settings-viewer',{enabled:!enabled},result=>setEnabled(result.viewer_enabled))}>
          {mutation.pending?'Сохраняем…':enabled?'Выключить 3D':'Включить 3D'}
        </Button>
      </div>
      <Problem>{mutation.error}</Problem>
    </CardContent>
  </Card>
}

function ReserveAllowance({ csrf,initial,policy }) {
  const mutation=useMutation(csrf)
  const [saved,setSaved]=useState(false)
  const [rule,setRule]=useState(policy)
  const [reviewer,setReviewer]=useState(policy?.reviewer_id||'owner')
  return <Card className="mt-4 max-w-3xl shadow-none">
    <CardHeader><CardTitle>Дополнительный материал</CardTitle>
      <CardDescription>Допуск считается от исходной нормы каждого материала. В расчёт входят все одобренные добавки к этой норме. При 0 % каждый запрос требует согласования.</CardDescription></CardHeader>
    <CardContent><form className="space-y-3" onSubmit={event=>{
      event.preventDefault()
      setSaved(false)
      const data=fields(event.currentTarget)
      if (rule) Object.assign(data,{revision:rule.revision,reviewer_id:reviewer==='owner'?null:reviewer})
      mutation.send('production-reserve-allowance',data,response=>{
        if (response.reserve_rule) setRule(response.reserve_rule)
        setSaved(true)
      })
    }}>
      <div className="grid items-end gap-3 sm:grid-cols-2">
        <Field label="Допуск автоматического резерва, %" type="number" name="allowance" min={0} max={100}
          defaultValue={rule?.allowance??initial} required disabled={mutation.pending} onChange={()=>setSaved(false)} />
        {rule?.journal_enabled&&<Choice label="Старший техник" value={reviewer} disabled={mutation.pending}
          options={[['owner','Только владелец'],...rule.options.map(member=>[member.id,member.name])]}
          onValueChange={id=>{setReviewer(id);setSaved(false)}}/>}
      </div>
      {rule?.journal_enabled&&<p className="text-sm text-muted-foreground">Старший техник получает открытые запросы сверх допуска. Свои запросы и материалы для собственных заданий он согласовать не может. Владелец сохраняет право решения.</p>}
      <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить допуск</Button>
      <Problem>{mutation.error}</Problem>
      {saved&&<p role="status" className="text-sm text-muted-foreground">Допуск сохранён</p>}
      {rule?.history?.length>0&&<details className="border-t pt-3 text-sm">
        <summary className="cursor-pointer font-medium">Последние изменения</summary>
        <ul className="mt-2 divide-y">{rule.history.map(h=><li key={h.revision} className="py-2">
          <p>{h.allowance} % · {h.reviewer||'Только владелец'}</p>
          <p className="text-muted-foreground">{date(h.changed_at,true)} · {h.author}</p>
        </li>)}</ul>
      </details>}
    </form></CardContent>
  </Card>
}

export function Document({ id, user, csrf, params }) {
  const [withdraw,setWithdraw]=useState(false)
  const version=params.get('version')
  const result = useQuery('document',version?{id,version}:{id})
  const from=params.get('from')??''
  const back=user.journal&&journalReturn(from)?from:user.role==='accountant'&&!/^#\/finance(?:\?|$)/.test(from)?'#/finance':
    isClinicActivityPath(from)||/^#\/(?:documents(?:\/preparation)?|finance|orders)(?:\?|$)/.test(from)||/^#\/orders\/[a-f0-9-]{36}(?:\?|$)/.test(from)?from:from==='finance'?'#/finance':'#/documents'
  const full='#/documents/'+id+'?from='+encodeURIComponent(back)
  return <Result state={result}>{doc=>{
    const data = doc.snapshot
    const paid=Number(doc.applied_paid??doc.payments.reduce((sum,p)=>sum+Number(p.amount),0))
    const balance = Number(doc.effective_total??doc.total) - paid
    const canManagePayments=!doc.cancelled_at&&!doc.archived&&doc.kind==='invoice'&&['owner','accountant'].includes(user.role)
    const title = docLabels[doc.kind] + ' № ' + doc.number
    return <>
      <Heading title={title} description={documentScopeLabel(data) + ' · ' + data.client.name + (doc.revision>1||doc.archived?' · Редакция '+doc.revision:'')} back={back}
        besideTitle={doc.kind==='invoice'?<InvoiceHeadingStatus doc={doc}/>:undefined}>
        <Button variant="outline" onClick={()=>window.print()}><Printer />Печать</Button>
        <Button variant="outline" asChild><a href={'/api.php?action=pdf&id='+encodeURIComponent(id)+(version?'&version='+encodeURIComponent(version):'')}><Download />PDF</a></Button>
        {doc.archived&&<Button variant="outline" asChild><a href={full}>Текущая редакция</a></Button>}
        {!doc.archived&&doc.editable!==false&&managesClinics(user.role)&&<Button variant="outline" asChild><a href={full+'&mode=edit'}><Pencil />Изменить</a></Button>}
        {doc.can_withdraw&&<Button variant="outline" onClick={()=>setWithdraw(true)}>Удалить документ</Button>}
        {doc.can_cancel&&<CancelInvoice invoice={doc} csrf={csrf} refresh={result.refresh} />}
        {canManagePayments&&<InvoicePayment id={id} balance={balance} revision={Number(doc.revision)} csrf={csrf} refresh={result.refresh} />}
      </Heading>
      {doc.kind==='invoice'&&doc.cancelled_at&&!doc.withdrawn&&<CancelledInvoice doc={doc} owner={user.role==='owner'} />}
      {doc.cancelled_at&&(doc.withdrawn||doc.kind!=='invoice')&&<p className="mb-4 text-sm text-muted-foreground">
        Отменён{doc.withdrawal?.reason?' · '+doc.withdrawal.reason:''}
      </p>}
      {withdraw&&<DocumentWithdrawal id={id} csrf={csrf} onClose={()=>setWithdraw(false)}
        onDone={()=>{setWithdraw(false);window.location.hash=back}}/>}
      <DocumentPaper snapshot={data} total={doc.total} kind={doc.kind} title={title+" от "+date(doc.issued_on??doc.created_at)} />
      {user.role!=='accountant'&&<Card className="no-print mt-4 shadow-none">
        <CardHeader><CardTitle>Связанные документы</CardTitle></CardHeader>
        <CardContent className="flex flex-wrap gap-2">
          {(data.orders??[{id:doc.order_id,number:data.order_number}]).map(order=><Button size="sm" variant="outline" asChild key={order.id}>
            <a href={'#/orders/'+order.id}>Наряд № {order.number}</a></Button>)}
          {doc.related.map(related=><Button size="sm" variant="outline" asChild key={related.id}>
            <a href={'#/documents/'+related.id+'?from='+encodeURIComponent(back)}><FileText />{docLabels[related.kind]} № {related.number} от {date(related.issued_on??related.created_at)}</a>
          </Button>)}
        </CardContent>
      </Card>}
      {doc.history.length>0&&<Card className="no-print mt-4 shadow-none">
        <CardHeader><CardTitle>История редакций</CardTitle></CardHeader>
        <CardContent><ul className="divide-y text-sm">
          {doc.history.map(item=><li key={item.revision} className="flex flex-wrap items-center justify-between gap-2 py-2">
            <a className="text-primary underline-offset-3 hover:underline" href={full+'&version='+item.revision}>Редакция {item.revision} · {date(item.valid_from,true)}</a>
            {doc.kind!=='work_order'&&<span>{rub(item.total)}</span>}
          </li>)}
        </ul></CardContent>
      </Card>}
      {doc.can_view_payments!==false&&!doc.cancelled_at&&!doc.archived&&doc.kind==='invoice'&&<Card className="no-print mt-4 shadow-none">
        <CardHeader className="flex flex-wrap items-center justify-between gap-2">
          <CardTitle>{balance<0?'Переплата':'Оплата · остаток'} {rub(Math.abs(balance))}</CardTitle>
          {canManagePayments&&<div className="flex flex-wrap gap-2">
            {doc.transferable>0&&<PaymentTransfer invoiceId={doc.id} overpayment={Number(doc.transferable)} csrf={csrf} refresh={result.refresh} />}
            {doc.refundable>0&&(user.role==='owner'||doc.finance_access?.refund)&&<PaymentRefund id={id} financeVersion={doc.finance_access?.version} limit={Number(doc.refundable)} balance={balance} csrf={csrf} refresh={result.refresh} />}
          </div>}
        </CardHeader>
        <CardContent>
          {doc.corrections?.length>0&&<p className="mb-2 text-sm text-muted-foreground">Начислено с корректировками {rub(doc.effective_total)}</p>}
          {doc.pay_due_on&&<p className="mb-2 text-sm text-muted-foreground">Оплатить до {date(doc.pay_due_on)}</p>}
          {doc.payments.length>0&&<ul className="divide-y text-sm">{doc.payments.map(p=><li className="flex flex-wrap justify-between gap-3 py-2" key={p.reference}>
            <span className="min-w-0 [overflow-wrap:anywhere]">{p.reference} · {p.received_on?date(p.received_on):date(p.created_at)}
              {(p.order_number||p.office_method)&&<span className="block text-muted-foreground">{[p.order_number&&'Наряд № '+p.order_number,p.office_method&&paymentMethods[p.office_method]].filter(Boolean).join(' · ')}</span>}
              {p.office_note&&<span className="block text-muted-foreground">{p.office_note}</span>}
            </span><strong>{rub(p.amount)}</strong></li>)}</ul>}
          {doc.payment_refunds?.length>0&&<ul className="divide-y border-t text-sm">
            {doc.payment_refunds.map(refund=><li key={refund.reference} className="flex flex-wrap justify-between gap-3 py-2">
              <div>
                <p>Возврат {refund.reference} · {date(refund.created_at)}</p>
                <p className="text-muted-foreground">{refund.reason}</p>
              </div>
              <strong>{rub(-refund.amount)}</strong>
            </li>)}
          </ul>}
          {doc.payment_transfers?.length>0&&<ul className="divide-y border-t text-sm">
            {doc.payment_transfers.map(transfer=><li key={transfer.id} className="flex flex-wrap justify-between gap-3 py-2">
              <div>
                <p>{transfer.reversal_of?'Сторно переноса № '+transfer.reversal_of:'Перенос № '+transfer.id}
                  {transfer.delta>0?' со счёта ':' на счёт '}
                  <a className="table-link" href={'#/documents/'+transfer.other_id+'?from='+encodeURIComponent(back)}>№ {transfer.other_number}</a>
                  {' · '}{date(transfer.created_at)}</p>
                <p className="text-muted-foreground">{transfer.reason}{transfer.reversed_by&&' · Сторнирован записью № '+transfer.reversed_by}</p>
              </div>
              {canManagePayments&&(user.role==='owner'||doc.finance_access?.reversal)&&!transfer.other_cancelled_at&&!transfer.reversed_by&&!transfer.reversal_of&&
                <ReverseTransfer invoice={doc} transfer={transfer} csrf={csrf} refresh={result.refresh} />}
              <strong>{transfer.delta>0?'+':''}{rub(transfer.delta)}</strong>
            </li>)}
          </ul>}
          <InvoiceAdvances key={id} invoice={doc} balance={balance} csrf={csrf} refresh={result.refresh} editable={canManagePayments} />
          {!doc.payments.length&&!doc.payment_transfers?.length&&!doc.advance_moves?.length&&!doc.order_allocations?.length&&<p className="text-sm text-muted-foreground">Оплат пока нет.</p>}
        </CardContent>
      </Card>}
      {!doc.archived&&doc.kind==='invoice'&&<InvoiceCorrections invoice={doc} csrf={csrf} canIssue={!doc.cancelled_at&&(user.role==='owner'||doc.finance_access?.correction)} refresh={result.refresh} />}
    </>
  }}</Result>
}
