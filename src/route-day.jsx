import { labCity } from './lab-time'
import { useState } from 'react'
import { CalendarClock } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Problem, date } from './ui'

const notes={
  early:'Проверка начнётся с открытием лаборатории.',
  closed:'Сегодня выходной лаборатории.',
  ended:'Рабочий день окончен.',
  unconfigured:'Задайте общие часы работы лаборатории в календаре производства.',
  open:'Проверяем заявки на сегодня.',
  empty:'Заявок пока нет. В течение смены проверим снова.',
  queued:'Заявки собраны. Нажмите «Рассчитать маршрут».',
  needs_input:'Часть данных требует проверки. Откройте заявки ниже.',
  review:'Сверьте предыдущую отправку перед новым расчётом.',
  individual:'Уже есть расчёт для отдельного курьера.',
  manual:'Используется ранее созданный расчёт.',
  published:'Маршрут опубликован. Дальнейшие изменения попадут в перерасчёт.',
  ready:'Есть предложение для проверки.',
  failed:'Проверьте ошибку расчёта. Автоматического повтора не будет.',
  provider_waiting:'Сервис принял задачу. Ожидается результат.',
  interrupted:'Расчёт прерван. Проверьте отправку.',
  running:'Расчёт выполняется.',
}

export function RoutingDay({ schedule,csrf,refresh,day }) {
  const update=useMutation(csrf)
  const [confirm,setConfirm]=useState(false)
  if (!schedule?.journal) return null
  const {enabled,window:hours,last}=schedule
  const canStart=hours.state!=='unconfigured'
  const state=hours.state==='open'&&last?last.state:hours.state
  const today=hours.date===day
  function save() {
    update.send('routing-day-save',{enabled:!enabled,revision:schedule.revision,calendar_revision:hours.revision},()=>{
      setConfirm(false)
      refresh()
    })
  }
  return <section className="space-y-3 rounded-lg border p-4 text-sm" aria-label="Подготовка рейса">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <h3 className="flex items-center gap-2 font-semibold"><CalendarClock className="size-4"/>Подготовка рейса</h3>
      <span className="text-muted-foreground">{enabled?'По календарю лаборатории':'Вручную'}</span>
    </div>
    <div className="space-y-1">
      <p>Сегодня, {date(hours.date)}{hours.start?' · '+hours.start+'–'+hours.end+' · '+labCity():''}</p>
      <p role="status">{enabled||!canStart||hours.state==='closed'?notes[state]:
        'Собирайте заявки по расписанию лаборатории. Публикация остаётся за диспетчером.'}</p>
      {enabled&&last&&<p className="text-muted-foreground">
        {last.pending!=null&&<>Заявок {last.pending} · подходит {last.eligible??0} · </>}
        Проверено {date(last.checked,true)}
      </p>}
      {enabled&&!today&&<a href={'#/logistics/routes?date='+hours.date+'&inputs=1'} className="table-link">Открыть сегодняшний рейс</a>}
    </div>
    <div className="flex flex-wrap items-center gap-2">
      <Dialog open={confirm} onOpenChange={v=>{if (!update.pending) {update.setError('');setConfirm(v)}}}>
        <DialogTrigger asChild><Button type="button" size="sm" variant="outline" disabled={!enabled&&!canStart}>
          {enabled?'Отключить подготовку':'Включить по календарю'}
        </Button></DialogTrigger>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{enabled?'Отключить подготовку рейса?':'Готовить рейс по календарю?'}</DialogTitle>
            <DialogDescription>{enabled?
              'Уберём из очереди неотправленные утренние расчёты. Ручные расчёты и опубликованные маршруты сохранятся.':
              'В рабочие дни Dental проверит смены, заявки, окна и вместимость. Владелец получит одно уведомление за день, когда появятся заявки.'}</DialogDescription>
          </DialogHeader>
          {!enabled&&<p className="text-sm">Проверка идёт при работе владельца в Dental. Для работы без открытого кабинета нужно серверное расписание. Маршрут рассчитывается в Dental. Публикацию подтверждает диспетчер или владелец.</p>}
          <Problem>{update.error}</Problem>
          <DialogFooter className="gap-2">
            <DialogClose asChild><Button type="button" variant="outline" disabled={update.pending}>Отмена</Button></DialogClose>
            <Button type="button" disabled={update.pending} onClick={save}>{enabled?'Отключить':'Включить подготовку'}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <Button type="button" size="sm" variant="ghost" asChild><a href="#/settings/calendar">Календарь производства</a></Button>
    </div>
  </section>
}
