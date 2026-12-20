import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Choice, Problem } from './ui'

const bands=[
  {max:.1,label:'0–0,1 мм',color:'#dc2a37'},
  {max:.3,label:'0,1–0,3 мм',color:'#f68d23'},
  {max:1,label:'0,3–1 мм',color:'#e4c829'},
  {max:2,label:'1–2 мм',color:'#339881'},
  {max:Infinity,label:'2 мм и больше',color:'#386aba'},
]

export function clearanceColor(distance) {
  return bands.find(band=>distance<band.max).color
}

function archOf(teeth) {
  const values=String(teeth??'').match(/(?:^|\D)([1-8][1-8])(?=$|\D)/g)?.map(value=>Number(value.trim().replace(/^\D+/,'')))??[]
  const arches=new Set(values.map(value=>[1,2,5,6].includes(Math.floor(value/10))?'upper':'lower'))
  return arches.size===1?[...arches][0]:null
}

export function ClearancePanel({parts,models,teeth,setMap}) {
  const [mode,setMode]=useState('distance')
  const [restoration,setRestoration]=useState(null)
  const [reference,setReference]=useState(null)
  const [request,calculate]=useState(null)
  const [state,setState]=useState(null)
  const restorations=models.flatMap((model,index)=>model.registered&&model.role==='restoration'?[[String(index),model.label]]:[])
  const arch=archOf(teeth)
  const opposite=arch==='upper'?'lower':arch==='lower'?'upper':null
  const references=models.flatMap((model,index)=>model.registered&&
    ['antagonist','upper','lower'].includes(model.role)?[[String(index),model.shortLabel]]:[])
  const antagonists=references.filter(([index])=>{
    const role=models[Number(index)].role
    return role==='antagonist'||(opposite&&role===opposite)
  })
  const chosen=restoration??restorations[0]?.[0]
  const target=reference??(antagonists.length===1?antagonists[0][0]:'')
  useEffect(()=>{
    if (!request) return
    const worker=new Worker(new URL('./clearance.worker.js',import.meta.url),{type:'module'})
    function stop(){clearTimeout(timer);worker.terminate()}
    function fail(message){stop();setState({error:message})}
    const timer=setTimeout(()=>fail('Карта не рассчиталась за 30 секунд. Попробуйте облегчённый экспорт.'),30000)
    worker.onerror=()=>fail('Не удалось запустить расчёт карты.')
    worker.onmessage=({data})=>{
      if (data.error) return fail(data.error)
      stop()
      setMap({index:request.from,distances:data.distances,hits:data.hits})
      setState({done:true,count:data.count})
    }
    worker.postMessage({restoration:parts[request.from],opposing:parts[request.to],mode:request.mode})
    return stop
  },[request,parts,setMap])
  useEffect(()=>()=>{setMap(null)},[setMap])
  function clear(){
    calculate(null)
    setMap(null)
    setState(null)
  }
  if (!restorations.length||!references.length)
    return <p className="text-sm text-muted-foreground">Для анализа нужны совмещённые слои реставрации и челюсти.</p>
  return <section aria-label="Карта зазоров" className="space-y-3 rounded-lg border p-3">
    <h3 className="font-semibold">Анализ поверхностей</h3>
    <div className="grid gap-3 sm:grid-cols-2">
      <Choice label="Проверка" value={mode} options={ [['distance','Расстояние до поверхности'],['intersections','Пересечения поверхностей']] }
        onValueChange={value=>{clear();setMode(value)}}/>
      {restorations.length>1&&<Choice label="Реставрация" value={chosen} options={restorations}
        onValueChange={value=>{clear();setRestoration(value)}}/>}
      <Choice label="Сравнить с" value={target} options={references} placeholder="Выберите челюсть"
        onValueChange={value=>{clear();setReference(value)}}/>
    </div>
    <div className="flex flex-wrap gap-2">
      <Button type="button" variant="outline" disabled={!target||state?.pending} onClick={()=>{
        setMap(null)
        setState({pending:true})
        calculate({from:Number(chosen),to:Number(target),mode})
      }}>{state?.pending?'Рассчитываем…':mode==='intersections'?'Найти пересечения':'Показать карту зазоров'}</Button>
      {state&&<Button type="button" variant="outline" onClick={clear}>{state.pending?'Отменить расчёт':'Скрыть карту'}</Button>}
    </div>
    {state?.error&&<Problem>{state.error}</Problem>}
    {state?.done&&mode==='intersections'&&<p role="status" className="text-sm">
      {state.count?'Красным отмечены участки сетки реставрации, которые пересекают выбранную поверхность.':
        'В текущем положении пересечений поверхностей не найдено.'}
    </p>}
    {state?.done&&mode==='distance'&&<>
      <ul className="flex flex-wrap gap-x-4 gap-y-2 text-sm" aria-label="Шкала зазоров">
        {bands.map(band=><li key={band.label} className="flex items-center gap-1.5">
          <span aria-hidden="true" className="size-3 rounded-sm" style={{background:band.color}}/>{band.label}
        </li>)}
      </ul>
      <p className="text-sm text-muted-foreground" role="status">Цвет показывает расстояние до ближайшей точки выбранной поверхности. Для проверки пересечений выберите соответствующий режим.</p>
    </>}
  </section>
}
