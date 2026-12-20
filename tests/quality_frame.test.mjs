import { test } from 'node:test'
import assert from 'node:assert/strict'
import { checkAxis, identity, rigid, toScene } from '../src/quality-frame.js'
import { readTriangles } from '../src/scan.worker.js'

// Two independent exports of one triangle. The output was rotated +90° around
// X with a nonzero pivot. The original scan has a different coordinate origin.
const z=[1,0,0,0, 0,0,1,0, 0,-1,0,0, 5,7,9,1]
const t=[1,0,0,0, 0,1,0,0, 0,0,1,0, 2,-3,4,1]
function vertices(points,transform) {
  const data=new ArrayBuffer(134)
  const view=new DataView(data)
  view.setUint32(80,1,true)
  points.forEach((value,i)=>view.setFloat32(96+i*4,value,true))
  return Array.from(readTriangles('stl',data,transform))
}

test('put each manufactured part back into the scan scene including the rotation pivot',()=>{
  const output=toScene('restoration',z)
  const scan=toScene('upper',t)
  const expected=[1,2,3, 5,0,4, 1,2,2]
  assert.deepEqual(vertices([6,4,11, 10,3,9, 6,5,11],output),expected)
  assert.deepEqual(vertices([-1,5,-1, 3,3,0, -1,5,-2],scan),expected)
  assert.deepEqual(vertices(expected,toScene('restoration',identity)),expected)
  assert.deepEqual(toScene('lower',t),t)
  checkAxis(output,[0,0,1],scan,[0,1,0])
  assert.throws(()=>checkAxis(output,[0,0,1],scan,[0,-1,0]))
  assert.throws(()=>checkAxis(output,[0,0,1],scan,[0,0,0]))
})

test('reject reflection, shear, scale, perspective and incomplete data',()=>{
  const scan=identity.map((value,i)=>[0,5,10].includes(i)?1.000012:value)
  assert.deepEqual(toScene('upper',scan),scan)
  for (const [index,n] of [[0,-1],[1,.0005],[10,1.001],[7,.0001],[15,0],[12,NaN],[13,Infinity]]) {
    const invalid=identity.slice()
    invalid[index]=n
    assert.throws(()=>rigid(invalid))
  }
  assert.throws(()=>rigid(identity.slice(0,15)))
})
