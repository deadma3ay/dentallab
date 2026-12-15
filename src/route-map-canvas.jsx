import { useEffect, useId, useRef, useState } from 'react'
import { Maximize, Minus, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'

const tileSize=256
const maxZoom=19
const clamp=(value,min,max)=>Math.max(min,Math.min(max,value))
const scale=zoom=>tileSize*2**zoom

// Normalised Web Mercator coordinates. Use the nearest copy of the world for
// consecutive stops, so a route crossing 180° doesn't stretch around the globe.
function project(markers) {
  let previous
  return markers.map(marker=>{
    let x=(Number(marker.lon)+180)/360
    if (previous!==undefined) x+=Math.round(previous-x)
    previous=x
    const latitude=clamp(Number(marker.lat),-85.05112878,85.05112878)*Math.PI/180
    return {...marker,x,y:clamp(.5-Math.asinh(Math.tan(latitude))/(2*Math.PI),0,1)}
  })
}

function fit(points,width,height) {
  const xs=points.map(point=>point.x),ys=points.map(point=>point.y)
  const left=Math.min(...xs),right=Math.max(...xs),top=Math.min(...ys),bottom=Math.max(...ys)
  // Leave the stops clear of the controls above and attribution below.
  const extent=Math.max((right-left)/Math.max(1,width-76),(bottom-top)/Math.max(1,height-166))
  const zoom=clamp(Math.floor(Math.log2(1/(tileSize*extent))),0,16)
  return {x:(left+right)/2,y:(top+bottom)/2,zoom}
}

function visibleTiles(left,top,width,height,zoom) {
  const n=2**zoom,tiles=[]
  const endY=Math.min(n,Math.ceil((top+height)/tileSize))
  for (let y=Math.max(0,Math.floor(top/tileSize));y<endY;y++) {
    for (let x=Math.floor(left/tileSize);x<Math.ceil((left+width)/tileSize);x++) {
      const col=((x%n)+n)%n
      tiles.push({key:zoom+'/'+x+'/'+y,url:'https://tile.openstreetmap.org/'+zoom+'/'+col+'/'+y+'.png',
        left:x*tileSize-left,top:y*tileSize-top})
    }
  }
  return tiles
}

// Keep each stop separately clickable even when several visits use one address.
// A leader connects displaced numbers back to the exact geographic point.
const offsets=Array.from({length:169},(_,i)=>[i%13-6,Math.floor(i/13)-6])
  .sort(([x,y],[a,b])=>x*x+y*y-a*a-b*b)
function positionStops(points,left,top,pixels,width,height) {
  const occupied=[]
  return points.map(point=>{
    const px=point.x*pixels-left,py=point.y*pixels-top
    let x=px,y=py
    const visible=x>=0&&x<=width&&y>=0&&y<=height
    if (visible) {
      for (const [dx,dy] of offsets) {
        const a=px+dx*50,b=py+dy*50
        if (a<23||a>width-23||b<75||b>height-68) continue
        if (occupied.some(stop=>Math.hypot(stop.x-a,stop.y-b)<46)) continue
        x=a
        y=b
        break
      }
      occupied.push({x,y})
    }
    return {...point,x,y,px,py,visible}
  })
}

function RouteLines({stops}) {
  const arrow=useId()
  return <svg aria-hidden="true" className="pointer-events-none absolute inset-0 size-full text-primary">
    <defs>
      <marker id={arrow} orient="auto" markerUnits="userSpaceOnUse" markerWidth="16" markerHeight="16" refX="8" refY="8">
        <path d="M2 1 L15 8 L2 15 L5 8 Z" fill="currentColor" stroke="white" strokeWidth="1.5" strokeLinejoin="round"/>
      </marker>
    </defs>
    {stops.map((to,index)=>{
      const from=stops[index-1]
      if (!from||to.number!==from.number+1) return null
      const path=from.x+','+from.y+' '+(from.x+to.x)/2+','+(from.y+to.y)/2+' '+to.x+','+to.y
      return <g key={to.number} strokeLinecap="round" fill="none">
        <polyline points={path} stroke="white" strokeWidth="5" opacity=".9"/>
        <polyline points={path} stroke="currentColor" strokeWidth="2.5" strokeDasharray="6 6" markerMid={'url(#'+arrow+')'}/>
      </g>
    })}
    {stops.map(stop=>stop.visible&&(stop.px!==stop.x||stop.py!==stop.y)&&
      <g key={stop.number}>
        <line x1={stop.x} y1={stop.y} x2={stop.px} y2={stop.py} stroke="#52617a" strokeWidth="1.5"/>
        <circle cx={stop.px} cy={stop.py} r="4" fill="currentColor" stroke="white" strokeWidth="1.5"/>
      </g>)}
  </svg>
}

export function RouteMapCanvas({markers,selected,onSelect}) {
  const canvas=useRef(null)
  const drag=useRef(null)
  const [{width,height},measure]=useState({width:0,height:0})
  const [manual,setManual]=useState(null)
  const [unavailable,setUnavailable]=useState(false)
  const [online,setOnline]=useState(()=>navigator.onLine)
  useEffect(()=>{
    const update=()=>{setOnline(navigator.onLine);setUnavailable(false)}
    window.addEventListener('online',update)
    window.addEventListener('offline',update)
    return ()=>{window.removeEventListener('online',update);window.removeEventListener('offline',update)}
  },[])
  const previousSelection=useRef(selected)
  useEffect(()=>{
    const observer=new ResizeObserver(([entry])=>{
      const w=Math.round(entry.contentRect.width),h=Math.round(entry.contentRect.height)
      measure(size=>size.width===w&&size.height===h?size:{width:w,height:h})
    })
    observer.observe(canvas.current)
    return ()=>observer.disconnect()
  },[])
  const points=project(markers)
  const frame=JSON.stringify([width,height,points.map(p=>[p.number,p.x,p.y])])
  const ready=width>0&&height>0&&points.length>0
  const view=manual?.frame===frame?manual:ready?fit(points,width,height):{x:.5,y:.5,zoom:0}
  const pixels=scale(view.zoom)
  const left=Math.round(view.x*pixels-width/2),top=Math.round(view.y*pixels-height/2)
  const tiles=ready&&online?visibleTiles(left,top,width,height,view.zoom):[]
  const stops=ready?positionStops(points,left,top,pixels,width,height):[]
  const focus=points.find(p=>p.number===selected)
  useEffect(()=>{
    if (previousSelection.current===selected||!ready) return
    previousSelection.current=selected
    if (!focus) return
    const x=focus.x*pixels-left,y=focus.y*pixels-top
    if (x<22||x>width-22||y<75||y>height-68)
      setManual({frame,x:focus.x,y:focus.y,zoom:view.zoom})
  },[selected,ready,frame,focus,left,top,pixels,width,height,view.zoom])
  function pan(start,dx,dy) {
    setManual({frame,zoom:start.zoom,x:start.x+dx/scale(start.zoom),y:clamp(start.y+dy/scale(start.zoom),0,1)})
  }
  function zoom(step) {
    const center=step>0&&focus?focus:view
    setManual({frame,x:center.x,y:center.y,zoom:clamp(view.zoom+step,0,maxZoom)})
  }
  function startDrag(event) {
    if (!event.isPrimary||event.button!==0||event.target.closest('button,a')) return
    event.currentTarget.setPointerCapture(event.pointerId)
    drag.current={id:event.pointerId,x:event.clientX,y:event.clientY,view}
  }
  function move(event) {
    const start=drag.current
    if (start?.id===event.pointerId) pan(start.view,start.x-event.clientX,start.y-event.clientY)
  }
  function finish(event) {
    if (drag.current?.id===event.pointerId) drag.current=null
  }
  function keys(event) {
    if (event.target!==event.currentTarget||event.ctrlKey||event.metaKey||event.altKey) return
    if (!event.key.startsWith('Arrow')) return
    const vector={ArrowLeft:[-64,0],ArrowRight:[64,0],ArrowUp:[0,-64],ArrowDown:[0,64]}[event.key]
    if (!vector) return
    event.preventDefault()
    pan(view,...vector)
  }
  const control="size-11 bg-card shadow-sm"
  return <div ref={canvas} role="region" aria-label="Карта маршрута" tabIndex={0}
    className="relative isolate h-[clamp(320px,47svh,420px)] w-full cursor-grab touch-none overflow-hidden rounded-lg border bg-muted select-none focus-visible:outline-2 focus-visible:outline-ring active:cursor-grabbing"
    onPointerDown={startDrag} onPointerMove={move} onPointerUp={finish} onPointerCancel={finish} onLostPointerCapture={finish} onKeyDown={keys}>
    {tiles.map(tile=><img key={tile.key} src={tile.url} referrerPolicy="origin" alt="" draggable={false} loading="lazy"
      width={tileSize} height={tileSize} className="pointer-events-none absolute max-w-none"
      style={{left:tile.left,top:tile.top}}
      onError={event=>{event.currentTarget.hidden=true;setUnavailable(true)}}
      onLoad={()=>{if(unavailable&&!canvas.current?.querySelector('img[hidden]'))setUnavailable(false)}}/>)}
    <RouteLines stops={stops}/>
    {stops.filter(stop=>stop.visible).map(stop=>{
      const active=selected===stop.number
      const name='Остановка '+stop.number+' · '+stop.label
      const style=stop.current?'border-white bg-primary text-primary-foreground':
        stop.done?'border-white bg-slate-600 text-white':'border-primary bg-card text-primary'
      return <Button key={stop.number} data-stop={stop.number} type="button" variant="ghost" size="icon"
        className={'absolute size-11 -translate-x-1/2 -translate-y-1/2 rounded-full p-0 transition-none hover:bg-transparent '+(active?'z-10':'')}
        style={{left:stop.x,top:stop.y}} aria-label={name} title={name} aria-pressed={active}
        aria-current={stop.current?'step':undefined} onClick={()=>onSelect(stop.number)}>
        <span className={'grid size-9 place-items-center rounded-full border-2 font-bold proportional-nums shadow-md '+style+
          (active?' ring-[3px] ring-foreground ring-offset-2 ring-offset-white':'')}>{stop.number}</span>
      </Button>
    })}
    <div className="absolute inset-x-2 top-2 z-20 flex items-center justify-between gap-1">
      <Button type="button" className="h-11 min-w-0 shrink whitespace-normal bg-card px-2 leading-4 shadow-sm" variant="outline" onClick={()=>setManual(null)}>
        {width>=270&&<Maximize/>}Весь маршрут
      </Button>
      <div className="flex gap-1">
        <Button type="button" size="icon" className={control} variant="outline" aria-label="Уменьшить масштаб"
          disabled={view.zoom<=0} onClick={()=>zoom(-1)}><Minus/></Button>
        <Button type="button" size="icon" className={control} variant="outline" aria-label="Увеличить масштаб"
          disabled={view.zoom>=maxZoom} onClick={()=>zoom(1)}><Plus/></Button>
      </div>
    </div>
    <div className="pointer-events-none absolute inset-x-0 bottom-0 z-20 flex flex-wrap items-end justify-between text-xs">
      {(!online||unavailable)&&<span role="status" className="bg-white px-2 py-1 font-medium">Подложка карты недоступна</span>}
      <a href="https://www.openstreetmap.org/copyright"
        className="pointer-events-auto ml-auto bg-white/95 px-2 py-1 text-foreground underline">© OpenStreetMap contributors</a>
    </div>
  </div>
}
