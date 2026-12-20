import { useState } from 'react'
import { FilePicker } from '@/components/ui/file-picker'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { readConstructionInfo } from './construction-info'
import { DeleteButton, Problem, Result, date } from './ui'

const maxBytes=8*1024*1024

function Parts({parts}) {
  const materials=new Map()
  for (const part of parts) {
    const key=part.material||'Материал не указан'
    const entry=materials.get(key)||{count:0,teeth:new Set()}
    entry.count++
    for (const tooth of part.teeth) entry.teeth.add(tooth)
    materials.set(key,entry)
  }
  return <Table aria-label="Состав по данным exocad">
    <TableHeader><TableRow><TableHead>Материал exocad</TableHead><TableHead>Деталей в файле</TableHead><TableHead>Зубы</TableHead></TableRow></TableHeader>
    <TableBody>{[...materials].map(([material,{count,teeth}])=><TableRow key={material}>
      <TableCell>{material}</TableCell><TableCell>{count}</TableCell><TableCell>{[...teeth].sort().join(', ')||'—'}</TableCell>
    </TableRow>)}</TableBody>
  </Table>
}

export function ConstructionMaterials({order,csrf}) {
  const result=useQuery('order-constructions',{id:order.id})
  const mutation=useMutation(csrf)
  const [preview,setPreview]=useState(null)
  const [removing,setRemoving]=useState(null)
  const [error,setError]=useState('')
  async function pick(files) {
    const file=files[0]
    setError('')
    mutation.setError('')
    setPreview(null)
    if (!file) return
    if (file.size>maxBytes||!file.name.toLowerCase().endsWith('.constructioninfo')) {
      setError('Выберите файл .constructionInfo до 8 МБ.')
      return
    }
    try {
      setPreview(readConstructionInfo(await file.text()))
    } catch (problem) {
      setError(problem.message)
    }
  }
  const inWork=['production','quality','ready','transferred','delivered','closed'].includes(order.status)
  return <section className="space-y-3 border-b p-5">
    <h2 className="font-semibold">Конструкция из exocad</h2>
    <p className="text-sm text-muted-foreground">Файл покажет материалы, детали и зубы. Для списания диска нужны данные фактического раскроя из CAM.</p>
    {inWork&&<FilePicker accept=".constructionInfo,.constructioninfo" onAdd={pick} actionLabel="Прикрепить .constructionInfo"
      disabled={mutation.pending}/>}
    {!inWork&&<p className="text-sm text-muted-foreground">Приложите экспорт, когда техник подготовит конструкцию.</p>}
    <Problem>{error||!removing&&mutation.error}</Problem>
    {preview&&<div className="space-y-3 rounded-lg border p-3">
      <Parts parts={preview.parts}/>
      <div className="flex flex-wrap gap-2">
        <Button type="button" disabled={mutation.pending} onClick={()=>mutation.send('order-construction-import',{id:order.id,...preview},()=>{
          setPreview(null);result.refresh()
        })}>Сохранить конструкцию</Button>
        <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setPreview(null)}>Отмена</Button>
      </div>
    </div>}
    <Result state={result}>{rows=>rows.map((entry,index)=><details key={entry.design} className="rounded-lg border" open={index===0}>
      <summary>Конструкция · {date(entry.imported_at,true)}</summary>
      <div className="space-y-3">
        <TableToolbar><h3 className="font-semibold">Состав конструкции</h3>
          <DeleteButton onClick={()=>{mutation.setError('');setRemoving(entry)}}>Удалить конструкцию</DeleteButton>
        </TableToolbar>
        <Parts parts={entry.parts}/>
      </div>
    </details>)}</Result>
    <Dialog open={Boolean(removing)} onOpenChange={open=>{if(!open&&!mutation.pending)setRemoving(null)}}>
      {removing&&<DialogContent>
        <DialogHeader>
          <DialogTitle>Удалить конструкцию из наряда?</DialogTitle>
          <DialogDescription>Будут удалены материалы, детали и зубы, импортированные {date(removing.imported_at,true)}.</DialogDescription>
        </DialogHeader>
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setRemoving(null)}>Отмена</Button>
          <DeleteButton confirm disabled={mutation.pending} onClick={()=>mutation.send('order-construction-remove',
            {id:order.id,design:removing.design,imported_at:removing.imported_at},()=>{setRemoving(null);result.refresh()})}>
            Удалить конструкцию
          </DeleteButton>
        </DialogFooter>
      </DialogContent>}
    </Dialog>
  </section>
}
