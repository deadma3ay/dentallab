import { useEffect, useMemo, useRef, useState } from 'react'
import { Crosshair, Focus, Layers3, Minus, Plus, Ruler, ScanLine, SlidersHorizontal, ClipboardCheck,
  RotateCcw, Mouse, Box, Scan } from 'lucide-react'
import { Box3, BufferAttribute, BufferGeometry, Color, DirectionalLight, DoubleSide, HemisphereLight, Mesh,
  Line, LineBasicMaterial, MeshStandardMaterial, OrthographicCamera, Plane, Points, PointsMaterial, Raycaster, Scene, Vector2, Vector3, WebGLRenderer } from 'three'
import { clearanceColor, ClearancePanel } from './clearance-panel'
import { TrackballControls } from 'three/addons/controls/TrackballControls.js'
import { Button } from '@/components/ui/button'
import { DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Choice, Loading, Problem } from './ui'
import { cadDownloadUrl } from './api'
import { MAX_SCAN_BYTES } from './scan-limits'
import { modelLabels } from './quality-project'

const name=row=>row.title+'.'+row.format+(row.officeDraft?' · черновик':' · версия '+row.version)
const views=[['front','Спереди'],['top','Сверху'],['bottom','Снизу'],['side','Сбоку']]
const colors=['#d7e5ff','#f5bd8d']

async function readFile(row,signal) {
  const tooLarge='Файл больше 100 МБ.'
  let buffer
  if (row.file) {
    if (row.file.size>MAX_SCAN_BYTES) throw new Error(tooLarge)
    buffer=await row.file.arrayBuffer()
  } else {
    const response=await fetch(cadDownloadUrl(row),
      {signal,cache:'no-store',credentials:'same-origin',redirect:'error'})
    if (!response.ok) throw new Error(row.officeDraft&&response.status===404?
      'Скан больше не доступен в черновике. Возможно, файл убрали или наряд уже зарегистрирован.':
      'Версия недоступна. Проверьте подключение и права на файл.')
    if (Number(response.headers.get('Content-Length'))>MAX_SCAN_BYTES) throw new Error(tooLarge)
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
    worker.postMessage({format:row.format,buffer,matrix:row.layer?.matrix},[buffer])
  })
}

function bounds(parts) {
  const box=new Box3()
  for (const part of parts) box.union(new Box3().setFromArray(part))
  const radius=box.getSize(new Vector3()).length()/2
  if (!(radius>0&&Number.isFinite(radius))) throw new Error('Не удалось определить габариты модели.')
  return {box,center:box.getCenter(new Vector3()),radius}
}

function drawStatic(canvas,parts,{center,radius},axis,opacity,palette,dental) {
  const ctx=canvas.getContext('2d')
  const vertical=axis==='top'||axis==='bottom'
  const direction=axis==='bottom'?-1:1
  const [x,y,z]=dental?(vertical?[0,1,2]:axis==='side'?[1,2,0]:[0,2,1]):
    (vertical?[0,2,1]:axis==='side'?[2,1,0]:[0,1,2])
  const origin=center.toArray()
  const scale=225/radius
  const triangles=[]
  ctx.clearRect(0,0,canvas.width,canvas.height)
  parts.forEach((p,index)=>{
    if (!opacity[index]) return
    const stride=Math.max(1,Math.ceil(p.length/9/25000))*9
    for (let i=0;i<p.length;i+=stride) triangles.push({p,i,index,depth:p[i+z]+p[i+3+z]+p[i+6+z]})
  })
  triangles.sort((a,b)=>direction*(a.depth-b.depth))
  for (const {p,i,index} of triangles) {
    ctx.fillStyle=palette[index]
    ctx.globalAlpha=opacity[index]
    ctx.strokeStyle='#61758e'
    ctx.lineWidth=0.4
    ctx.beginPath()
    for (let j=i;j<i+9;j+=3) ctx.lineTo(420+(p[j+x]-origin[x])*scale,250-direction*(p[j+y]-origin[y])*scale)
    ctx.closePath()
    ctx.fill()
    ctx.stroke()
  }
}

