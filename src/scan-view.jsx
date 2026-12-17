import { useEffect, useRef, useState } from 'react'
import { Box3, BufferAttribute, BufferGeometry, Color, DirectionalLight, DoubleSide, HemisphereLight, Mesh,
  MeshStandardMaterial, OrthographicCamera, Plane, Scene, Vector3, WebGLRenderer } from 'three'
import { OrbitControls } from 'three/addons/controls/OrbitControls.js'
import { Button } from '@/components/ui/button'
import { DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Choice, Loading, Problem } from './ui'
import { cadDownloadUrl } from './api'
import { MAX_SCAN_BYTES } from './scan-limits'

const name=row=>row.title+'.'+row.format+(row.officeDraft?' · черновик':' · версия '+row.version)
const views=[['front','Спереди'],['top','Сверху'],['side','Сбоку']]
const colors=['#d7e5ff','#f5bd8d']

async function readFile(row,signal) {
  const response=await fetch(cadDownloadUrl(row),
    {signal,cache:'no-store',credentials:'same-origin',redirect:'error'})
  if (!response.ok) throw new Error(row.officeDraft&&response.status===404?
    'Скан больше не доступен в черновике. Возможно, файл убрали или наряд уже зарегистрирован.':
    'Версия недоступна. Проверьте подключение и права на файл.')
  const tooLarge='Файл больше 100 МБ. Откройте скачанный оригинал в CAD.'
  if (Number(response.headers.get('Content-Length'))>MAX_SCAN_BYTES) throw new Error(tooLarge)
  let buffer
  try { buffer=await response.arrayBuffer() }
  catch (error) {
    signal.throwIfAborted()
    throw new Error('Скан загрузился не полностью. Проверьте подключение и повторите.',{cause:error})
  }
  if (buffer.byteLength>MAX_SCAN_BYTES) throw new Error(tooLarge)
  const digest=await crypto.subtle.digest('SHA-256',buffer)
  // The hash confirms the bytes even if an open card still has old size metadata.
  if (!buffer.byteLength||Array.from(new Uint8Array(digest),n=>n.toString(16).padStart(2,'0')).join('')!==row.sha256) {
    if (buffer.byteLength!==Number(row.bytes)) throw new Error('Полученный скан неполный или повреждён. Повторите загрузку или прикрепите оригинал заново.')
    throw new Error('Файл не совпадает с сохранённой версией. Обновите список.')
  }
  signal.throwIfAborted()
  return new Promise((resolve,reject)=>{
    const worker=new Worker(new URL('./scan.worker.js',import.meta.url),{type:'module'})
    const stop=()=>{
      clearTimeout(timer)
      worker.terminate()
      signal.removeEventListener('abort',cancel)
    }
    function cancel() {stop();reject(new Error('Чтение прервано.'))}
    const timer=setTimeout(()=>{stop();reject(new Error('Не удалось подготовить модель за 15 секунд.'))},15000)
    signal.addEventListener('abort',cancel)
    worker.onmessage=({data})=>{stop();data.error?reject(new Error(data.error)):resolve(data.positions)}
    worker.onerror=()=>{stop();reject(new Error('Ошибка разбора модели.'))}
    worker.postMessage({format:row.format,buffer},[buffer])
  })
}

function bounds(parts) {
  const box=new Box3()
  for (const part of parts) box.union(new Box3().setFromArray(part))
  const radius=box.getSize(new Vector3()).length()/2
  if (!(radius>0&&Number.isFinite(radius))) throw new Error('Не удалось определить габариты модели.')
  return {box,center:box.getCenter(new Vector3()),radius}
}

