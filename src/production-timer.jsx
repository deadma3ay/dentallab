import { useEffect, useState } from 'react'
import { Timer } from 'lucide-react'

export function ProductionTimer({ seconds, paused, planned }) {
  const [elapsed,setElapsed]=useState(Number(seconds))
  useEffect(()=>{
    setElapsed(Number(seconds))
    if (paused) return
    const started=performance.now()
    const tick=setInterval(()=>setElapsed(Number(seconds)+Math.floor((performance.now()-started)/1000)),1000)
    return ()=>clearInterval(tick)
  },[seconds,paused])
  const label=[Math.floor(elapsed/3600),Math.floor(elapsed/60)%60,elapsed%60].map(n=>String(n).padStart(2,'0')).join(':')
  const left=Number(planned)*60-elapsed
  return <div className="flex flex-wrap items-center gap-2 text-sm tabular-nums" aria-label="Учтённое время операции">
    <Timer size={16} />{label}{paused&&<span className="text-muted-foreground">На паузе</span>}
    {Number(planned)>0&&<span className={left<0?'text-amber-900':'text-muted-foreground'}>
      {left<0?'Сверх нормы ':'Осталось '}{Math.ceil(Math.abs(left)/60)} мин
    </span>}
  </div>
}
