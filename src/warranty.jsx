import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { resizedPhoto } from './photo'
import { Choice, Empty, Field, Problem, Result, date, fields, rub, sourceLabels, statusLabels } from './ui'
import { ClaimWork } from './claim-work'

const claimState={reported:'На рассмотрении',approved:'Гарантия подтверждена',billable:'Новая платная работа',declined:'Отклонена'}
const responsibilities={undetermined:'Не определена',lab:'Лаборатория',clinic:'Клиника'}

export function WarrantySourceForm({ order,csrf,onSave }) {
  const mutation=useMutation(csrf)
  if (order.source==='physical') return <p className="px-5 pt-4 text-sm text-muted-foreground">Передайте образец в лабораторию и завершите заявку на забор.</p>
  return <form className="max-w-xl space-y-3 px-5 pt-4" onSubmit={event=>{
    event.preventDefault()
    mutation.send('production-source',{order_id:order.id,...fields(event.currentTarget)},onSave)
  }}>
    <Field label="Ссылка или номер проверенного исходного файла" name="reference" maxLength={240} required />
    <Problem>{mutation.error}</Problem>
    <Button type="submit" variant="outline" disabled={mutation.pending}>Подтвердить получение файла</Button>
  </form>
}
export function WarrantyPanel({ order,owner,csrf }) {
  const result=useQuery('warranty-claims',{order:order.id})
  const mutation=useMutation(csrf)
  const [report,setReport]=useState(false)
  const journal=Boolean(order.handover_mode)
  return <section className="space-y-4 p-5"><Result state={result}>{claims=>{
    const active=claims.filter(claim=>claim.state==='reported'||claim.child_status&&!['canceled','delivered','closed'].includes(claim.child_status))
    const pending=new Set(active.flatMap(claim=>claim.items.map(item=>String(item.item_id))))
    const eligible=order.items.filter(item=>order.warranty_item_ids.includes(String(item.id))&&(!journal||!pending.has(String(item.id))))
    return <>
      {(journal||!active.length)&&!report&&eligible.length>0&&<Button onClick={()=>setReport(true)}>Подать рекламацию</Button>}
      {report&&<ReportForm orderId={order.id} wholeItems={journal} eligible={eligible} mutation={mutation} onCancel={()=>setReport(false)} onSave={()=>{
        setReport(false);result.refresh()
      }} />}
      {!claims.length&&!report&&<Empty title="Рекламаций по заказу пока нет" />}
      {claims.map(claim=><Card key={claim.id} className="shadow-none">
        <CardHeader><CardTitle>{claimState[claim.state]}</CardTitle>
          <p className="text-sm text-muted-foreground">{claim.reporter} · {date(claim.created_at,true)}</p></CardHeader>
        <CardContent className="space-y-4">
          <p className="whitespace-pre-line text-sm">{claim.reason}</p>
          <ul className="space-y-1 text-sm">{claim.items.map(item=><li key={item.item_id}>{item.name}
            {item.teeth&&' · '+item.teeth} · {item.quantity}{item.amount!=null&&' · '+rub(item.amount)}</li>)}</ul>
          {claim.photos.length>0&&<div className="flex flex-wrap gap-3">
            {claim.photos.map((id,index)=>{
              const href='/api.php?action=warranty-photo&id='+id
              return <a key={id} href={href} target="_blank" rel="noreferrer">
                <img className="size-24 rounded-md border object-cover" src={href} loading="lazy" alt={'Фото рекламации '+(index+1)} />
              </a>
            })}
          </div>}
          {claim.state==='reported'&&claim.photos.length<6&&<PhotoForm id={claim.id} csrf={csrf} onSave={result.refresh} />}
          {claim.state!=='reported'&&<div className="space-y-1 text-sm">
            {claim.resolved_at&&<p className="text-muted-foreground">{claim.resolver} · {date(claim.resolved_at,true)}</p>}
            <p>Ответственность · {responsibilities[claim.responsibility]}</p>
            {claim.resolution_note&&<p className="whitespace-pre-line">{claim.resolution_note}</p>}
            {(claim.child_order_id||claim.billable_order_id)&&<a className="table-link block"
              href={(owner&&claim.journal_child?'#/journal/':'#/orders/')+(claim.billable_order_id||claim.child_order_id)}>
              {claim.billable_order_id?'Платная работа':'Гарантийная переделка'} № {claim.child_number} · {statusLabels[claim.child_status]}</a>}
            {owner&&claim.billable_order_id&&<a className="table-link block" href={'#/orders/'+claim.billable_order_id+'?tab=costs'}>Себестоимость новой работы</a>}
          </div>}
          {owner&&claim.state==='reported'&&<DecisionForm claim={claim} order={order} csrf={csrf} onSave={result.refresh} />}
        </CardContent>
      </Card>)}
    </>
  }}</Result></section>
}

