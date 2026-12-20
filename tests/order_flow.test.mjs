import { test } from 'node:test'
import assert from 'node:assert/strict'
import { orderFlow } from '../src/order-flow.js'

const flow=change=>orderFlow({status:'accepted',source:'digital',handover_mode:'self',scan_state:'verified',items:[],...change})
const key=change=>flow(change).key

test('a pending scan is distinct from a new order and a confirmed file',()=>{
  assert.equal(key({status:'new',scan_state:'missing'}),'intake')
  assert.equal(key({status:'waiting',scan_state:'missing',clarification_pending:true}),'intake')
  for(const scan_state of ['missing','review','replace']) assert.equal(key({scan_state}),'input')
  assert.equal(key({}),'work')
  assert.equal(key({source:'physical',team_progress:{t:{samples_ready:false}}}),'input')
  assert.equal(key({source:'none'}),'work')
  assert.equal(flow({production_paused_at:'now'}).label,'Принят')
  assert.equal(key({handover_mode:null,scan_state:'missing'}),'work')
})

test('multi-item jobs, repeated controls, pickup, delivery and cancellation',()=>{
  const ready={production_state:'ready'},finished={production_state:'finished'},active={production_state:'active'}
  assert.equal(key({items:[ready,active],scan_state:'missing'}),'work')
  assert.equal(key({items:[finished,ready]}),'quality')
  assert.equal(key({status:'production',items:[active]}),'work')
  assert.equal(key({items:[ready]}),'issue')
  assert.equal(flow({items:[{production_state:'delivered'},active]}).label,'Выдан частично')
  for (const status of ['ready','transferred','delivered','closed']) assert.equal(key({status}),'issue')
  assert.equal(key({status:'canceled'}),'canceled')
})
