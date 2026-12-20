// DentalCAD XML is row-vector, row-major. The same array works as a
// column-major transform for column vectors (as used in scan.worker).
export const FRAME='dentalcad-scene-v2'
export const identity=[1,0,0,0,0,1,0,0,0,0,1,0,0,0,0,1]

export function rigid(m) {
  const [a,b,c,,d,e,f,,g,h,k]=m
  const det=a*(e*k-f*h)-d*(b*k-c*h)+g*(b*f-c*e)
  // Composed single-precision transforms in scan exports can differ from
  // orthonormal by several 1e-5. Reject distortions, do not round the data.
  if (m.length!==16||!m.every(n=>Number.isFinite(n)&&Math.abs(n)<100000)||
      [3,7,11,15].some(i=>Math.abs(m[i]-identity[i])>1e-8)||
      [det-1,a*a+b*b+c*c-1,d*d+e*e+f*f-1,g*g+h*h+k*k-1,
        a*d+b*e+c*f,d*g+e*h+f*k,a*g+b*h+c*k].some(n=>Math.abs(n)>5e-5))
    throw new Error('В комплекте есть неподдерживаемая матрица совмещения. Проверьте экспорт в DentalCAD.')
  return m
}

// For each output file undo its own export rotation *and its pivot*.
// Scans, in contrast, arrive in scan coordinates and go forward into the scene.
export function toScene(role,source) {
  rigid(source)
  if (role!=='restoration') return source
  const [a,b,c,,d,e,f,,g,h,k,,x,y,z]=source
  const det=a*(e*k-f*h)-d*(b*k-c*h)+g*(b*f-c*e)
  const inv=[e*k-f*h,c*h-b*k,b*f-c*e,0,f*g-d*k,a*k-c*g,c*d-a*f,0,
    d*h-e*g,b*g-a*h,a*e-b*d,0].map(n=>n/det)
  for (let i=0;i<3;i++) inv.push(-(x*inv[i]+y*inv[i+4]+z*inv[i+8]))
  return rigid([...inv,1])
}

function direction(m,v) {
  const u=[0,1,2].map(i=>m[i]*v[0]+m[i+4]*v[1]+m[i+8]*v[2])
  const length=Math.hypot(...u)
  if (!Number.isFinite(length)||length<1e-8) throw new Error('В экспорте отсутствует направление оси.')
  return u.map(n=>n/length)
}

export function checkAxis(output,axis,scan,scanAxis) {
  const a=direction(output,axis), b=direction(scan,scanAxis)
  if (Math.hypot(...a.map((n,i)=>n-b[i]))>5e-5)
    throw new Error('Оси реставрации и скана в экспорте не согласованы. Сверьте проект в DentalCAD.')
}
