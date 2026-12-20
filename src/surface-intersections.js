import { BufferAttribute, BufferGeometry, Matrix4, Vector3 } from 'three'
import { MeshBVH } from 'three-mesh-bvh'

export function surfaceIntersections(restoration,reference) {
  const tree=positions=>{
    const geometry=new BufferGeometry()
    geometry.setAttribute('position',new BufferAttribute(positions,3))
    return new MeshBVH(geometry,{indirect:true})
  }
  const crown=tree(restoration)
  const scan=tree(reference)
  const hits=new Uint8Array(restoration.length/9)
  const normal=new Vector3()
  let count=0
  crown.bvhcast(scan,new Matrix4(),{
    intersectsTriangles(crownFace,scanFace,index) {
      const face=crown.resolveTriangleIndex(index)
      if (!hits[face]&&crownFace.getNormal(normal).lengthSq()&&scanFace.getNormal(normal).lengthSq()&&
        crownFace.intersectsTriangle(scanFace)) {
        hits[face]=1
        count++
      }
      return false
    },
  })
  return {hits,count}
}
