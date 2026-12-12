import assert from 'node:assert/strict'
import { readTriangles } from '../src/scan.worker.js'

const samples={
  stl:'solid a\nfacet normal 0 0 1\nouter loop\nvertex 1 2 3\nvertex 3 2 3\nvertex 1 5 3\nendloop\nendfacet\nendsolid a\n',
  obj:'v 1 2 3\nv 3 2 3\nv 1 5 3\nf 1 2 3\n',
  ply:'ply\nformat ascii 1.0\nelement vertex 3\nproperty float x\nproperty float y\nproperty float z\nelement face 1\nproperty list uchar int vertex_indices\nend_header\n1 2 3\n3 2 3\n1 5 3\n3 0 1 2\n',
}
const expected=[1,2,3,3,2,3,1,5,3]
for(const [format,model] of Object.entries(samples)) {
  const mesh=readTriangles(format,new TextEncoder().encode(model).buffer)
  assert.deepEqual([...mesh],expected)
}
assert.throws(()=>readTriangles('obj',new ArrayBuffer(0)))
console.log('OK · STL/OBJ/PLY preserve position, axes and relative scale')
