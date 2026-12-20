import assert from 'node:assert/strict'
import { test } from 'node:test'
import { clearanceDistances } from '../src/clearance.worker.js'

const triangle=(x,z)=>[x,0,z,x+1,0,z,x,1,z]

test('distances use triangle interiors, edges and capped range',()=>{
  const jaw=new Float32Array(Array.from({length:31},(_,i)=>triangle(i*4,0)).flat())
  const restoration=new Float32Array([0.3,0.2,0.25,1.3,0,0.4,8.4,0.2,4,120,0,0,80,0,0.75,40.5,0.5,-0.5])
  const result=clearanceDistances(restoration,jaw)
  const expected=[0.25,0.5,2,0,0.75,0.5]
  assert.equal(result.length,expected.length)
  expected.forEach((value,i)=>assert.ok(Math.abs(value-result[i])<1e-6,[i,value,result[i]]))
})

test('collapsed triangles remain measurable',()=>{
  const jaw=new Float32Array([0,0,0,1,1,0,2,2,0,5,0,0,5,0,0,5,0,0])
  const restoration=new Float32Array([1,1,1,5,0,0.2,0,0,0])
  const result=clearanceDistances(restoration,jaw)
  assert.ok(Math.abs(result[1]-0.2)<1e-6)
  assert.equal(result[0],1)
  assert.equal(result[2],0)
})
