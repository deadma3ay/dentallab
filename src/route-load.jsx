import { Problem } from './ui'

// Recalculate immediately while the dispatcher rearranges the manual plan.
// Both types of publication are validated against the current shipments on the server.
export function manualLoad({capacity,carrying},groups) {
  let start=carrying
  const stops=groups.map(group=>{
    let incoming=0,out=0
    for (const point of group) {
      if (!['scheduled','on_way'].includes(point.status)) continue
      start+=point.cargo.load
      incoming+=point.cargo.in
      out+=point.cargo.out
    }
    return {in:incoming,out}
  })
  let peak=start, used=start
  let issue=capacity&&start>capacity?'При выезде не хватает мест. Распределите доставки между курьерами.':null
  stops.forEach((point,index)=>{
    used+=point.in-point.out
    point.after=used
    peak=Math.max(peak,used)
    if (capacity&&used>capacity) issue??='Перегруз после остановки № '+(index+1)+'. Перенесите выдачу выше или распределите заявки.'
  })
  return {start,capacity,peak,finish:used,stops,issue}
}

export function LoadSummary({ profile, showIssue=false }) {
  if (!profile) return null
  return <section aria-label="Загрузка курьера" className="space-y-2 rounded-lg border bg-muted/30 p-3 text-sm">
    <h3 className="font-semibold">Загрузка курьера</h3>
    <dl className="grid gap-3 proportional-nums sm:grid-cols-3">
      {[['На выезде',profile.start],['Максимум',profile.peak],['На возврате',profile.finish]].map(([label,n])=>
        <div key={label} className="flex items-center justify-between gap-2 sm:block">
          <dt className="text-muted-foreground">{label}</dt>
          <dd className={profile.capacity&&n>profile.capacity?'font-semibold text-destructive':'font-semibold'}>
            {n}{profile.capacity?' из '+profile.capacity:''}
          </dd>
        </div>)}
    </dl>
    {!profile.capacity&&<p className="text-xs text-muted-foreground">Вместимость в местах можно указать в смене курьера.</p>}
    {showIssue&&<Problem>{profile.issue}</Problem>}
  </section>
}

export function StopLoad({ row,capacity }) {
  if (!row||(!row.in&&!row.out)) return null
  return <p className={'text-sm proportional-nums '+(capacity&&row.after>capacity?'font-semibold text-destructive':'text-muted-foreground')}>
    {!!row.out&&'Передать '+row.out+' · '}{!!row.in&&'Забрать '+row.in+' · '}
    После остановки {row.after}{capacity?' из '+capacity:''}
  </p>
}
