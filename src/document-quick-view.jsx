import { workTotal, ruleText } from './journal-amounts'
import { Download, FileText, Pencil, Trash2 } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { DocumentKind } from './document-kind'
import { InvoiceHeadingStatus } from './heading-status'
import { documentScopeLabel } from './document-preview'
import { operationAmount, operationQuantityLabel } from './operation-billing'
import { WorkOrderPaper } from './work-order'
import { Actions, Result, date, docLabels, managesClinics, rub } from './ui'

export function DocumentQuickView({ id, user, currentOrder, returnTo, onSelect, onWithdraw }) {
  const result=useQuery('document',{id})
  const full='#/documents/'+id+'?from='+encodeURIComponent(returnTo)
  const edit=full+'&mode=edit'
  const title=result.data ? docLabels[result.data.kind]+' № '+result.data.number+' от '+date(result.data.issued_on??result.data.created_at) : 'Предпросмотр документа'
  const snapshot=result.data?.snapshot
  const description=snapshot&&currentOrder&&!snapshot.period
    ? snapshot.title||'Документ наряда'
    : snapshot?documentScopeLabel(snapshot):'Карточка документа'
  return <DialogContent className="document-quick max-h-[90svh] min-w-0 overflow-y-auto sm:max-w-[672px]">
    <DialogHeader className="flex-row items-center gap-3 pr-7 text-left">
      {result.data&&<DocumentKind kind={result.data.kind}/>}
      <div className="min-w-0 space-y-1">
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <DialogTitle className="text-xl [overflow-wrap:anywhere]">{title}</DialogTitle>
          <InvoiceHeadingStatus doc={result.data}/>
        </div>
        <DialogDescription>{description}</DialogDescription>
      </div>
    </DialogHeader>
    <Result state={result}>{doc=>{
      const {snapshot}=doc
      if (doc.kind==='work_order') return <>
        <WorkOrderPaper snapshot={snapshot} title={title} />
        {doc.related.length>0&&<div className="flex flex-wrap gap-2" aria-label="Связанные документы">
          {doc.related.map(row=><Button key={row.id} type="button" size="sm" variant="outline" onClick={()=>onSelect(row.id)}>
            {docLabels[row.kind]} № {row.number}</Button>)}
        </div>}
        <DialogFooter className="flex-row flex-wrap items-center border-t pt-4 sm:justify-start">
          <Button asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />Скачать PDF</a></Button>
          {doc.editable&&managesClinics(user.role)&&<Button variant="outline" asChild><a href={edit}><Pencil />Изменить</a></Button>}
          <Button variant="outline" asChild><a href={full}>Открыть документ</a></Button>
          {doc.can_withdraw&&onWithdraw&&<Button variant="outline" onClick={()=>onWithdraw(id)}><Trash2/>Удалить документ</Button>}
        </DialogFooter>
      </>
      const billing=snapshot.billing
      const client=snapshot.client
      const orders=snapshot.orders??[{id:doc.order_id,number:snapshot.order_number}]
      const otherOrders=orders.filter(order=>order.id&&order.id!==currentOrder)
      const showNumbers=!currentOrder||orders.length>1
      const positions=[...snapshot.items,...snapshot.operations]
      const effective=Number(doc.effective_total??doc.total)
      return <>
        <div className="flex flex-wrap items-center gap-2"><strong className="text-2xl proportional-nums">{rub(doc.total)}</strong>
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
        {user.role!=='accountant'&&(doc.related.length>0||otherOrders.length>0)&&<section className="space-y-2 border-t pt-4" aria-label="Связанные документы">
          <h3 className="text-sm font-[650]">Связанные документы</h3>
          {doc.related.map(row=><div key={row.id} className="flex items-center gap-3 rounded-lg border bg-white p-2.5">
            <DocumentKind kind={row.kind}/>
            <div className="min-w-0 flex-1">
              <button type="button" className="table-link text-left text-sm" onClick={()=>onSelect(row.id)}>
                {docLabels[row.kind]} № {row.number} от {date(row.issued_on??row.created_at)}
              </button>
              {row.kind!=='work_order'&&<p className="text-sm text-muted-foreground">{rub(row.total)}</p>}
            </div>
            <Button asChild size="sm" variant="outline"><a href={'/api.php?action=pdf&id='+row.id}><Download />PDF</a></Button>
          </div>)}
          {otherOrders.length>0&&<div className="flex flex-wrap gap-2">
            {otherOrders.map(order=><Button size="sm" key={order.id}
              variant="link" className="px-0" asChild><a href={'#/orders/'+order.id}>Заказ № {order.number}</a></Button>)}
          </div>}
        </section>}
        {positions.length>0&&<section className="quick-positions min-w-0">
          <div className="mb-2 flex items-center justify-between gap-2">
            <h3 className="text-sm font-[650]">Позиции документа</h3>
            <span data-document-columns="" className="empty:hidden"/>
          </div>
          <div className="max-h-64 overflow-auto rounded-lg border">
            <Table aria-label="Позиции документа" className="preview-lines">
              <TableHeader><TableRow><TableHead>Позиция</TableHead><TableHead className="text-right">Количество</TableHead><TableHead className="text-right">Сумма</TableHead></TableRow></TableHeader>
              <TableBody>{positions.map((item,index)=>{
                const operation=index>=snapshot.items.length
                return <TableRow key={index}>
                  <TableCell data-label="Позиция" className="font-medium whitespace-normal [overflow-wrap:anywhere]">{item.name}
                    {item.no_charge&&<small className="block text-muted-foreground">Без оплаты</small>}
                    {!!item.price_adjustment&&<small className="block text-muted-foreground">{ruleText(item.applied_bp)} · {rub(Math.abs(item.price_adjustment))}</small>}
                    {showNumbers&&item.order_number&&<small className="block font-normal text-muted-foreground">Заказ № {item.order_number}</small>}
                  </TableCell>
                  <TableCell data-label="Количество" className="text-right">{operation?operationQuantityLabel(item):item.quantity+' '+(item.unit??'шт.')}</TableCell>
                  <TableCell data-label="Сумма" className="text-right font-semibold">{operation?(item.included?'Включено':rub(operationAmount(item))):rub(workTotal(item))}</TableCell>
                </TableRow>
              })}</TableBody>
            </Table>
          </div>
        </section>}
        <DialogFooter className="flex-row flex-wrap items-center border-t pt-4 sm:justify-start">
          <Button asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />Скачать PDF</a></Button>
          {doc.editable!==false&&managesClinics(user.role)&&<Button variant="outline" asChild><a href={edit}><Pencil />Изменить</a></Button>}
          <Actions label="Действия документа" items={[{text:'Открыть документ',href:full,icon:FileText},
            ...(doc.can_withdraw&&onWithdraw?[{text:'Удалить документ',icon:Trash2,danger:true,onSelect:()=>onWithdraw(id)}]:[])]} />
        </DialogFooter>
      </>
    }}</Result>
  </DialogContent>
}