function ReportForm({ orderId,wholeItems,eligible,mutation,onCancel,onSave }) {
  const [selected,setSelected]=useState({})
  return <form className="max-w-2xl space-y-4" onSubmit={event=>{
    event.preventDefault()
    const values=fields(event.currentTarget)
    const items=eligible.filter(item=>selected[item.id]).map(item=>({item_id:item.id,quantity:wholeItems?item.quantity:values['quantity-'+item.id]}))
    mutation.send('warranty-report',{order:orderId,reason:values.reason,items},onSave)
  }}>
    {wholeItems&&<p className="text-sm text-muted-foreground">Выберите выданные изделия. Мост со всеми звеньями считается одним изделием.</p>}
    <div className="space-y-2">{eligible.map(item=><div key={item.id} className="flex flex-wrap items-end gap-3">
      <Label className="min-w-52">
        <Checkbox checked={Boolean(selected[item.id])} onCheckedChange={value=>setSelected(rows=>({...rows,[item.id]:value===true}))} />
        {item.name}{item.teeth&&' · '+item.teeth} · {item.quantity} {item.unit}
      </Label>
      {!wholeItems&&selected[item.id]&&<Field label="Количество для переделки" name={'quantity-'+item.id} type="number" min={1}
        max={item.quantity} defaultValue={item.quantity} required />}
    </div>)}</div>
    <div className="field"><Label htmlFor="warranty-reason">Причина рекламации</Label>
      <Textarea id="warranty-reason" name="reason" required maxLength={1200} /></div>
    <Problem>{mutation.error}</Problem>
    <div className="flex flex-wrap gap-2">
      <Button type="submit" disabled={mutation.pending||!Object.values(selected).some(Boolean)}>Создать рекламацию</Button>
      <Button type="button" variant="outline" onClick={onCancel}>Отмена</Button>
    </div>
  </form>
}

function DecisionForm({ claim,order,csrf,onSave }) {
  const mutation=useMutation(csrf)
  const [decision,setDecision]=useState('approved')
  const [responsibility,setResponsibility]=useState('undetermined')
  return <section className="space-y-3 border-t pt-4">
    <div className="form-grid">
      <Choice label="Решение" value={decision} disabled={mutation.pending} onValueChange={v=>{mutation.setError('');setDecision(v)}}
        options={[[ 'approved','Одобрить гарантийную переделку' ],['billable','Новая платная работа'],[ 'declined','Отклонить заявку' ]]} />
      <Choice label="Ответственность" value={responsibility} disabled={mutation.pending} onValueChange={setResponsibility} options={Object.entries(responsibilities)} />
    </div>
    {decision==='billable'?<ClaimWork claim={claim} responsibility={responsibility} mutation={mutation} onSave={onSave}/>:
    <form key={decision} className="space-y-3" onSubmit={event=>{
    event.preventDefault()
    mutation.send('warranty-decision',{id:claim.id,decision,responsibility,...fields(event.currentTarget)},onSave)
  }}>
    <div className="form-grid">
      {decision==='approved'&&<>
        <Choice label="Исходные данные для переделки" name="source" defaultValue={order.source} options={Object.entries(sourceLabels)} />
        <Field label="Срок переделки" name="due_on" type="date" required />
        {order.handover_mode&&<Choice label="Выдача замены" name="handover_mode" defaultValue={order.handover_mode}
          options={order.branch?[['self','Самовывоз'],['delivery','Доставка в филиал']]:[['self','Самовывоз']]} />}
      </>}
    </div>
    {order.handover_mode&&decision==='approved'&&<p className="text-sm text-muted-foreground">Откроется отдельный наряд без начислений. Подтвердите новый исходник и пройдите контроль качества перед выдачей.</p>}
    <Field label="Комментарий к решению" name="note" maxLength={600} required={decision==='declined'} />
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending}>Сохранить решение</Button>
    </form>}
  </section>
}

function PhotoForm({ id,csrf,onSave }) {
  const mutation=useMutation(csrf)
  const [converting,setConverting]=useState(false)
  return <form className="flex flex-wrap items-end gap-3" onSubmit={async event=>{
    event.preventDefault()
    const form=event.currentTarget
    const photo=new FormData(form).get('photo')
    setConverting(true)
    mutation.setError('')
    try {
      const image=await resizedPhoto(photo)
      await mutation.send('warranty-photo-add',{id,image},()=>{form.reset();onSave()})
    } catch (failure) { mutation.setError(failure.message) }
    finally { setConverting(false) }
  }}>
    <Field label="Фото рекламации" name="photo" type="file" accept="image/jpeg,image/png" required />
    <Button type="submit" variant="outline" disabled={mutation.pending||converting}>Добавить фото</Button>
    <Problem>{mutation.error}</Problem>
  </form>
}