function drawStatic(canvas,parts,{center,radius},axis,alpha) {
  const ctx=canvas.getContext('2d')
  const [x,y,z]=axis==='top'?[0,2,1]:axis==='side'?[2,1,0]:[0,1,2]
  const origin=center.toArray()
  const scale=225/radius
  const triangles=[]
  ctx.clearRect(0,0,canvas.width,canvas.height)
  parts.forEach((p,index)=>{
    const stride=Math.max(1,Math.ceil(p.length/9/25000))*9
    for (let i=0;i<p.length;i+=stride) triangles.push({p,i,index,depth:p[i+z]+p[i+3+z]+p[i+6+z]})
  })
  triangles.sort((a,b)=>a.depth-b.depth)
  for (const {p,i,index} of triangles) {
    ctx.fillStyle=colors[index]
    ctx.globalAlpha=index===0?alpha:1
    ctx.strokeStyle='#61758e'
    ctx.lineWidth=0.4
    ctx.beginPath()
    for (let j=i;j<i+9;j+=3) ctx.lineTo(420+(p[j+x]-origin[x])*scale,250-(p[j+y]-origin[y])*scale)
    ctx.closePath()
    ctx.fill()
    ctx.stroke()
  }
}

function createScene(canvas,parts,{center,radius},fallback) {
  const renderer=new WebGLRenderer({canvas,antialias:true})
  const scene=new Scene()
  scene.background=new Color('#edf1f7')
  renderer.localClippingEnabled=true
  renderer.setPixelRatio(Math.min(window.devicePixelRatio,2))
  const camera=new OrthographicCamera(-1,1,1,-1,radius/100,radius*16)
  const controls=new OrbitControls(camera,canvas)
  controls.minZoom=.25
  controls.maxZoom=24
  const render=()=>renderer.render(scene,camera)
  const fit=axis=>{
    const dir=axis==='side'?[1,0,0]:axis==='top'?[0,1,0]:[0,0,1]
    camera.up.set(0,axis==='top'?0:1,axis==='top'?-1:0)
    camera.position.copy(center).addScaledVector(new Vector3(...dir),radius*4)
    camera.zoom=1
    camera.updateProjectionMatrix()
    controls.target.copy(center)
    controls.update()
    render()
  }
  const lamp=new DirectionalLight('#ffffff',2.4)
  lamp.position.set(1,2,3)
  scene.add(lamp,new HemisphereLight('#ffffff','#7789aa',2.2))
  const clip=new Plane(new Vector3(-1,0,0),center.x+radius)
  const layers=parts.map((array,index)=>{
    const geometry=new BufferGeometry()
    geometry.setAttribute('position',new BufferAttribute(array,3))
    geometry.computeVertexNormals()
    const material=new MeshStandardMaterial({color:colors[index],side:DoubleSide,roughness:.72,clippingPlanes:[clip]})
    const mesh=new Mesh(geometry,material)
    scene.add(mesh)
    return mesh
  })
  const resize=new ResizeObserver(()=>{
    const w=canvas.clientWidth,h=canvas.clientHeight
    if (!w||!h) return
    const ratio=w/h,r=radius*1.08
    camera.right=r*Math.max(1,ratio)
    camera.left=-camera.right
    camera.top=r*Math.max(1,1/ratio)
    camera.bottom=-camera.top
    camera.updateProjectionMatrix()
    renderer.setSize(w,h,false)
    render()
  })
  resize.observe(canvas)
  controls.addEventListener('change',render)
  canvas.addEventListener('webglcontextlost',fallback)
  return {
    fit,
    set(alpha,slice) {
      layers[0].material.transparent=alpha<1
      layers[0].material.opacity=alpha
      layers[0].material.depthWrite=alpha===1
      layers[0].visible=alpha>0
      clip.constant=center.x+radius*slice
      render()
    },
    close() {
      resize.disconnect()
      controls.dispose()
      canvas.removeEventListener('webglcontextlost',fallback)
      for (const layer of layers) {layer.geometry.dispose();layer.material.dispose()}
      renderer.dispose()
    },
  }
}

