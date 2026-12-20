import { test } from 'node:test'
import assert from 'node:assert/strict'
import { orderStage, orderTimeline, cardStages, orderTone } from '../src/order-stage.js'

test('timeline shows actual dates, optional steps, rework and cancellation',()=>{
  const path=(...keys)=>orderTimeline({status:keys.at(-1),created_at:'start',
    history:keys.map((status,i)=>({status,created_at:'event '+i}))})
  const simple=path('new','accepted')
  assert.equal(simple.length,10)
  assert.equal(simple[0].created_at,'start')
  assert.equal(simple[1].state,'skipped')
  assert.equal(simple[1].created_at,undefined)
  assert.equal(simple[2].state,'current')
  assert.equal(simple[2].created_at,'event 1')
  assert.equal(simple.at(-1).state,'future')
  const returned=path('accepted','production','quality','production')
  assert.deepEqual(returned.filter(x=>x.status==='quality').map(x=>x.state),['past','future'])
  assert.deepEqual(returned.filter(x=>x.state==='current').map(x=>x.status),['production'])
  const canceled=path('accepted','canceled')
  assert.equal(canceled.at(-1).status,'canceled')
  assert.ok(canceled.every(x=>x.state!=='future'))
})

const assigned={state:'assigned',step:'CAD',assignee:'Техник'}
const accepted={status:'accepted',source:'digital',handover_mode:'self',team:[assigned]}
const hint=row=>orderStage(row,true)?.text

test('accepted orders wait for the missing scan for both office roles',()=>{
  for (const office_action of ['source',null]) {
    assert.equal(hint({...accepted,scan_state:'missing',office_action}),'Ждём скан')
    assert.equal(hint({...accepted,scan_state:'replace',office_action}),'Нужна замена скана')
  }
  assert.equal(hint({...accepted,scan_state:'review',office_action:'scan'}),'Нужна проверка скана')
  assert.equal(hint({...accepted,source:'physical',sample_states:['pickup']}),'Ждём слепок')
  assert.equal(hint({...accepted,source:'physical',office_action:'review'}),'Проверка слепка')
})

test('only an actual running task can be in progress',()=>{
  const active={...assigned,state:'started'}
  assert.equal(hint(accepted),'Назначено · CAD')
  assert.equal(hint({...accepted,team:[assigned,{...active,step:'Фрезеровка'}]}),'В работе · Фрезеровка')
  assert.equal(hint({...accepted,team:[{...active,state:'paused'}]}),'В работе · CAD')
  assert.equal(hint({...accepted,team:[{...assigned,supply_gaps:[{}]}]}),'Назначено · CAD')
  assert.equal(hint({...accepted,team:[{...assigned,state:'done'},{...assigned,prior_open:true}]}),undefined)
  assert.equal(hint({...accepted,team:[active],production_paused_at:'2026-12-15'}),'В работе · CAD')
  assert.equal(hint({...accepted,status:'canceled',team:[active]}),undefined)
})

test('inspection and handoff remain visible even if another piece is blocked',()=>{
  const order={...accepted,status:'production',scan_state:'missing'}
  assert.equal(hint({...order,office_action:'check'}),'Контроль качества')
  assert.equal(hint({...order,office_action:'delivery',office_ready:{partial:true,teeth:'21'}}),'К выдаче · зуб 21')
  assert.equal(hint({...order,office_action:'handoff',office_ready:{partial:true,count:2}}),'К выдаче · позиций 2')
  assert.equal(hint({status:'ready',office_action:'delivery'}),'К выдаче')
  assert.equal(hint({status:'ready'}),undefined)
})

test('clinic gets no private workflow state',()=>{
  const order={...accepted,office_action:'help',team:[{...assigned,state:'started'}]}
  assert.equal(orderStage(order,false),null)
  assert.deepEqual(orderStage({...order,scan_state:'review'},false),{tone:'progress',text:'Скан на проверке',link:'files'})
  assert.equal(orderStage({...order,reply_requested:true},false).text,'Лаборатория ждёт ответ')
  assert.equal(orderStage({...order,waiting_since:'2026-12-15'},true).link,'order')
})

test('card follows newest-first events, skips and revisits without extra chevrons',()=>{
  const rows=cardStages({status:'production',created_at:'start',history:[
    {status:'production',created_at:'later'},{status:'quality'},{status:'production'},{status:'accepted'}]})
  assert.equal(rows.length,10)
  assert.equal(rows[1].state,'skipped')
  assert.equal(rows[4].state,'current')
  assert.equal(rows[4].created_at,'later')
  assert.equal(rows[5].state,'future')
  assert.equal(rows.filter(row=>row.state==='current').length,1)
  assert.ok(cardStages({status:'canceled',history:[{status:'accepted'}]}).every(row=>row.state!=='future'))
  assert.equal(orderTone({...accepted,scan_state:'missing'}),'active')
  assert.equal(orderTone({...accepted,production_paused_at:'now'}),'active')
  assert.equal(orderTone({status:'ready'}),'ready')
  assert.equal(orderTone({status:'canceled'}),'cancel')
})
