import { useId, useRef, useState } from 'react'
import { ChevronDown } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { DialogClose, DialogFooter } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { Field, Problem, fields } from './ui'
import { RequisitesImport } from './requisites-import'

const identifiers=[
  ['inn','ИНН',12,'[0-9]{10}|[0-9]{12}'],
  ['kpp','КПП',9,'[0-9]{9}'],
  ['ogrn','ОГРН или ОГРНИП',15,'[0-9]{13}|[0-9]{15}'],
]
const bankAccounts=[
  ['bank_account','Расчётный счёт',20,'[0-9]{20}'],
  ['correspondent_account','Корреспондентский счёт',20,'[0-9]{20}'],
]

export function PartyEditor({ party,mutation,onSave,lab=false,supplier=false }) {
  const [mode,setMode]=useState('manual')
  const [extra,setExtra]=useState(lab)
  const [entry,setEntry]=useState(party)
  const [filled,setFilled]=useState(false)
  const form=useRef(null)
  const detailsId=useId()
  const bankDetailsId=useId()
  function review(data) {
    setEntry({...entry,...Object.fromEntries(Object.entries(data).filter(([,value])=>value))})
    setFilled(true)
    if (data.bik||data.bank_account||data.correspondent_account||data.bank_name||data.delivery_address||data.mailing_address) setExtra(true)
    setMode('manual')
  }
  function changeMode(value) {
    if (form.current) setEntry({...entry,...fields(form.current)})
    setMode(value)
  }
  function identifier([name,label,maxLength,pattern]) {
    return <Field key={name} name={name} label={label} maxLength={maxLength} pattern={pattern} inputMode="numeric" defaultValue={entry[name]} />
  }
  const saveButton=<Button type="submit" disabled={mutation.pending}>Сохранить</Button>
  return <Tabs value={mode} onValueChange={changeMode}>
    <TabsList aria-label="Способ заполнения"><TabsTrigger value="manual">Вручную</TabsTrigger><TabsTrigger value="import">Распознать реквизиты</TabsTrigger></TabsList>
    <TabsContent value="import"><RequisitesImport onReview={review} /></TabsContent>
    <TabsContent value="manual">
      {filled&&<p role="status" className="mb-3 text-sm text-muted-foreground">Проверьте заполненные поля перед сохранением.</p>}
      <form ref={form} className="grid gap-4" onSubmit={event=>{
        event.preventDefault()
        const values=fields(event.currentTarget)
        mutation.send(lab?'settings':supplier?'supplier':'clinic',lab?values:{...values,id:party.id},onSave)
      }}>
        <div className="form-grid">
          <Field label={lab?'Название лаборатории':supplier?'Название контрагента':'Название клиники'} name="name" required maxLength={100} defaultValue={entry.name} />
          <Field label="Полное юридическое наименование" name="legal_name" maxLength={160} defaultValue={entry.legal_name} />
        </div>
        <div className="grid gap-4 sm:grid-cols-3">{identifiers.map(identifier)}</div>
        <Field label="Юридический адрес" name="address" maxLength={240} defaultValue={entry.address} />
        <div className="form-grid">
          <Field label="Телефон" name="phone" type="tel" maxLength={40} defaultValue={entry.phone} />
          <Field label="Электронная почта" name="email" type="email" maxLength={254} defaultValue={entry.email} />
        </div>
        {!lab&&<Field label="Контактное лицо" name="contact" maxLength={200} defaultValue={entry.contact} />}
        <Button type="button" variant="ghost" className="w-fit" aria-expanded={extra} aria-controls={detailsId} onClick={()=>setExtra(!extra)}>
          <ChevronDown />Дополнительные реквизиты
        </Button>
        <fieldset id={detailsId} hidden={!extra} className={extra?'space-y-5':undefined}>
          <div className="form-grid">
            <Field label="Почтовый адрес" name="mailing_address" maxLength={240} defaultValue={entry.mailing_address} />
            <Field label="Адрес доставки" name="delivery_address" maxLength={240} defaultValue={entry.delivery_address} />
          </div>
          <section className="space-y-4 rounded-lg border p-4" aria-label="Банковские реквизиты">
            <h2 className="font-[650]">Банковские реквизиты</h2>
            <div className="form-grid">
              <Field label="Наименование банка" name="bank_name" maxLength={160} defaultValue={entry.bank_name} />
              {identifier(['bik','БИК',9,'[0-9]{9}'])}
              {bankAccounts.map(identifier)}
            </div>
            {lab&&<div className="field"><Label htmlFor={bankDetailsId}>Дополнительные банковские сведения</Label>
              <Textarea id={bankDetailsId} name="bank_details" maxLength={500} defaultValue={entry.bank_details} /></div>}
          </section>
          <section className="space-y-4 rounded-lg border p-4" aria-label="Подписант">
            <h2 className="font-[650]">Подписант</h2>
            <div className="form-grid">
              <Field label="ФИО подписанта" name="signer_name" maxLength={160} defaultValue={entry.signer_name} />
              <Field label="Должность" name="signer_position" maxLength={100} defaultValue={entry.signer_position} />
            </div>
            <Field label="Основание полномочий" name="signer_authority" maxLength={240} defaultValue={entry.signer_authority} />
          </section>
        </fieldset>
        <Problem>{mutation.error}</Problem>
        {lab||supplier? <div className="flex justify-end">{saveButton}</div>
          : <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>{saveButton}</DialogFooter>}
      </form>
    </TabsContent>
  </Tabs>
}
