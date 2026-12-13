import { useState } from 'react'
import { Landmark } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Field, Problem, fields } from './ui'
import { useMutation } from './api'

export const bankFields=[
  ['bank_name','Наименование банка',160],
  ['bik','БИК',9,'[0-9]{9}'],
  ['bank_account','Расчётный счёт',20,'[0-9]{20}'],
  ['correspondent_account','Корреспондентский счёт',20,'[0-9]{20}'],
]

export function missingBank(seller) {
  return bankFields.filter(([name,,,pattern])=>{
    const value=(seller[name]??'').trim()
    return !value||pattern&&!new RegExp('^'+pattern+'$').test(value)
  }).map(([,label])=>label)
}

// Keep the selected orders, pay-by date, credits and act options on the parent.
// Successful setup reloads the actual preview. It never submits the invoice.
export function InvoiceBank({check,seller,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  if (!check) return null
  return <section aria-label="Реквизиты для счёта" className="space-y-2 rounded-lg border bg-muted/50 p-4 text-sm">
    <h3 className="flex items-center gap-2 font-semibold"><Landmark className="size-4 shrink-0"/>Для счёта нужны реквизиты лаборатории</h3>
    <p>Проверьте поля «{check.missing.join('», «')}».</p>
    {!check.version&&<p>Заполнить реквизиты может владелец лаборатории. Затем обновите предпросмотр.</p>}
    <div className="flex flex-wrap gap-2">
      {check.version&&<Dialog open={open} onOpenChange={v=>{if (!mutation.pending) {mutation.setError('');setOpen(v)}}}>
        <DialogTrigger asChild><Button type="button" size="sm">Заполнить реквизиты</Button></DialogTrigger>
        <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
          <DialogHeader>
            <DialogTitle>Банковские реквизиты</DialogTitle>
            <DialogDescription>Получатель — {seller.legal_name||seller.name}{seller.inn&&' · ИНН '+seller.inn}</DialogDescription>
          </DialogHeader>
          <form className="space-y-4" onSubmit={event=>{
            event.preventDefault()
            event.stopPropagation()
            mutation.send('settings-bank',{...fields(event.currentTarget),bank_version:check.version},()=>{
              setOpen(false)
              refresh()
            })
          }}>
            <div className="grid gap-4 sm:grid-cols-2">
              {bankFields.map(([name,label,maxLength,pattern])=>
                <Field key={name} label={label} name={name} required maxLength={maxLength} pattern={pattern}
                  defaultValue={seller[name]} inputMode={pattern?'numeric':undefined} autoComplete="off"/>)}
            </div>
            <p className="text-sm text-muted-foreground">Изменения сохранятся в настройках лаборатории. Проверьте обновлённый предпросмотр перед выпуском. Ранее выпущенные файлы останутся прежними.</p>
            <Problem>{mutation.error}</Problem>
            <DialogFooter>
              <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setOpen(false)}>Отмена</Button>
              <Button type="submit" disabled={mutation.pending}>Сохранить реквизиты</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>}
      <Button type="button" size="sm" variant="outline" onClick={refresh}>Обновить предпросмотр</Button>
    </div>
  </section>
}
