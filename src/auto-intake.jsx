import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Choice, Field, Problem, date } from './ui'

const modes={manual:'Вручную в журнале',self:'Автоматически · самовывоз',delivery:'Автоматически · доставка в филиал'}
const reasons={
  personal:'Заявка из общего кабинета. Проверьте врача.',
  terms:'Условия договора изменились. Сверьте основание начисления и выдачу.',
  price:'Проверьте расчёт и состав цены.',
  composition:'Уточните тип изделия и состав работ.',
  parameters:'Запросите недостающие параметры у врача.',
  plan:'Для части изделий нет плана производства.',
  deadline:'Проверьте срочность и согласуйте срок.',
  branch:'Выберите филиал для доставки.',
  collection:'Согласуйте забор образцов с клиникой.',
  duplicate:'Такой код случая уже есть в лаборатории. Проверьте совпадение.',
  review:'Проверьте совместимость операций, условия выдачи и забор.'
}

function paused(clinic) {
  const rule=clinic.intake_rule
  return rule&&rule.mode!=='manual'&&(rule.accrual!==clinic.accrual_revision||rule.partial!==clinic.allow_partial_handoff)
}

export function IntakeStatus({clinic}) {
  if (!clinic.intake_rule||clinic.intake_rule.mode==='manual') return null
  return paused(clinic)?<div className="text-xs text-amber-800">Автоприём приостановлен</div>:
    <div className="text-xs text-muted-foreground">Автоприём · {clinic.intake_rule.mode==='self'?'самовывоз':'доставка'}</div>
}

export function IntakeRule({clinic,csrf,close}) {
  const rule=clinic.intake_rule
  const current=rule?.mode||'manual'
  const [mode,choose]=useState(current)
  const [confirmed,confirm]=useState(false)
  const mutation=useMutation(csrf)
  const active=mode!=='manual'
  const valid=clinic.accrual_revision>0&&clinic.accrual_basis!=='review'
  const changed=mode!==current||paused(clinic)
  return <Dialog open onOpenChange={open=>!open&&!mutation.pending&&close()}>
    <DialogContent className="max-h-[92svh] overflow-y-auto sm:max-w-[520px]">
      <DialogHeader><DialogTitle>Автоприём заявок</DialogTitle>
        <DialogDescription>{clinic.name}{rule?' · правило № '+rule.revision:''}</DialogDescription>
      </DialogHeader>
      {paused(clinic)&&<p className="text-sm text-amber-800">Условия изменились. До повторного подтверждения заявки принимает администратор.</p>}
      <Choice label="Как принимать новые заявки" value={mode} options={Object.entries(modes)}
        onValueChange={value=>{choose(value);confirm(false)}} />
      {active?<div className="space-y-3 text-sm">
        <p>Только из личного кабинета врача. Нужны подтверждённая цена, параметры изделий и план работ. Срочные заявки и совпадения кода случая проверит администратор.</p>
        <p>Для слепков врач указывает окно забора. Техник сможет начать работу после приёмки образцов или проверки цифровых файлов.</p>
        {!valid?<p className="text-amber-800">Сначала откройте «Основание начисления» в меню клиники и сверьте договор.</p>:<>
          <div className="space-y-1 rounded-lg border bg-muted/40 p-3">
            <p>Начисление {clinic.accrual_basis==='ready'?'после ОТК всего наряда':'при получении изделий'}</p>
            <p>{clinic.allow_partial_handoff?'Разрешена выдача по частям':'Выдача полным комплектом'}</p>
          </div>
          {changed&&<Label className="items-start leading-normal"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)}/>
            Разрешаю принимать заявки на этих условиях</Label>}
        </>}
      </div>:<p className="text-sm">Заявки проверяет сотрудник лаборатории. У ранее принятых нарядов сохраняются цена, задания и способ выдачи.</p>}
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button variant="outline" disabled={mutation.pending} onClick={close}>Отмена</Button>
        <Button disabled={mutation.pending||!changed||(active&&(!valid||!confirmed))}
          onClick={()=>mutation.send('journal-auto-intake',{clinic:clinic.id,revision:rule?.revision||0,mode,
            accrual:clinic.accrual_revision,partial:clinic.allow_partial_handoff,confirmed},close)}>Сохранить</Button></DialogFooter>
    </DialogContent>
  </Dialog>
}

export function IntakeDecision({order}) {
  const rule=order.intake_decision
  if (!rule||rule.outcome==='manual') return null
  if (rule.outcome==='accepted') return <p className="text-sm text-muted-foreground">Принято автоматически · правило клиники № {rule.revision}</p>
  if (!order.intake) return null
  return <p className="rounded-lg border bg-muted/40 p-3 text-sm"><strong>Ручная проверка.</strong> {reasons[rule.outcome]}</p>
}

export function CollectionFields({branch,enabled,setEnabled,needsReview,onReview}) {
  return <div className="space-y-3 sm:col-span-2">
    <Label className="leading-normal"><Checkbox name="collect" checked={enabled} onCheckedChange={v=>setEnabled(v===true)} />
      Заказать забор при приёмке наряда</Label>
    {enabled&&<>
      <p className="text-sm text-muted-foreground">{branch.address} · Укажите общее количество мест для всех изделий заказа.</p>
      <div className="form-grid">
        <Field label="Дата забора" name="visit_date" type="date" required/>
        <Field label="Количество мест" name="shipment_count" type="number" defaultValue="1" min="1" max="20" required/>
        <Field key={'from-'+branch.id} label="С" name="window_from" type="time" required defaultValue={branch.opens_at?.slice(0,5)}/>
        <Field key={'to-'+branch.id} label="До" name="window_to" type="time" required defaultValue={branch.closes_at?.slice(0,5)}/>
        <Field key={'contact-'+branch.id} label="Контакт для курьера" className="sm:col-span-2" name="collection_contact"
          defaultValue={[branch.contact,branch.phone].filter(Boolean).join(' · ')} required maxLength={200}/>
      </div>
      {needsReview!==null&&<div className="space-y-2 rounded-lg border p-3 text-sm" role="status">
        <p>Филиал изменился. Проверьте адрес, часы забора и контакт для курьера.</p>
        <Label><Checkbox checked={!needsReview} onCheckedChange={v=>onReview(!v)}/>Адрес, время и контакт проверены</Label>
      </div>}
    </>}
  </div>
}

export function CollectionReview({collection:c,defer,onChange}) {
  if (!c) return null
  return <div className="space-y-2 rounded-lg border p-3 text-sm">
    <p><strong>Забор при приёмке</strong> · {date(c.visit_date)}, {c.window_from}–{c.window_to} · мест {c.shipment_count}</p>
    <p>{c.contact}</p>
    <Label className="leading-normal"><Checkbox checked={defer} onCheckedChange={v=>onChange(v===true)}/>
      Отложить забор и привязать места отдельно</Label>
  </div>
}
