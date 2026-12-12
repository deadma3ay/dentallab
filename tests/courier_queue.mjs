import {test} from 'node:test'
import assert from 'node:assert/strict'
import {webcrypto} from 'node:crypto'
import {enqueueMark, lifetime, localPoints, pendingMarks, sendPending} from '../src/courier-queue.js'

const storage={
  setItem(k,v) {this[k]=v},
  getItem(k) {return this[k]??null},
  removeItem(k) {delete this[k]},
}
for (const [k,v] of Object.entries({window:new EventTarget(),localStorage:storage,navigator:{},crypto:webcrypto}))
  Object.defineProperty(globalThis,k,{configurable:true,value:v})

function plan() {
  const common={actions:['depart'],route_stop_id:'stop',status:'scheduled'}
  return {date:'2030-01-05',synced_at:Date.now(),published:{revision:7},points:[
    {...common,id:'p',kind:'pickup',shipments:[{id:'p1',state:'origin'}]},
    {...common,id:'d',kind:'delivery',strict_handoff:true,receipt_required:true,
      shipments:[{id:'a',state:'courier'},{id:'b',state:'origin'}]},
  ]}
}
const depart={id:'p',route_stop_id:'stop',step:'depart'}
test('the whole stop waits until both boxes are loaded, local state cannot sign a receipt',()=>{
  const route=plan()
  assert.deepEqual(localPoints(route,[]).map(p=>p.actions),[[],[]])
  route.points[1].shipments[1].state='courier'
  enqueueMark('driver',route,depart)
  enqueueMark('driver',route,{...depart,step:'arrive'})
  const delivery={id:'d',step:'deliver',shipment_ids:['a']}
  assert.throws(()=>enqueueMark('driver',route,delivery),/получателя/)
  enqueueMark('driver',route,{...delivery,recipient:'Стойка'})
  const rows=pendingMarks('driver')
  assert.equal(rows.length,3)
  assert.deepEqual(pendingMarks('other'),[])
  const [pickup,drop]=localPoints(route,rows)
  assert.ok(pickup.actions.includes('collect'))
  assert.ok(drop.actions.includes('deliver'))
  assert.equal(drop.shipments[0].waiting,true)
  assert.equal(drop.shipments[1].waiting,undefined)
  assert.equal(drop.shipments[0].state,'courier')
  assert.equal(route.points[1].shipments[0].waiting,undefined)
  route.published.revision++
  assert.deepEqual(localPoints(route,rows).map(p=>p.actions),[[],[]])
})

test('lost shipment stays with its last holder and only the other package can be delivered offline',()=>{
  const route=plan()
  route.points[1].shipments[1].state='courier'
  enqueueMark('loss',route,depart)
  enqueueMark('loss',route,{...depart,step:'arrive'})
  const incident={id:'d',step:'incident',shipment_ids:['b'],custody_revision:1,incident_kind:'lost',note:'Проверяем'}
  assert.throws(()=>enqueueMark('loss',route,{...incident,note:''}),/обстоятельства/)
  enqueueMark('loss',route,incident)
  const delivery={id:'d',step:'deliver',shipment_ids:['b'],recipient:'Стойка'}
  assert.throws(()=>enqueueMark('loss',route,delivery),/остановлена/)
  assert.throws(()=>enqueueMark('loss',route,incident),/остановлена/)
  const [pickup,drop]=localPoints(route,pendingMarks('loss'))
  assert.equal(drop.shipments[1].incident,'lost')
  assert.equal(drop.shipments[1].state,'courier')
  assert.equal(route.points[1].shipments[1].incident,undefined)
  assert.ok(pickup.actions.includes('collect'))
  assert.ok(drop.actions.includes('deliver'))
  enqueueMark('loss',route,{...delivery,shipment_ids:['a']})
  assert.equal(pendingMarks('loss').length,4)
})

test('expired plan or full storage cannot create a false pending mark',()=>{
  const route=plan()
  assert.throws(()=>enqueueMark('full',{...route,synced_at:Date.now()-lifetime},depart),/обновите маршрут/)
  const set=storage.setItem
  storage.setItem=()=>{throw new Error('quota')}
  try {assert.throws(()=>enqueueMark('full',route,depart),/сохранить отметку/)}
  finally {storage.setItem=set}
  assert.deepEqual(pendingMarks('full'),[])
})

test('after lost response only missing events are sent in sequence with their original keys',async()=>{
  const route=plan()
  const a=enqueueMark('retry',route,depart)
  const b=enqueueMark('retry',route,{...depart,step:'arrive'})
  const attempted=[]
  const api=async(action,query,opts)=>{
    if (action==='courier-receipt') {
      assert.match(query.digest,/^[0-9a-f]{64}$/)
      return {state:attempted.includes(query.key)?'received':'missing'}
    }
    assert.equal(action,'courier-action')
    attempted.push(opts.requestId)
    if (opts.requestId===a.requestId) throw new Error('lost response')
    return {review:true}
  }
  assert.ok((await sendPending('retry','test',api)).problem)
  assert.equal(pendingMarks('retry').length,2)
  assert.deepEqual(await sendPending('retry','test',api),{received:1,reviews:1,problem:''})
  assert.deepEqual(attempted,[a.requestId,b.requestId])
  assert.deepEqual(pendingMarks('retry'),[])
})
