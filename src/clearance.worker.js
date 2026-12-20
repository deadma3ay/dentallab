import { Line3, Triangle, Vector3 } from 'three'
import { surfaceIntersections } from './surface-intersections.js'

export const MAX_CLEARANCE=2

function chamber(positions) {
  const order=new Uint32Array(positions.length/9)
  for (let i=0;i<order.length;i++) order[i]=i

  function build(start,end,depth) {
    const min=[Infinity,Infinity,Infinity], max=[-Infinity,-Infinity,-Infinity]
    const first=[Infinity,Infinity,Infinity], last=[-Infinity,-Infinity,-Infinity]
    for (let i=start;i<end;i++) {
      const row=order[i]*9
      for (let axis=0;axis<3;axis++) {
        const a=positions[row+axis], b=positions[row+axis+3], c=positions[row+axis+6]
        min[axis]=Math.min(min[axis],a,b,c)
        max[axis]=Math.max(max[axis],a,b,c)
        const center=(a+b+c)/3
        first[axis]=Math.min(first[axis],center)
        last[axis]=Math.max(last[axis],center)
      }
    }
    const bounds={min,max}
    if (end-start<=12||depth>=26) return {...bounds,start,end}
    const span=last.map((value,axis)=>value-first[axis])
    const axis=span.indexOf(Math.max(...span))
    if (span[axis]===0) return {...bounds,start,end}
    const split=(first[axis]+last[axis])*1.5
    let low=start, high=end-1
    while (low<=high) {
      const row=order[low]*9+axis
      if (positions[row]+positions[row+3]+positions[row+6]<split) low++
      else {
        const index=order[low]
        order[low]=order[high]
        order[high--]=index
      }
    }
    if (low===start||low===end) return {...bounds,start,end}
    return {...bounds,left:build(start,low,depth+1),right:build(low,end,depth+1)}
  }
  return {order,root:build(0,order.length,0)}
}

function boundsDistance(node,point) {
  const dx=Math.max(node.min[0]-point.x,point.x-node.max[0],0)
  const dy=Math.max(node.min[1]-point.y,point.y-node.max[1],0)
  const dz=Math.max(node.min[2]-point.z,point.z-node.max[2],0)
  return dx*dx+dy*dy+dz*dz
}

export function clearanceDistances(restoration,opposing) {
  if (!restoration.length||restoration.length%9||!opposing.length||opposing.length%9)
    throw new Error('В выбранном слое отсутствует поверхность.')
  const {root,order}=chamber(opposing)
  const triangle=new Triangle()
  const edge=new Line3(), normal=new Vector3()
  const nearest=new Vector3(), point=new Vector3()
  const distances=new Float32Array(restoration.length/3)
  let best
  function visit(node,bounds) {
    if (bounds>=best) return
    if (node.left) {
      const left=boundsDistance(node.left,point), right=boundsDistance(node.right,point)
      if (left<=right) {visit(node.left,left);visit(node.right,right)}
      else {visit(node.right,right);visit(node.left,left)}
      return
    }
    for (let i=node.start;i<node.end;i++) {
      const row=order[i]*9
      triangle.a.fromArray(opposing,row)
      triangle.b.fromArray(opposing,row+3)
      triangle.c.fromArray(opposing,row+6)
      if (triangle.getNormal(normal).lengthSq()) {
        triangle.closestPointToPoint(point,nearest)
        best=Math.min(best,point.distanceToSquared(nearest))
      } else {
        const vertices=[triangle.a,triangle.b,triangle.c]
        for (let j=0;j<3;j++) {
          const start=vertices[j], end=vertices[(j+1)%3]
          if (start.equals(end)) best=Math.min(best,point.distanceToSquared(start))
          else {
            edge.set(start,end).closestPointToPoint(point,true,nearest)
            best=Math.min(best,point.distanceToSquared(nearest))
          }
        }
      }
    }
  }
  for (let i=0;i<distances.length;i++) {
    point.fromArray(restoration,i*3)
    best=MAX_CLEARANCE*MAX_CLEARANCE
    visit(root,boundsDistance(root,point))
    distances[i]=Math.sqrt(best)
  }
  return distances
}

if (typeof self!=='undefined') self.onmessage=({data})=>{
  try {
    if (data.mode==='intersections') {
      const {hits,count}=surfaceIntersections(data.restoration,data.opposing)
      self.postMessage({hits,count},[hits.buffer])
    } else {
      const distances=clearanceDistances(data.restoration,data.opposing)
      self.postMessage({distances},[distances.buffer])
    }
  } catch {
    self.postMessage({error:'Не удалось построить карту для выбранных поверхностей.'})
  }
}
