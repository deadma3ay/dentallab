import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Choice, Field, Problem, date, staffRoleLabels } from './ui'

const reasons={
  question:'Ждём ответ врача',
  cad:'Согласование CAD',
  stock:'Нехватка материала'
}
const actions={
  question:'Связаться с врачом или проверить запрос',
  cad:'Проверить актуальную версию с врачом',
  stock:'Проверить поставку и резерв'
}

export function WaitRules({rules,accounts,csrf,refresh}) {
  const change=useMutation(csrf)
  const [dialog,setDialog]=useState(null)
  const name=id=>accounts.find(p=>p.id===id)?.name||'Сотрудник недоступен'
  const leads=accounts.filter(p=>!p.disabled_at&&!accounts.find(a=>a.id===p.account_id)?.disabled_at&&
    (dialog?.kind==='stock'?['owner','purchaser','storekeeper']:['owner','administrator']).includes(p.role))
  const options=rows=>rows.map(p=>[p.id,p.name+' · '+staffRoleLabels[p.role]])
  const selected=leads.find(p=>p.id===dialog?.lead_id)
  const substitutes=leads.filter(p=>p.account_id!==selected?.account_id)
  const enough=new Set(leads.map(p=>p.account_id)).size>=2
  function save(enabled) {
    const {kind,revision=0,lead_id,backup_id,minutes}=dialog
    change.send('order-wait-rule',{kind,revision,enabled,lead_id,backup_id,minutes},()=>{
      setDialog(null)
      refresh()
    })
  }
  return <section className="panel mt-4 divide-y" aria-label="Контроль ожидания">
    <div className="space-y-1 px-5 py-4">
      <h2 className="font-semibold">Контроль ожидания</h2>
      <p className="text-sm text-muted-foreground">Исполнитель получит уведомление сразу. Если причина останется, замещающий получит одно напоминание в Dental.</p>
    </div>
    {Object.entries(reasons).map(([kind,label])=>{
      const rule=rules.find(row=>row.kind===kind)
      return <div key={kind} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
        <div className="min-w-0 break-words"><p className="font-medium">{label}</p>
          <p className="text-sm text-muted-foreground">{rule?.lead_id?
            name(rule.lead_id)+' · через '+rule.minutes+' мин — '+name(rule.backup_id):'Выключено'}</p></div>
        <Button size="sm" variant="outline" aria-label={(rule?.lead_id?'Изменить':'Настроить')+' · '+label}
          onClick={()=>{change.setError('');setDialog({kind,...rule,minutes:rule?.minutes??60})}}>{rule?.lead_id?'Изменить':'Настроить'}</Button>
      </div>
    })}
    <Dialog open={!!dialog} onOpenChange={open=>{if(!open&&!change.pending){setDialog(null);refresh()}}}>
      {dialog&&<DialogContent>
        <DialogHeader>
          <DialogTitle>{reasons[dialog.kind]}</DialogTitle>
          <DialogDescription>Время идёт непрерывно, включая выходные. При включении отсчёт по текущим задержкам начнётся сейчас.</DialogDescription>
        </DialogHeader>
        <form className="min-w-0 space-y-4" onSubmit={e=>{e.preventDefault();save(true)}}>
          {enough?<><Choice label="Исполнитель" options={options(leads)} required value={dialog.lead_id||''}
            onValueChange={value=>setDialog({...dialog,lead_id:value,backup_id:''})}/>
            <Field label="Допустимое ожидание, мин" type="number" inputMode="numeric" min={1} max={43200} required
              value={dialog.minutes} onChange={event=>setDialog({...dialog,minutes:event.target.value})}/>
            <Choice label="Замещающий сотрудник" options={options(substitutes)} value={dialog.backup_id||''}
              required disabled={!selected} onValueChange={value=>setDialog({...dialog,backup_id:value})}/></>:
            <p className="text-sm">{dialog.kind==='stock'?'Пригласите кладовщика или закупщика.':'Пригласите администратора.'} Нужны два сотрудника с разными учётными записями.</p>}
          {dialog.changed_by&&rules.some(r=>r.kind===dialog.kind&&r.lead_id)&&
            <p className="text-sm text-muted-foreground">Изменения действуют для новых задержек. Выключение снимет и текущие напоминания.</p>}
          <Problem>{change.error}</Problem>
          <DialogFooter>
            {rules.some(r=>r.kind===dialog.kind&&r.lead_id)&&<Button type="button" variant="outline" disabled={change.pending}
              onClick={()=>save(false)}>Выключить</Button>}
            <Button type="button" variant="outline" disabled={change.pending} onClick={()=>setDialog(null)}>Отмена</Button>
            <Button type="submit" disabled={!enough||!selected||!dialog.backup_id||change.pending}>Сохранить</Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </section>
}

export function WaitHistory({order,owner}) {
  const [now,setNow]=useState(Date.now)
  const running=order.waits?.some(w=>!w.closed_at)
  useEffect(()=>{
    if (!running) return
    const timer=setInterval(()=>setNow(Date.now()),5000)
    return ()=>clearInterval(timer)
  },[running])
  if (!order.waits?.length) return null
  const waits=order.waits.map(w=>w.closed_at?w:{...w,
    elapsed:Math.max(w.elapsed,Math.floor((now-Date.parse(w.opened_at))/60000)),
    overdue:w.overdue||now>=Date.parse(w.deadline)})
  const active=waits.filter(w=>!w.closed_at)
  return <div className="space-y-2 text-sm">
    {active.map(w=><div key={w.id} className="space-y-1 break-words rounded-lg border bg-card p-3">
      <p className="font-medium">{reasons[w.kind]} · {w.lead}</p>
      <p className="text-muted-foreground">{w.elapsed} мин · {w.overdue?'Срок истёк':'До '+date(w.deadline,true)} · замещает {w.backup}</p>
      {w.kind==='question'?<p>{actions.question}</p>:w.kind==='stock'&&!owner?<p>{actions.stock}</p>:
        <a className="table-link" href={w.kind==='cad'?'#/orders/'+order.id+'?tab=files':'#/stock/'+w.source_id}>
          {w.kind==='stock'?w.detail.split(' · ')[0]+' · ':''}{actions[w.kind]}</a>}
    </div>)}
    <details className="rounded-lg border bg-card px-3 py-2">
      <summary className="cursor-pointer font-medium">История ожидания · {order.waits.length}</summary>
      <ul className="mt-2 divide-y">{waits.map(w=><li key={w.id} className="space-y-1 break-words py-2">
        <p>{w.kind==='stock'&&!owner?reasons.stock:w.detail} · {date(w.opened_at,true)}</p>
        <p className="text-muted-foreground">Правило № {w.revision} · {w.lead} · {w.minutes} мин · {w.backup}</p>
        <p>{w.overdue?'Напоминание стало доступно '+date(w.deadline,true):w.closed_at?'До напоминания':'Напоминание '+date(w.deadline,true)}</p>
        {w.closed_at&&<p>{{access:'Доступ приостановлен',disabled:'Правило выключено',ended:'Ожидание завершено'}[w.closed_reason]} · {date(w.closed_at,true)}</p>}
      </li>)}</ul>
    </details>
  </div>
}
