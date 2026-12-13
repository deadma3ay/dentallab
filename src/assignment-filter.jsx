import { useQuery } from './api'
import { Choice, FilterGroup, Result } from './ui'

export const assignments=[['all','Все'],['assigned','Назначено'],['started','Выполняется'],['paused','На паузе'],['free','Без исполнителя'],['scan','По бирке']]
const withoutWorker=value=>value==='free'||value==='scan'
export const scanLabels={missing:'Ждём скан',review:'На проверке',replace:'Нужна замена',verified:'Проверен'}
const scanStates=[['all','Все'],...Object.entries(scanLabels)]
export const sampleLabels={incident:'Проблема при передаче',receive:'У курьера',review:'Нужна проверка',replace:'Нужна замена слепка',
  reschedule:'Уточнить забор',link:'Забор не указан',pickup:'Ждём забор',received:'Получен до приёмки',checked:'Слепок проверен',
  legacy_pickup:'Забор по заказу',legacy_received:'Получен по заказу'}
export const clearedFilters={worker:'',assignment:'',scan_state:''}

export function assignmentSummary(value,name) {
  return [value.worker&&(name||'Нет открытых заданий'),
    value.assignment&&assignments.find(([id])=>id===value.assignment)?.[1],
    value.scan_state&&'Скан · '+scanLabels[value.scan_state],
    value.sample_state&&'Слепок · '+sampleLabels[value.sample_state]].filter(Boolean).join(' · ')
}

export function AssignmentFilter({value,change,samples=false}) {
  const result=useQuery('orders',{worker_options:'1'})
  return <div className="space-y-4">
    <Result state={result}>{workers=>{
      const options=workers.map(({worker,name,orders,example})=>{
        const duplicate=workers.some(w=>w.worker!==worker&&w.name===name)
        const sameExample=duplicate&&workers.some(w=>w.worker!==worker&&w.name===name&&w.example===example)
        const hint=duplicate?' · наряд № '+example+(sameExample?' · '+worker.slice(0,4):''):''
        return [worker,name+hint+' ('+orders+')']
      })
      if (value.worker&&!workers.some(w=>w.worker===value.worker)) options.push([value.worker,'Нет открытых заданий'])
      return <Choice label="Исполнитель" options={[[ 'all','Все исполнители' ],...options]} value={value.worker||'all'}
        onValueChange={worker=>change({...value,worker:worker==='all'?'':worker,assignment:worker!=='all'&&withoutWorker(value.assignment)?'':value.assignment})}/>
    }}</Result>
    <p className="text-xs text-muted-foreground">В скобках указано число нарядов с незавершёнными заданиями в лаборатории.</p>
    <FilterGroup label="Открытые задания" values={assignments} value={value.assignment||'all'}
      onChange={v=>change({...value,worker:withoutWorker(v)?'':value.worker,assignment:v==='all'?'':v})}/>
    <FilterGroup label="Скан" values={scanStates} value={value.scan_state||'all'}
      onChange={v=>change({...value,scan_state:v==='all'?'':v,...(samples&&v!=='all'?{sample_state:''}:{})})}/>
    {samples&&<Choice label="Слепок или модель" value={value.sample_state||'all'}
      options={[[ 'all','Все состояния' ],...Object.entries(sampleLabels)]}
      onValueChange={v=>change({...value,sample_state:v==='all'?'':v,...(v!=='all'?{scan_state:''}:{})})}/>}
  </div>
}
