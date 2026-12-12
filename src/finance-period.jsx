import { useState } from 'react'
import { History, LockKeyhole, LockKeyholeOpen } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Field, Problem, date, fields, rub } from './ui'

function monthLink(clinic,to) {
  return '#/finance/reconciliation?'+new URLSearchParams({clinic,from:to.slice(0,7)+'-01',to})
}

export function FinancePeriod({ csrf,clinic,report,refresh }) {
  const {through,can_close:close,can_reopen:reopen,next,history,previous,version}=report.period
  const [dialog,setDialog]=useState(false)
  const [log,setLog]=useState(false)
  const mutation=useMutation(csrf)
  const atMonth=end=>report.from===end.slice(0,7)+'-01'&&report.to===end
  const name=report.clinic.legal_name||report.clinic.name
  return <section className="border-t px-5 py-3 text-sm" aria-label="Закрытие периода">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div>
        <p className="font-medium">{through?'Закрыто по '+date(through)+' включительно':'Периоды открыты'}</p>
        <p className="text-muted-foreground">{through?'Для записи задним числом в закрытом периоде требуется решение владельца.':
          'После сверки владелец может закрыть полный завершённый месяц.'}</p>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {history.length>0&&<Button variant="ghost" size="sm" onClick={()=>setLog(!log)} aria-expanded={log}>
          <History />История</Button>}
        {through&&!atMonth(through)&&<Button asChild size="sm" variant="outline"><a href={monthLink(clinic,through)}>Последний закрытый</a></Button>}
        {next&&!atMonth(next)&&<Button asChild size="sm" variant="outline"><a href={monthLink(clinic,next)}>
          {through?'Следующий месяц':'Прошлый месяц'}</a></Button>}
        {(close||reopen)&&<Dialog open={dialog} onOpenChange={open=>{
          if (!mutation.pending) {mutation.setError('');setDialog(open)}
        }}>
          <DialogTrigger asChild><Button variant="outline" size="sm">
            {reopen?<><LockKeyholeOpen />Открыть для исправления</>:<><LockKeyhole />Закрыть месяц</>}
          </Button></DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{reopen?'Открыть период для исправления':'Закрыть расчёты по '+date(report.to)}</DialogTitle>
              <DialogDescription>{name} · {date(report.from)} – {date(report.to)}</DialogDescription>
            </DialogHeader>
            <form className="space-y-4" onSubmit={event=>{
              event.preventDefault()
              mutation.send(reopen?'finance-period-reopen':'finance-period-close',
                {clinic,from:report.from,to:report.to,version,...fields(event.currentTarget)},
                ()=>{setDialog(false);refresh()})
            }}>
              <p className="text-sm">{reopen?
                (previous?'Расчёты по '+date(previous)+' включительно останутся закрытыми.':'Откроются все ранее закрытые даты этой клиники.')+
                ' После исправления повторите сверку и закройте месяц.':
                'Сдачи и поступления по этой клинике за все даты по '+date(report.to)+' включительно будут заблокированы для ввода задним числом. Сохранится снимок итогов.'}</p>
              <p className="font-semibold">Сальдо на конец · {rub(report.closing)}</p>
              <Field label={reopen?'Причина открытия':'Основание закрытия'} name="reason" maxLength={500} required autoComplete="off" />
              <Problem>{mutation.error}</Problem>
              <DialogFooter>
                <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setDialog(false)}>Отмена</Button>
                <Button type="submit" disabled={mutation.pending}>{reopen?'Открыть период':'Подтвердить закрытие'}</Button>
              </DialogFooter>
            </form>
          </DialogContent>
        </Dialog>}
      </div>
    </div>
    {log&&<div className="mt-4 divide-y" aria-label="История периодов">
      {history.map(event=><div key={event.id} className="py-2">
        <p>{event.reopens_id?'Открытие для исправления':'Закрытие'} по {date(event.through_on)} · {rub(event.closing)}</p>
        <p className="break-words text-muted-foreground">{date(event.created_at,true)} · {event.author} · {event.reason}</p>
      </div>)}
      {history.length===24&&<p className="pt-2 text-muted-foreground">Показаны последние 24 решения. Полная история доступна в выгрузке лаборатории.</p>}
    </div>}
  </section>
}
