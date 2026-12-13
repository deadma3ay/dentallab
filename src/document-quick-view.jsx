import { workTotal, ruleText } from './journal-amounts'
import { useState } from 'react'
import { ChevronDown, Download, FileText, Pencil } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { documentScopeLabel } from './document-preview'
import { operationAmount, operationQuantityLabel } from './operation-billing'
import { WorkOrderPaper } from './work-order'
import { Actions, Result, date, docLabels, managesClinics, rub } from './ui'

export function DocumentQuickView({ id, user, returnTo, onSelect }) {
  const result=useQuery('document',{id})
  const [lines,setLines]=useState(false)
  const full='#/documents/'+id+'?from='+encodeURIComponent(returnTo)
  const edit=full+'&mode=edit'
  const title=result.data ? docLabels[result.data.kind]+' № '+result.data.number+' от '+date(result.data.issued_on??result.data.created_at) : 'Предпросмотр документа'
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[672px]">
    <DialogHeader>
      <DialogTitle className="text-xl">{title}</DialogTitle>
      <DialogDescription>{result.data?documentScopeLabel(result.data.snapshot):'Карточка документа'}</DialogDescription>
    </DialogHeader>
    <Result state={result}>{doc=>{
      const {snapshot}=doc
      if (doc.kind==='work_order') return <>
        <WorkOrderPaper snapshot={snapshot} title={title} />
        {doc.related.length>0&&<div className="flex flex-wrap gap-2" aria-label="Связанные документы">
          {doc.related.map(row=><Button key={row.id} type="button" size="sm" variant="outline" onClick={()=>onSelect(row.id)}>
            {docLabels[row.kind]} № {row.number}</Button>)}
        </div>}
        <DialogFooter className="flex-wrap border-t pt-4 sm:justify-start">
          <Button asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />Скачать PDF</a></Button>
          {doc.editable&&managesClinics(user.role)&&<Button variant="outline" asChild><a href={edit}><Pencil />Изменить</a></Button>}
          <Button variant="outline" asChild><a href={full}>Открыть документ</a></Button>
        </DialogFooter>
      </>
      const billing=snapshot.billing
      const client=snapshot.client
      const paid=Number(doc.applied_paid??doc.payments.reduce((sum,pay)=>sum+Number(pay.amount),0))
      const effective=Number(doc.effective_total??doc.total)
      return <>
        <div className="flex flex-wrap items-center gap-2"><strong className="text-2xl tabular-nums">{rub(doc.total)}</strong>
          {doc.kind==='invoice'&&(doc.can_view_payments!==false||doc.cancelled_at)&&<Badge variant="outline">{doc.cancelled_at?'Отменён '+date(doc.cancelled_at):paid>effective?'Переплата':paid===effective?'Оплачен':paid>0?'Частично оплачен':'Не оплачен'}</Badge>}
          {doc.revision>1&&<Badge variant="secondary">Редакция {doc.revision}</Badge>}
        </div>
        {doc.corrections?.length>0&&<p className="text-sm text-muted-foreground">Начислено с корректировками {rub(effective)}</p>}
        <section className="space-y-2 border-t pt-4" aria-label="Контрагент">
          <h3 className="text-sm font-[650]">Контрагент</h3>
          <p className="font-medium">{client.legal_name || client.name}</p>
          {client.inn&&<p className="text-sm text-muted-foreground">ИНН {client.inn}{client.kpp?' · КПП '+client.kpp:''}</p>}
        </section>
        {(snapshot.conditions||billing)&&<section className="space-y-2 border-t pt-4">
          <div className="flex items-center justify-between gap-2"><h3 className="text-sm font-[650]">Условия</h3>
            {doc.editable!==false&&managesClinics(user.role)&&<Button asChild size="sm" variant="ghost"><a href={edit}><Pencil />Изменить</a></Button>}</div>
          {snapshot.conditions&&<p className="whitespace-pre-line text-sm text-muted-foreground">{snapshot.conditions}</p>}
          {billing&&<p className="text-sm">Скидка {billing.discount_rate/100}% · Доставка {rub(billing.delivery)}</p>}
        </section>}
        {user.role!=='accountant'&&<section className="space-y-2 border-t pt-4" aria-label="Связанные документы">
          <h3 className="text-sm font-[650]">Связанные документы</h3>
          {doc.related.map(row=><div key={row.id} className="flex flex-wrap items-center gap-2 rounded-lg border bg-background p-2.5">
            <FileText size={17} className="text-muted-foreground" />
            <div className="min-w-0 flex-1">
              <button type="button" className="text-left text-sm font-medium text-primary" onClick={()=>onSelect(row.id)}>
                {docLabels[row.kind]} № {row.number} от {date(row.issued_on??row.created_at)}
              </button>
              {row.kind!=='work_order'&&<p className="text-sm text-muted-foreground">{rub(row.total)}</p>}
            </div>
            <Button asChild size="sm" variant="outline"><a href={'/api.php?action=pdf&id='+row.id}><Download />PDF</a></Button>
          </div>)}
          <div className="flex flex-wrap gap-2">
            {(snapshot.orders??[{id:doc.order_id,number:snapshot.order_number}]).map(order=><Button size="sm" key={order.id}
              variant="link" className="px-0" asChild><a href={'#/orders/'+order.id}>Заказ № {order.number}</a></Button>)}
          </div>
        </section>}
        <section className="border-t pt-2">
          <Button type="button" variant="ghost" aria-expanded={lines} onClick={()=>setLines(!lines)}><ChevronDown />Позиции документа</Button>
          {lines&&<Table aria-label="Позиции документа">
            <TableHeader><TableRow><TableHead>Позиция</TableHead><TableHead>Количество</TableHead><TableHead className="text-right">Сумма</TableHead></TableRow></TableHeader>
            <TableBody>{snapshot.items.map((item,index)=><TableRow key={index}><TableCell>{item.name}
              {item.no_charge&&<small className="block text-muted-foreground">Без оплаты</small>}
              {!!item.price_adjustment&&<small className="block text-muted-foreground">{ruleText(item.applied_bp)} · {rub(Math.abs(item.price_adjustment))}</small>}
              {item.order_number&&<small className="block text-muted-foreground">Заказ № {item.order_number}</small>}</TableCell>
              <TableCell>{item.quantity} {item.unit??'шт.'}</TableCell><TableCell className="text-right">{rub(workTotal(item))}</TableCell></TableRow>)}
              {snapshot.operations.map((item,index)=><TableRow key={'work'+index}><TableCell>{item.name}
                {item.order_number&&<small className="block text-muted-foreground">Заказ № {item.order_number}</small>}</TableCell><TableCell>{operationQuantityLabel(item)}</TableCell>
                <TableCell className="text-right">{item.included?'Включено':rub(operationAmount(item))}</TableCell></TableRow>)}
            </TableBody>
          </Table>}
        </section>
        <DialogFooter className="flex-wrap border-t pt-4 sm:justify-start">
          <Button asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />Скачать PDF</a></Button>
          {doc.editable!==false&&managesClinics(user.role)&&<Button variant="outline" asChild><a href={edit}><Pencil />Изменить</a></Button>}
          <Actions label="Действия документа" items={[{text:'Открыть документ',href:full,icon:FileText}]} />
        </DialogFooter>
      </>
    }}</Result>
  </DialogContent>
}