function createScene(canvas,parts,{center,radius},fallback,palette,dental) {
  const renderer=new WebGLRenderer({canvas,antialias:true,alpha:dental})
  const scene=new Scene()
  if (!dental) scene.background=new Color('#edf1f7')
  renderer.localClippingEnabled=true
  renderer.setPixelRatio(Math.min(window.devicePixelRatio,2))
  const camera=new OrthographicCamera(-1,1,1,-1,radius/100,radius*16)
  const controls=new TrackballControls(camera,canvas)
  controls.staticMoving=true
  controls.rotateSpeed=1.35
  controls.minZoom=.25
  controls.maxZoom=24
  const render=()=>renderer.render(scene,camera)
  const interaction=new AbortController()
  let frame=0
  function scheduleUpdate() {
    if (frame) return
    frame=requestAnimationFrame(()=>{
      frame=0
      controls.update()
    })
  }
  canvas.addEventListener('pointerdown',()=>controls.handleResize(),{signal:interaction.signal})
  canvas.addEventListener('pointermove',scheduleUpdate,{signal:interaction.signal})
  canvas.addEventListener('wheel',scheduleUpdate,{passive:true,signal:interaction.signal})
  const fit=(axis,region)=>{
    const vertical=axis==='top'||axis==='bottom'
    const direction=axis==='bottom'?-1:1
    const side=region?.side??1
    const dir=axis==='side'?[side,0,0]:vertical?(dental?[0,0,direction]:[0,direction,0]):
      (dental?(axis==='overview'?[side,-.55,.09]:[0,-1,0]):[0,0,1])
    if (dental) camera.up.set(0,vertical?direction:0,vertical?0:1)
    else camera.up.set(0,vertical?0:1,vertical?-direction:0)
    const target=region?.center??center
    camera.position.copy(target).addScaledVector(new Vector3(...dir).normalize(),radius*4)
    camera.zoom=region?Math.min(radius/region.radius,controls.maxZoom):1
    camera.updateProjectionMatrix()
    controls.target.copy(target)
    controls.update()
    render()
  }
  const lamp=new DirectionalLight('#ffffff',2.5)
  lamp.position.set(-1,2,3)
  camera.add(lamp)
  scene.add(camera,new HemisphereLight('#ffffff','#98a1ac',1.45))
  if (dental) {
    const rim=new DirectionalLight('#d8eaff',1.35)
    rim.position.set(3,1,-1)
    camera.add(rim)
  }
  const clip=new Plane(new Vector3(-1,0,0),center.x+radius)
  const layers=parts.map((array,index)=>{
    const geometry=new BufferGeometry()
    geometry.setAttribute('position',new BufferAttribute(array,3))
    geometry.computeVertexNormals()
    const material=new MeshStandardMaterial({color:palette[index],side:DoubleSide,roughness:.72,clippingPlanes:[clip]})
    const mesh=new Mesh(geometry,material)
    scene.add(mesh)
    return mesh
  })
  const raycaster=new Raycaster()
  let measureLine=null, markers=null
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
    controls.handleResize()
    render()
  })
  resize.observe(canvas)
  controls.addEventListener('change',render)
  canvas.addEventListener('webglcontextlost',fallback)
  return {
    fit,
    zoom(factor) {
      camera.zoom=Math.min(controls.maxZoom,Math.max(controls.minZoom,camera.zoom*factor))
      camera.updateProjectionMatrix()
      render()
    },
    set(opacity,slice,sectionAxis) {
      layers.forEach((layer,index)=>{
        const alpha=opacity[index]
        layer.material.transparent=alpha<1
        layer.material.opacity=alpha
        layer.material.depthWrite=alpha===1
        layer.visible=alpha>0
      })
      const component={x:0,y:1,z:2}[sectionAxis]
      clip.normal.set(0,0,0).setComponent(component,-1)
      clip.constant=center.getComponent(component)+radius*slice
      render()
    },
    clearance(result) {
      const color=new Color()
      layers.forEach((layer,index)=>{
        const analysis=result?.index===index?result:null
        if (analysis) {
          const vertices=layer.geometry.attributes.position.count
          const values=new Float32Array(vertices*3)
          let previous
          for (let i=0;i<vertices;i++) {
            const hex=analysis.hits?(analysis.hits[Math.floor(i/3)]?'#e11d48':palette[index]):clearanceColor(analysis.distances[i])
            if (hex!==previous) color.set(hex)
            color.toArray(values,i*3)
            previous=hex
          }
          layer.geometry.setAttribute('color',new BufferAttribute(values,3))
        } else layer.geometry.deleteAttribute('color')
        layer.material.color.set(analysis?'white':palette[index])
        if (layer.material.vertexColors!==Boolean(analysis)) {
          layer.material.vertexColors=Boolean(analysis)
          layer.material.needsUpdate=true
        }
      })
      render()
    },
    pick(clientX,clientY) {
      const area=canvas.getBoundingClientRect()
      raycaster.setFromCamera(new Vector2((clientX-area.x)/area.width*2-1,1-(clientY-area.y)/area.height*2),camera)
      return raycaster.intersectObjects(layers.filter(layer=>layer.visible))
        .find(hit=>clip.distanceToPoint(hit.point)>=-0.00001)?.point??null
    },
    measure(points) {
      if (measureLine) {scene.remove(measureLine);measureLine.geometry.dispose();measureLine.material.dispose();measureLine=null}
      if (markers) {scene.remove(markers);markers.geometry.dispose();markers.material.dispose();markers=null}
      if (points.length) {
        markers=new Points(new BufferGeometry().setFromPoints(points),new PointsMaterial({
          color:'#ff3e1f',depthTest:false,size:7,sizeAttenuation:false,
        }))
        markers.renderOrder=11
        scene.add(markers)
      }
      if (points.length===2) {
        measureLine=new Line(new BufferGeometry().setFromPoints(points),new LineBasicMaterial({color:'#d43c22',depthTest:false}))
        measureLine.renderOrder=10
        scene.add(measureLine)
      }
      render()
    },
    close() {
      this.measure([])
      resize.disconnect()
      interaction.abort()
      cancelAnimationFrame(frame)
      controls.dispose()
      canvas.removeEventListener('webglcontextlost',fallback)
      for (const layer of layers) {layer.geometry.dispose();layer.material.dispose()}
      renderer.dispose()
    },
  }
}

