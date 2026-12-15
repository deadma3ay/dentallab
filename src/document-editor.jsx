import { zonedFormatter } from './lab-time'
import { useRef, useState } from 'react'
import { Eye, Plus, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { CatalogPicker } from './catalog'
import { bankFields, missingBank } from './invoice-bank'
import { DocumentPaper, useDocumentPanel } from './document-preview'
import { operationAmount } from './operation-billing'
import { distributeAdjustment, ruleText, workTotal } from './journal-amounts'
import { WorkOrderEditor } from './work-order'
import { isClinicActivityPath } from './clinic-sections'
import { Choice, Field, Heading, Problem, Result, date, docLabels, rub } from './ui'

const editTitles={invoice:'счёта',act:'акта',detail:'детализации'}
const todayFormat=zonedFormatter('sv-SE',{})
const textMoney=cents=>(Number(cents??0)/100).toFixed(2)
const cents=raw=>{
  const match=String(raw).trim().match(/^([0-9]{1,8})(?:[.,]([0-9]{1,2}))?$/)
  return match?Number(match[1])*100+Number((match[2]??'').padEnd(2,'0')):0
}
const partyMain=[
  ['name','Краткое название',100],['legal_name','Полное юридическое наименование',160],
  ['inn','ИНН',12],['kpp','КПП',9],['ogrn','ОГРН или ОГРНИП',15],['address','Юридический адрес',240],
]
const partyMore=[
  ['mailing_address','Почтовый адрес',240],['delivery_address','Адрес доставки',240],...bankFields,
  ['phone','Телефон',40],['email','Электронная почта',254],['signer_position','Должность подписанта',100],
  ['signer_name','ФИО подписанта',160],['signer_authority','Основание полномочий',240],
]

export function DocumentEditor({ id,params,csrf,owner=true }) {
  const data=useQuery('document',{id})
  const from=params.get('from')??''
  const back=isClinicActivityPath(from)||/^#\/(?:documents(?:\/preparation)?|finance)(?:\?|$)/.test(from)||/^#\/orders\/[a-f0-9-]{36}\?tab=docs$/.test(from)?from:'#/documents'
  return <Result state={data}>{current=>{
    if (current.editable===false||params.has('version')) return <Heading title="Документ доступен для просмотра" back={back}>
      <Button asChild><a href={'#/documents/'+id+'?from='+encodeURIComponent(back)}>Открыть документ</a></Button>
    </Heading>
    if (current.kind==='work_order') return <WorkOrderEditor current={current} csrf={csrf} back={back} />
    const Editor=current.edit_scope==='details'?Editing:BillingDocumentEditor
    return <Editor key={current.id+':'+current.revision} current={current} csrf={csrf} back={back} reload={data.refresh} owner={owner} />
  }}</Result>
}

function BillingDocumentEditor(props) {
  const units=useQuery('stock-units')
  return <Result state={units}>{options=><Editing {...props} units={options} />}</Result>
}

function Editing({ current,csrf,units,back,reload,owner }) {
  const detailsOnly=current.edit_scope==='details'
  const mutation=useMutation(csrf)
  const form=useRef(null)
  const [dialog,setDialog]=useState(false)
  const wide=useDocumentPanel(setDialog)
  const [parties,setParties]=useState(()=>({seller:current.snapshot.seller,client:current.snapshot.client}))
  const [conditions,setConditions]=useState(current.snapshot.conditions??'')
  const [discount,setDiscount]=useState(textMoney(current.snapshot.billing?.discount_rate))
  const [delivery,setDelivery]=useState(textMoney(current.snapshot.billing?.delivery))
  const [issued,setIssued]=useState(current.issued_on??todayFormat.format(new Date(current.created_at)))
  const [due,setDue]=useState(current.pay_due_on??'')
  const [lines,setLines]=useState(()=>detailsOnly?[]:current.snapshot.items.map((row,index)=>({
    ...row,original_index:index,key:crypto.randomUUID(),unit:row.unit??'шт.',price:textMoney(row.unit_price),
  })))
  const types=detailsOnly?[current]:[current,...current.related.filter(row=>row.kind!=='work_order')]
  const missing=types.some(row=>row.kind==='invoice')?missingBank(parties.seller):[]
  const consolidated=Boolean(current.snapshot.period)
  const freeAct=current.kind==='act'&&!Number(current.total)&&current.snapshot.items.some(row=>row.no_charge)
  const calculated=lines.map(row=>({...row,unit_price:cents(row.price)}))
  const groups=new Map()
  calculated.forEach((row,number)=>{
    if (!row.applied_bp||!row.unit_price) return
    const shares=groups.get(row.applied_bp)||[]
    shares.push({number,base:row.unit_price*Number(row.quantity)})
    groups.set(row.applied_bp,shares)
  })
  for (const [bp,shares] of groups) {
    distributeAdjustment(shares,bp)
    for (const part of shares) calculated[part.number].price_adjustment=part.change
  }
  const financialEdit=!detailsOnly&&owner&&!consolidated&&!freeAct
  const base=financialEdit?calculated.reduce((sum,row)=>sum+workTotal(row),0)+
    current.snapshot.operations.reduce((sum,row)=>sum+operationAmount(row),0):0
  const reduction=Math.round(base*Math.min(cents(discount),10000)/10000)
  const total=financialEdit?base-reduction+cents(delivery):current.total
  const amount=detailsOnly&&current.kind==='invoice'&&current.snapshot.paid_before_issue!=null?
    <>К оплате на дату выпуска <strong>{rub(Math.max(0,total-current.snapshot.paid_before_issue))}</strong></>:
    <>{detailsOnly?'Сумма':'К оплате'} <strong>{rub(total)}</strong></>
  const snapshot={...current.snapshot,...parties,conditions,
    ...(financialEdit&&{items:calculated,
      billing:{base,discount:reduction,discount_rate:cents(discount),delivery:cents(delivery)}}),
  }
  const full='#/documents/'+current.id+'?from='+encodeURIComponent(back)
  const updateLine=(key,values)=>setLines(existing=>existing.map(row=>row.key===key?{...row,...values}:row))
  function addCatalog(selected) {
    if (lines.length+selected.length>20) return false
    setLines([...lines,...selected.map(item=>({
      key:crypto.randomUUID(),name:item.name,sku:item.sku,unit:item.unit,quantity:'1',price:textMoney(item.price),
      catalog_id:item.id,catalog_price:item.price,
    }))])
    return true
  }
  function save() {
    if (missing.length||!form.current?.reportValidity()||(!detailsOnly&&!lines.length)) return
    mutation.send('document-revise',{id:current.id,revision:current.revision,client:parties.client,...(owner&&{seller:parties.seller}),
      ...(financialEdit&&{items:lines.map(({key,...item})=>item),discount,delivery}),
      conditions,...(!detailsOnly&&{issued_on:issued,pay_due_on:due})},
      ()=>{window.location.hash=full})
  }
  const presentPreview=()=>form.current?.reportValidity() && setDialog(true)
  const preview=<RevisionPreview wide={wide} types={types} snapshot={snapshot} total={total}
    amount={amount} issued={issued} save={save} mutation={mutation} reload={reload} missing={missing} owner={owner} />

  return <>
    <Heading title={'Редактирование '+editTitles[current.kind]+' № '+current.number} back={full}
      description={detailsOnly?'Изменятся только реквизиты и условия этого документа. Номер, даты и сумма сохранятся. Прежняя версия останется в истории.':
        freeAct?'Акт без оплаты. Можно уточнить реквизиты, дату и условия.':
        consolidated?'Реквизиты и условия можно уточнить в редакции. Для изменений состава или суммы требуется корректировка.':
        !owner?'Можно уточнить реквизиты контрагента, даты и условия. Состав и сумму меняет владелец.':
        types.length>1?'Правки реквизитов и позиций попадут в связанные документы. Номера сохранятся.':'Правки сохранятся новой редакцией.'} />
    <div className="document-editor-layout">
      <form ref={form} onSubmit={event=>{event.preventDefault();wide?save():presentPreview()}} className="min-w-0 space-y-4">
        <PartyFields title="Контрагент" party={parties.client} change={values=>setParties({...parties,client:{...parties.client,...values}})} />
        {owner&&<PartyFields title="Исполнитель" party={parties.seller} missing={missing} change={values=>setParties({...parties,seller:{...parties.seller,...values}})} />}
        {financialEdit&&<Card className="shadow-none">
          <CardHeader className="flex flex-wrap items-center justify-between gap-2"><CardTitle>Позиции документа</CardTitle>
            <CatalogPicker owner={owner} csrf={csrf} clinic={current.clinic_id} addLabel="Добавить в документ"
              onAdd={addCatalog} remaining={()=>20-lines.length} disabled={lines.length>=20} /></CardHeader>
          <CardContent className="space-y-4">
            {calculated.map((row,index)=>{
              if (row.no_charge) return <p key={row.key} className="rounded-lg border p-3 text-sm">{row.name} · {row.quantity} {row.unit} · Без оплаты</p>
              const fixed=Boolean(row.catalog_id||row.catalog_item_id)
              const set=(name,event)=>updateLine(row.key,{[name]:event.target.value})
              return <div key={row.key} className="space-y-3 rounded-lg border p-3">
                <Field label="Наименование" value={row.name} onChange={event=>set('name',event)} required maxLength={120} readOnly={fixed} />
                <div className="form-grid">
                  <Field label="Артикул" value={row.sku??''} onChange={event=>set('sku',event)} maxLength={48} readOnly={fixed} />
                  <Choice label="Ед." options={units} value={row.unit} onValueChange={unit=>updateLine(row.key,{unit})} disabled={fixed} />
                  <Field label="Кол-во" type="number" min="1" max="100" required value={row.quantity} onChange={event=>set('quantity',event)} />
                  <Field label="Цена, ₽" value={row.price} onChange={event=>set('price',event)} required inputMode="decimal" readOnly={fixed} />
                </div>
                <div className="flex items-center justify-between gap-2 text-sm"><span>Сумма {rub(workTotal(row))}{!!row.applied_bp&&' · '+ruleText(row.applied_bp)}</span>
                  <Button type="button" size="icon-sm" variant="outline" aria-label={'Удалить позицию '+(index+1)}
                    disabled={lines.length===1} onClick={()=>setLines(lines.filter(item=>item.key!==row.key))}><Trash2 /></Button>
                </div>
              </div>
            })}
            <Button type="button" variant="ghost" disabled={lines.length>=20} onClick={()=>setLines([...lines,{
              key:crypto.randomUUID(),name:'',sku:'',unit:'шт.',quantity:'1',price:'0',
            }])}><Plus />Добавить вручную</Button>
          </CardContent>
        </Card>}
        <Card className="shadow-none">
          <CardHeader><CardTitle>Параметры документа</CardTitle></CardHeader>
          <CardContent className="space-y-4">
            {!detailsOnly&&<div className="form-grid">
              <Field label="Дата документа" type="date" required value={issued} onChange={event=>setIssued(event.target.value)} />
              {current.kind==='invoice'&&<Field label="Оплатить до" type="date" value={due} onChange={event=>setDue(event.target.value)} />}
              {financialEdit&&<>
                <Field label="Скидка, %" inputMode="decimal" required value={discount} onChange={event=>setDiscount(event.target.value)} />
                <Field label="Доставка, ₽" inputMode="decimal" required value={delivery} onChange={event=>setDelivery(event.target.value)} />
              </>}
            </div>}
            <div className="field"><Label htmlFor="edit-document-conditions">Условия поставки</Label>
              <Textarea id="edit-document-conditions" maxLength={1200} value={conditions} onChange={event=>setConditions(event.target.value)} /></div>
          </CardContent>
        </Card>
        {!wide&&<div className="flex items-center justify-between gap-2 rounded-xl border bg-card p-3">
          <p>{amount}</p><Button type="submit" variant="outline"><Eye />Предпросмотр</Button>
        </div>}
      </form>
      {wide&&<aside aria-label="Предпросмотр" className="document-preview-panel">
        <Card className="gap-3 shadow-none">
          <CardHeader><CardTitle>Предпросмотр</CardTitle></CardHeader>
          <CardContent>{preview}</CardContent>
        </Card>
      </aside>}
    </div>
    {!wide&&<Dialog open={dialog} onOpenChange={setDialog}>
      <DialogContent className="flex max-h-[90svh] flex-col overflow-y-auto sm:max-w-[896px]">
        <DialogHeader className="text-left"><DialogTitle>Предпросмотр</DialogTitle><DialogDescription>Проверьте новую редакцию перед сохранением.</DialogDescription></DialogHeader>
        {preview}
      </DialogContent>
    </Dialog>}
  </>
}

function PartyFields({title,party,change,missing=[]}) {
  const [expanded,setExpanded]=useState(title==='Контрагент'||!!missing.length)
  const [extra,setExtra]=useState(!!missing.length)
  const field=([name,label,maxLength,pattern])=><Field key={name} label={label} maxLength={maxLength} pattern={pattern}
    inputMode={pattern?'numeric':undefined}
    value={party[name]??''} onChange={event=>change({[name]:event.target.value})} required={name==='name'} />
  return <Card className="gap-3 shadow-none">
    <CardHeader className="flex items-center justify-between gap-2">
      <CardTitle>{title}</CardTitle><Button type="button" size="sm" variant="ghost" aria-expanded={expanded}
        onClick={()=>setExpanded(!expanded)}>{expanded?'Свернуть':'Редактировать'}</Button>
    </CardHeader>
    <CardContent>
      {!!missing.length&&<p className="mb-3 text-sm text-destructive">Для связанного счёта проверьте поля «{missing.join('», «')}» в дополнительных реквизитах.</p>}
      {!expanded&&<p className="text-sm">{party.legal_name || party.name}</p>}
      <div hidden={!expanded}>
        <div className="form-grid items-end">{partyMain.map(field)}</div>
        <Button type="button" variant="ghost" className="disclosure my-2" aria-expanded={extra} onClick={()=>setExtra(!extra)}>Дополнительные реквизиты</Button>
        {extra&&<div className="form-grid items-end">{partyMore.map(field)}</div>}
      </div>
    </CardContent>
  </Card>
}

function RevisionPreview({ wide,types,snapshot,total,amount,issued,save,mutation,reload,missing,owner }) {
  const Actions=wide?'div':DialogFooter
  const paper=(row,index)=><DocumentPaper snapshot={snapshot} kind={row.kind} total={total}
    title={docLabels[row.kind]+' № '+row.number+' от '+date(index===0&&issued?issued:row.issued_on??row.created_at)} />
  return <div className="flex min-h-0 min-w-0 flex-col gap-3">
    {types.length===1?<div className="document-preview-scroll min-h-24">{paper(types[0],0)}</div>:
    <Tabs defaultValue={types[0].kind} className="min-h-24">
      <TabsList aria-label="Предпросмотр документов">{types.map(row=><TabsTrigger key={row.id} value={row.kind}>{docLabels[row.kind]}</TabsTrigger>)}</TabsList>
      {types.map((row,index)=><TabsContent key={row.id} value={row.kind} className="document-preview-scroll">
        {paper(row,index)}
      </TabsContent>)}
    </Tabs>}
    {!!missing.length&&<Problem>{owner?'Проверьте банковские реквизиты в разделе «Исполнитель».':
      'Для новой редакции попросите владельца заполнить банковские реквизиты в документе.'}</Problem>}
    <Problem>{mutation.error}</Problem>
    <div className={wide?'flex flex-wrap items-center justify-between gap-2 border-t pt-3':'space-y-3 border-t pt-3'}>
      <span className="text-sm">{amount}</span>
      <Actions className={wide?'flex flex-wrap gap-2':'sm:flex-wrap'}>
        {mutation.error?.includes('новая редакция')&&<Button type="button" variant="outline" onClick={reload}>Открыть новую редакцию</Button>}
        <Button type="button" disabled={mutation.pending||!!missing.length} onClick={save}>Сохранить изменения</Button>
      </Actions>
    </div>
  </div>
}
