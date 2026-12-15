import { useState } from 'react'
import { ChevronDown, Map, Navigation, Route } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { RouteMapCanvas } from './route-map-canvas'

function destination(point) {
  if (point.branch_check) return null
  const p=point.navigation_point??point.point
  if (Number.isFinite(p?.lat)&&Number.isFinite(p?.lon)) return p.lat+','+p.lon
  return point.address?.trim()?.replaceAll('~',' ')||null
}

// Links are followed only on explicit request. Do not send identifiers, names or notes.
function directions(stops) {
  return 'https://yandex.ru/maps/?rtext=~'+stops.map(s=>encodeURIComponent(s).replaceAll('%2C',',')).join('~')+'&rtt=auto'
}

export function NavigationLink({point}) {
  const end=destination(point)
  if (!end||!['scheduled','on_way'].includes(point.status)) return null
  return <Button asChild size="sm" variant="outline"><a href={directions([end])} rel="noreferrer" title="Построить путь в Яндекс Картах">
    <Navigation/>Навигатор</a></Button>
}

export function RouteOverview({stops,driver=false}) {
  const [open,setOpen]=useState(false)
  const [picked,setPicked]=useState(null)
  if (!stops.length) return null
  const visits=stops.map((stop,i)=>{
    const active=stop.find(p=>p.status==='on_way')??stop.find(p=>p.status==='scheduled')
    const point=active??stop[0]
    const hold=stop.some(p=>p.branch_check)
    const coords=hold?null:point.navigation_point??point.point
    return {number:i+1,point,hold,done:!active,label:point.address,lat:coords?.lat,lon:coords?.lon}
  })
  const pending=visits.filter(v=>!v.done)
  const next=pending.find(v=>v.point.status==='on_way')??pending[0]
  if (next) next.current=true
  const markers=visits.filter(v=>Number.isFinite(v.lat)&&Number.isFinite(v.lon))
  const missing=visits.filter(v=>!markers.includes(v))
  const focus=markers.find(m=>m.point.id===picked)??next??markers[0]
  const ends=pending.map(v=>!v.hold&&destination(v.point))
  const road=ends.length>1&&ends.length<=8&&ends.every(Boolean)&&directions(ends)
  return <section className={driver?'mb-3 rounded-xl border bg-card p-3':'border-b p-4'}>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <Button type="button" variant="outline" aria-expanded={open} onClick={()=>setOpen(!open)}>
        <Map/>Карта маршрута<ChevronDown className={open?'rotate-180':''}/>
      </Button>
      {driver&&!open&&next&&!next.hold&&<div className="flex flex-wrap items-center gap-2 text-sm">
        <span className="break-words">Остановка {next.number} · {next.label}</span>
        <NavigationLink point={next.point}/>
      </div>}
      {open&&road&&road.length<=2000&&<Button asChild variant="outline">
        <a href={road} rel="noreferrer" title="Открыть оставшиеся остановки в Яндекс Картах"><Route/>Маршрут по дорогам</a>
      </Button>}
    </div>
    {open&&<div className="mt-3 space-y-3">
      {!!markers.length&&<RouteMapCanvas markers={markers} selected={focus?.number}
        onSelect={n=>setPicked(visits[n-1].point.id)}/>}
      {focus&&<div className="flex flex-wrap items-center justify-between gap-2">
        <div className="min-w-0 break-words text-sm"><strong>{focus.number}. {focus.point.clinic}</strong>
          <p>{focus.hold?'Нужно сверить адрес':focus.label}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {!focus.hold&&<NavigationLink point={focus.point}/>}
          <Button type="button" size="sm" variant="outline"
            onClick={()=>document.getElementById('route-stop-'+focus.number)?.scrollIntoView({block:'center'})}>К визиту</Button>
        </div>
      </div>}
      {!!missing.length&&<p role="status" className="text-sm">Нет подтверждённых координат для остановок № {missing.map(v=>v.number).join(', ')}.
        {!driver&&' Проверьте адреса и координаты рейса.'}</p>}
      {(markers.length>1||!!pending.length)&&<p className="text-sm text-muted-foreground">{markers.length>1&&'Пунктир показывает порядок визитов. '}
        {!!pending.length&&'Навигация по дорогам откроется в Яндекс Картах.'}</p>}
    </div>}
  </section>
}
