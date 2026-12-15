import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Problem, date } from './ui'

export function PickupReview({draft,mutation,onBack,onSubmit}) {
  const [ready,setReady]=useState(false)
  const [unknown,setUnknown]=useState(false)
  const {request,clinic,lab,branch,orderNumber}=draft
  const lines=[
    ['Клиника',[clinic,branch?.name].filter(Boolean).join(' · ')],
    ['Адрес',request.address],
    ['Контакт',request.contact],
    ['Когда приехать',date(request.visit_date)+' · '+request.window_from+'–'+request.window_to],
    ['Количество отправлений',request.shipment_count],
    ...request.shipment_contents.flatMap((item,i)=>item.trim()?[['Отправление '+(i+1),item.trim()]]:[]),
    ['Курьеру',request.comment.trim()],
  ]
  function confirm() {
    if (!ready||mutation.pending) return
    const pickup_review={ready,date:request.visit_date,from:request.window_from,to:request.window_to,
      count:Number(request.shipment_count),branch:branch?.id??null,revision:branch?.revision??null}
    onSubmit({...request,pickup_review},failure=>setUnknown(!failure.status||failure.status>=500))
  }
  return <Dialog open onOpenChange={open=>{if(!open&&!mutation.pending&&!unknown)onBack()}}>
    <DialogContent className="flex max-h-[92dvh] flex-col gap-4 overflow-y-auto p-4 sm:max-w-xl sm:p-6 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:size-11"
      showCloseButton={!unknown&&!mutation.pending}>
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Проверьте вызов курьера</DialogTitle>
        <DialogDescription>{[lab,orderNumber?'Наряд № '+orderNumber:null].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      <dl className="grid gap-x-4 gap-y-2 border-y py-4 text-sm sm:grid-cols-[auto_1fr]">
        {lines.filter(([,value])=>value).map(([label,value])=>
          <div className="grid min-w-0 gap-0.5 sm:contents" key={label}>
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="min-w-0 whitespace-pre-line font-medium [overflow-wrap:anywhere]">{value}</dd>
          </div>)}
      </dl>
      <Label className="min-h-11 cursor-pointer leading-5">
        <Checkbox checked={ready} disabled={mutation.pending||unknown} onCheckedChange={v=>setReady(v===true)}/>
        {Number(request.shipment_count)===1?'Отправление будет готово':'Все отправления будут готовы'} к {request.window_from}
      </Label>
      {unknown?<Problem>Связь прервалась. Повторите подтверждение здесь. Если забор уже создан, откроется та же заявка.</Problem>:
        <Problem>{mutation.error}</Problem>}
      <DialogFooter className="sm:flex-wrap">
        {unknown?<Button variant="outline" asChild><a href="#/logistics">Проверить заявки</a></Button>:
          <Button type="button" className="max-lg:min-h-11" variant="outline" disabled={mutation.pending} onClick={onBack}>Исправить</Button>}
        <Button type="button" className="max-lg:min-h-11" disabled={!ready||mutation.pending} onClick={confirm}>
          {unknown?'Повторить подтверждение':'Вызвать курьера'}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
}