function Surface({parts}) {
  const canvas=useRef(null)
  const scene=useRef(null)
  const [fallback,setFallback]=useState(false)
  const [axis,setAxis]=useState('front')
  const [alpha,setAlpha]=useState(1)
  const [slice,setSlice]=useState(1)
  useEffect(()=>{
    if (fallback) return
    try {scene.current=createScene(canvas.current,parts,bounds(parts),()=>setFallback(true))}
    catch {setFallback(true)}
    return ()=>{scene.current?.close();scene.current=null}
  },[parts,fallback])
  useEffect(()=>{scene.current?.fit(axis)},[axis,parts])
  useEffect(()=>{
    if (fallback) drawStatic(canvas.current,parts,bounds(parts),axis,alpha)
    else scene.current?.set(alpha,slice)
  },[parts,alpha,slice,axis,fallback])
  return <>
    <canvas ref={canvas} key={String(fallback)} width="840" height="500" aria-label="Поверхность выбранной версии"
      className={'w-full rounded-lg bg-[#edf1f7] '+(fallback?'h-auto':'h-[min(48svh,500px)] touch-none')} />
    <p className="text-sm text-muted-foreground" role="status">{fallback?'Упрощённая статическая проекция. Вращение недоступно.':
      'Поверните модель мышью или пальцем. Колесо меняет масштаб.'}</p>
    <div className="flex flex-wrap gap-2">{views.map(([key,label])=>
      <Button key={key} size="sm" variant="outline" type="button" onClick={()=>{setAxis(key);scene.current?.fit(key)}}>{label}</Button>)}</div>
    <div className="grid gap-3 text-sm sm:grid-cols-2">
      <label>Видимость первой модели · {Math.round(alpha*100)}%
        <input className="block w-full" type="range" min="0" max="1" step=".01" value={alpha} onChange={e=>setAlpha(+e.target.value)} />
      </label>
      {!fallback&&<label>Сечение по оси X
        <input className="block w-full" type="range" min="-1" max="1" step=".01" value={slice} onChange={e=>setSlice(+e.target.value)} />
      </label>}
    </div>
  </>
}

function LoadSurface({first,second}) {
  const [parts,setParts]=useState(null)
  const [error,setError]=useState('')
  const [attempt,setAttempt]=useState(0)
  useEffect(()=>{
    const cancel=new AbortController()
    async function load() {
      const loaded=[]
      for (const row of [first,second].filter(Boolean)) loaded.push(await readFile(row,cancel.signal))
      bounds(loaded)
      if (!cancel.signal.aborted) setParts(loaded)
    }
    load().catch(e=>{if (!cancel.signal.aborted) setError(e.message||'Ошибка загрузки')})
    return ()=>cancel.abort()
  // Progress from the next upload can render the form many times per second.
  // Remount for a different file or pair, never restart an unchanged download.
  },[attempt])
  if (error) return <><Problem>{error}</Problem><Button variant="outline" onClick={()=>{setError('');setAttempt(attempt+1)}}>Повторить</Button></>
  return parts?<Surface parts={parts} />:<Loading />
}

export function ScanView({first,files,onSelect}) {
  const [overlay,setOverlay]=useState('none')
  const index=files.findIndex(f=>f.version_id===first.version_id)
  function move(delta) {
    setOverlay('none')
    onSelect(files[index+delta].version_id)
  }
  const others=files.filter(f=>f.version_id!==first.version_id)
  const second=others.find(f=>f.version_id===overlay)
  return <DialogContent className="max-h-[94svh] overflow-y-auto sm:max-w-[920px]">
    <DialogHeader>
      <DialogTitle className="break-all pr-6">{name(first)}</DialogTitle>
      <DialogDescription>Исходные координаты без совмещения и пересчёта единиц. Проверьте ориентацию и масштаб в CAD.</DialogDescription>
    </DialogHeader>
    {onSelect&&files.length>1&&<div className="flex flex-wrap items-center justify-between gap-2 text-sm">
      <Button type="button" size="sm" variant="outline" className="max-lg:min-h-11" disabled={!index} onClick={()=>move(-1)}>Назад</Button>
      <span aria-live="polite">{index+1} из {files.length}</span>
      <Button type="button" size="sm" variant="outline" className="max-lg:min-h-11" disabled={index===files.length-1} onClick={()=>move(1)}>Далее</Button>
    </div>}
    {others.length>0&&<Choice label="Вторая модель" value={overlay} onValueChange={setOverlay}
      options={[[ 'none','Без наложения' ],...others.map(row=>[row.version_id,name(row)])]} />}
    <LoadSurface key={[first,second].filter(Boolean).map(row=>cadDownloadUrl(row)+':'+row.sha256).join('|')} first={first} second={second} />
    <Button asChild size="sm" variant="outline"><a href={cadDownloadUrl(first)}>Скачать оригинал</a></Button>
  </DialogContent>
}