function Surface({parts,models,units,onUnavailable,teeth,children,downloads}) {
  const canvas=useRef(null)
  const scene=useRef(null)
  const [fallback,setFallback]=useState(false)
  const [axis,setAxis]=useState(models?'overview':'front')
  const palette=models?.map(model=>model.color)??colors
  const [opacity,setOpacity]=useState(()=>parts.map((_,i)=>Number(!['scan','bite'].includes(models?.[i].role))))
  const [sectionAxis,setSectionAxis]=useState('x')
  const [measuring,setMeasuring]=useState(false)
  const [points,setPoints]=useState([])
  const pointer=useRef(null)
  const [slice,setSlice]=useState(1)
  const [map,setMap]=useState(null)
  const [analysisVersion,resetAnalysis]=useState(0)
  const restorations=models?.flatMap((model,index)=>model.role==='restoration'?[index]:[])??[]
  const [focus,setFocus]=useState(models?'detail':null)
  const [panel,setPanel]=useState('layers')
  const [preset,setPreset]=useState('detail')
  const [free,setFree]=useState(false)
  const firstTooth=String(teeth??'').match(/[1-8][1-8]/)?.[0]
  const side=/^[1458]/.test(firstTooth??'')?-1:1
  const arch=firstTooth?(/^[1256]/.test(firstTooth)?'upper':'lower'):null
  const region=useMemo(()=>{
    if (focus===null) return null
    const area=bounds(typeof focus==='number'?[parts[focus]]:parts.filter((_,i)=>restorations.includes(i)))
    return {...area,side,radius:area.radius*(focus==='detail'?1.85:1)}
  },[parts,focus,side])
  useEffect(()=>{
    if (fallback) return
    const unsupported=()=>{setFallback(true);onUnavailable?.(false)}
    try {
      scene.current=createScene(canvas.current,parts,bounds(parts),unsupported,palette,Boolean(models))
      onUnavailable?.(true)
    } catch {unsupported()}
    return ()=>{scene.current?.close();scene.current=null;onUnavailable?.(false)}
  },[parts,fallback,onUnavailable])
  useEffect(()=>{scene.current?.fit(axis,region)},[axis,region])
  useEffect(()=>{
    if (fallback&&!models) drawStatic(canvas.current,parts,bounds(parts),axis,opacity,palette,false)
    else scene.current?.set(opacity,slice,sectionAxis)
  },[parts,opacity,slice,axis,focus,sectionAxis,fallback])
  useEffect(()=>{scene.current?.measure(points)},[points])
  useEffect(()=>{scene.current?.clearance(map)},[map,parts,onUnavailable])
  useEffect(()=>{
    if (map) showRestoration(map.index)
  },[map])
  function showRestoration(index) { showPreset('solo',index) }
  function showPreset(mode,index) {
    if (index===undefined) {
      setMap(null)
      resetAnalysis(v=>v+1)
    }
    const solo=mode==='solo'
    setPreset(mode)
    setFree(false)
    setOpacity(models.map(({role},i)=>Number(solo?(index==null?role==='restoration':i===index):
      mode==='arch'?role==='restoration'||role===arch:!['scan','bite'].includes(role))))
    const target=solo?index??'solo':mode==='all'?null:'detail'
    const direction=solo?(arch==='upper'?'bottom':'top'):'overview'
    setFocus(target)
    setAxis(direction)
    setSlice(1)
    setPoints([])
    if (target===focus) scene.current?.fit(direction,region)
  }
  function pick(event) {
    if (event.button!==0||!measuring||!pointer.current||Math.hypot(event.clientX-pointer.current[0],event.clientY-pointer.current[1])>5) return
    const point=scene.current?.pick(event.clientX,event.clientY)
    if (point) setPoints(current=>current.length===1?[current[0],point]:[point])
  }
  function changeOpacity(index,value) {
    setOpacity(current=>current.map((alpha,i)=>i===index?value:alpha))
    setPoints([])
    setPreset('')
  }
  if (models) {
    if (fallback) return <div className="qc-legacy"><Problem>WebGL недоступен. Для проверки модели откройте комплект в браузере с аппаратным ускорением.</Problem>{downloads}{children}</div>
    const hasBite=['upper','lower'].every(role=>models.some(m=>m.role===role))
    const toolTabs=[['layers','Слои',Layers3],['analysis','Анализ',SlidersHorizontal],...(children?[['review','Приёмка',ClipboardCheck]]:[])]
    return <section className="qc-studio" aria-label="Просмотр комплекта">
      <div className="qc-view">
        <canvas ref={canvas} aria-label="3D-модель комплекта" data-measure={measuring}
          onPointerDown={event=>{pointer.current=[event.clientX,event.clientY]}}
          onPointerMove={event=>{if(event.buttons===1&&!free)setFree(true)}} onPointerUp={pick}/>
        <div className="qc-presets" role="group" aria-label="Состав сцены">
          <button type="button" aria-pressed={preset==='detail'} onClick={()=>showPreset('detail')}><Focus/>{hasBite?'Прикус':'Обзор'}</button>
          {models.some(m=>m.role===arch)&&<button type="button" aria-pressed={preset==='arch'} onClick={()=>showPreset('arch')}>На челюсти</button>}
          <button type="button" aria-label="Только реставрация" aria-pressed={preset==='solo'} onClick={()=>showPreset('solo')}><Box/>Реставрация</button>
        </div>
        <div className="qc-zoom">
          {[[Plus,'Приблизить',()=>scene.current?.zoom(1.25)],[Minus,'Отдалить',()=>scene.current?.zoom(.8)],
            [Scan,'Весь комплект',()=>showPreset('all')],[RotateCcw,'Сбросить вид',()=>showPreset('detail')]].map(([Icon,label,action])=>
            <button type="button" aria-label={label} title={label} key={label} onClick={action}><Icon/></button>)}
        </div>
        <div className="qc-views" role="group" aria-label="Ракурс">
          {views.map(([key,label])=><button type="button" key={key} aria-pressed={!free&&axis===key} onClick={()=>{
            setAxis(key);setFree(false);scene.current?.fit(key,region)
          }}>{label}</button>)}
        </div>
        {measuring&&<div className="qc-reading" role="status"><Crosshair/>{points.length===2?
          points[0].distanceTo(points[1]).toLocaleString('ru-RU',{maximumFractionDigits:3})+(units?' мм':' ед. модели'):
          points.length?'Отметьте вторую точку':'Отметьте первую точку'}</div>}
        {!opacity.some(Boolean)&&<div className="qc-reading">Все слои скрыты</div>}
        {map&&!measuring&&opacity[map.index]>0&&<div className="qc-reading">
          {map.hits?'Пересечения':'Расстояния'} · {models[map.reference].shortLabel}
        </div>}
      </div>
      <aside className="qc-inspector">
        <div className="qc-tabs">{toolTabs.map(([key,label,Icon])=><button type="button" aria-pressed={panel===key} key={key}
          onClick={()=>{setPanel(key);setMeasuring(false);setPoints([])}}><Icon/>{label}</button>)}</div>
        <div className="qc-scroll" hidden={panel!=='layers'}>
          <section aria-label="Слои модели">
            <h3>Видимость слоёв</h3>
            {models.map((model,index)=><div className="qc-layer" key={model.id}>
              <label title={model.label}>
                <input type="checkbox" checked={opacity[index]>0} onChange={event=>changeOpacity(index,event.target.checked?1:0)}/>
                <i style={{background:model.color}}/>
                <span>{models.filter(m=>m.role===model.role).length>1?model.label:model.shortLabel}</span>
                <output>{Math.round(opacity[index]*100)}%</output>
              </label>
              <input aria-label={'Видимость · '+model.label} type="range" min="0" max="1" step=".05"
                value={opacity[index]} onChange={event=>changeOpacity(index,+event.target.value)}/>
            </div>)}
          </section>
          {!hasBite&&<p className="text-sm text-amber-800">Для просмотра прикуса нужны обе челюсти в общей системе координат.</p>}
          <section className="qc-slice">
            <h3><ScanLine/>Сечение</h3>
            <div className="qc-axes">{['x','y','z'].map(key=><button type="button" key={key} aria-pressed={sectionAxis===key} onClick={()=>{
              setSectionAxis(key);setPoints([])
            }}>{key.toUpperCase()}</button>)}
              <button type="button" aria-label="Сбросить сечение" title="Сбросить сечение" onClick={()=>{setSlice(1);setPoints([])}}><RotateCcw/></button>
            </div>
            <input aria-label={'Сечение по оси '+sectionAxis.toUpperCase()} type="range" min="-1" max="1" step=".001" value={slice}
              onChange={e=>{setSlice(+e.target.value);setPoints([])}}/>
          </section>
          {downloads}
          <p className="qc-guide"><Mouse/>Вращайте левой кнопкой, сдвигайте правой. Колесо меняет масштаб.</p>
        </div>
        <div className="qc-scroll" hidden={panel!=='analysis'}>
          <ClearancePanel key={analysisVersion} parts={parts} models={models} teeth={teeth} setMap={setMap}/>
          <section><h3>Линейка</h3>
            <Button type="button" size="sm" variant="outline" aria-pressed={measuring} onClick={()=>{setMeasuring(!measuring);setPoints([])}}>
              <Ruler/>{measuring?'Завершить измерение':'Измерить расстояние'}</Button>
            <p className="mt-2 text-sm text-muted-foreground">Отметьте две точки на видимой поверхности. Измеряется отрезок по прямой.</p>
          </section>
        </div>
        {children&&<div className="qc-scroll qc-decision" hidden={panel!=='review'}>{children}</div>}
      </aside>
    </section>
  }
  return <>
    <div className="flex flex-wrap items-center gap-2">
      {views.map(([key,label])=>
        <Button key={key} size="sm" variant="ghost" type="button" onClick={()=>{setAxis(key);scene.current?.fit(key)}}>{label}</Button>)}
    </div>
    <canvas ref={canvas} key={String(fallback)} width="840" height="500" aria-label="Поверхность выбранной версии"
      className={'w-full rounded-lg bg-[#edf1f7] '+(fallback?'h-auto':'h-[min(48svh,500px)] cursor-grab active:cursor-grabbing touch-none')} />
    <p className="text-sm text-muted-foreground" role="status">{fallback?'Упрощённая статическая проекция. Вращение недоступно.':
      'Левая кнопка мыши или один палец — вращение. Правая кнопка — сдвиг. Колесо или щипок — масштаб.'}</p>
    <label className="text-sm">Видимость первой модели · {Math.round(opacity[0]*100)}%
      <input className="block w-full" type="range" min="0" max="1" step=".01" value={opacity[0]} onChange={e=>changeOpacity(0,+e.target.value)} />
    </label>
    {!fallback&&<label className="text-sm">Сечение по оси X
      <input className="block w-full" type="range" min="-1" max="1" step=".01" value={slice} onChange={e=>setSlice(+e.target.value)}/>
    </label>}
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


const qualityColors={restoration:'#59b79a',upper:'#b7c1d0',lower:'#e5bf89',antagonist:'#e5bf89',bite:'#bd96d7',scan:'#b1b8c2'}

export function QualitySurface({files,labels,onReady,teeth,downloads,children}) {
  const [state,setState]=useState({loading:true})
  const [attempt,retry]=useState(0)
  useEffect(()=>{
    const cancel=new AbortController()
    async function load() {
      const parts=[]
      let size=0
      for (const row of files) {
        const part=await readFile(row,cancel.signal)
        size+=part.length
        if (size>54000000) throw new Error('В комплекте слишком много полигонов для браузера. Приложите облегчённый экспорт.')
        parts.push(part)
      }
      bounds(parts)
      if (!cancel.signal.aborted) setState({parts})
    }
    load().catch(error=>{if (!cancel.signal.aborted) setState({error:error.message})})
    return ()=>cancel.abort()
  },[files,attempt])
  if (state.error) return <><Problem>{state.error}</Problem><Button type="button" variant="outline" onClick={()=>{setState({loading:true});retry(n=>n+1)}}>Повторить</Button></>
  if (!state.parts) return <Loading/>
  const models=files.map((row,index)=>({id:row.version_id,color:qualityColors[row.layer.role],label:labels[index],shortLabel:modelLabels[row.layer.role],
    role:row.layer.role,registered:row.layer.registered}))
  return <Surface parts={state.parts} models={models} onUnavailable={onReady} teeth={teeth}
    downloads={downloads} units={files.every(file=>file.layer.registered)}>{children}</Surface>
}
