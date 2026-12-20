import { STLLoader } from 'three/addons/loaders/STLLoader.js'
import { PLYLoader } from 'three/addons/loaders/PLYLoader.js'
import { OBJLoader } from 'three/addons/loaders/OBJLoader.js'

// Parse only geometry, in a disposable worker. Source coordinates stay unchanged.
export function readTriangles(format,buffer,matrix) {
  const surfaces=[]
  if (format==='obj') {
    const model=new OBJLoader().parse(new TextDecoder().decode(buffer))
    model.traverse(part=>{if(part.isMesh) surfaces.push(part.geometry)})
  } else if (format==='stl') surfaces.push(new STLLoader().parse(buffer))
  else if (format==='ply') surfaces.push(new PLYLoader().parse(buffer))
  else throw new Error('Unsupported file')
  const count=surfaces.reduce((n,g)=>n+(g.index||g.attributes.position).count,0)
  // A 100 MiB binary STL can contain 2,097,150 triangles. Keep a bound
  // on the expanded geometry for compact indexed and textual formats.
  const limit=format==='stl'?6300000:1500000
  if (!count||count%3!==0||count>limit) throw new Error('Unexpected mesh size')
  const positions=new Float32Array(count*3)
  let offset=0
  for (const g of surfaces) {
    const attr=g.attributes.position
    for (let i=0;i<(g.index||attr).count;i++) {
      const j=g.index?g.index.getX(i):i
      positions[offset++]=attr.getX(j)
      positions[offset++]=attr.getY(j)
      positions[offset++]=attr.getZ(j)
    }
  }
  if (matrix) {
    for (let i=0;i<positions.length;i+=3) {
      const [x,y,z]=[positions[i],positions[i+1],positions[i+2]]
      positions[i]=matrix[0]*x+matrix[4]*y+matrix[8]*z+matrix[12]
      positions[i+1]=matrix[1]*x+matrix[5]*y+matrix[9]*z+matrix[13]
      positions[i+2]=matrix[2]*x+matrix[6]*y+matrix[10]*z+matrix[14]
    }
  }
  if (!positions.every(Number.isFinite)) throw new Error('Invalid coordinate')
  return positions
}

if (typeof self!=='undefined') self.onmessage=({data})=>{
  try {
    const positions=readTriangles(data.format,data.buffer,data.matrix)
    self.postMessage({positions},[positions.buffer])
  } catch {
    self.postMessage({error:'Не удалось разобрать поверхность. Используйте оригинал в CAD.'})
  }
}
