import { CalendarClock, ClipboardList, PackageCheck, Wrench } from 'lucide-react'
import { Card } from '@/components/ui/card'
import { useQuery } from './api'
import { Result } from './ui'

export function OrderSummary() {
  const counts=useQuery('dashboard',{},60000)
  const cards = [
    { key: 'active', label: 'Активные заказы', icon: ClipboardList, filter: 'active' },
    { key: 'overdue', label: 'Просрочено', icon: CalendarClock, filter: 'overdue' },
    { key: 'production', label: 'В работе', icon: Wrench, filter: 'work' },
    { key: 'ready', label: 'Готовы к передаче', icon: PackageCheck, filter: 'ready' },
  ]
  return <section aria-label="Сводка по нарядам">
    <Result state={counts}>{data => <div className="mb-4 grid grid-cols-2 gap-2 sm:gap-3 lg:grid-cols-4">
      {cards.map(({ key, label, icon: Icon, filter }) => <Card key={key} className="gap-1 py-0 shadow-none">
        <a className="block h-full rounded-xl p-3 sm:p-4 hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring" href={'#/orders?status=' + filter}>
          <div className="mb-1 flex items-center gap-2 text-sm text-muted-foreground"><Icon size={16} className="shrink-0" aria-hidden="true"/>{label}</div>
          <span className="text-2xl font-[680] proportional-nums">{data[key]}</span>
        </a>
      </Card>)}
    </div>}</Result>
  </section>
}
