import { useEffect, useId, useState } from 'react'
import { Combobox } from '@/components/ui/combobox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { api } from './api'

const materials=['Диоксид циркония','Дисиликат лития','Керамика','Металлокерамика','Композит','Кобальт-хром','Титан','ПММА','Фотополимер','Воск']
const shades=['A1','A2','A3','A3.5','A4','B1','B2','B3','B4','C1','C2','C3','C4','D2','D3','D4','BL1','BL2','BL3','BL4']

export function PresetField({shade=false,value,defaultValue='',onValueChange,readOnly=false,...props}) {
  const id=useId()
  const label=shade?'Оттенок':'Материал'
  const [request,setRequest]=useState(0)
  const [items,setItems]=useState([])
  const [note,setNote]=useState('')
  useEffect(()=>{
    if (!request) return
    const controller=new AbortController()
    api('catalog',{materials:1},{signal:controller.signal}).then(data=>{
      if (!controller.signal.aborted) {
        setItems(data.materials||[])
        setNote('')
      }
    }).catch(()=>{
      if (!controller.signal.aborted) setNote('Прайс недоступен. Показаны стандартные материалы.')
    })
    return ()=>controller.abort()
  },[request])
  const entries=shade?shades:[...new Set([...items,...materials])]
  return <div className="field">
    <div className="flex flex-wrap items-baseline justify-between gap-x-2">
      <Label htmlFor={id}>{label}</Label>
      {readOnly&&<span className="text-xs text-muted-foreground">Из прайса</span>}
    </div>
    {readOnly?<Input {...props} id={id} readOnly value={value??defaultValue??''} className="bg-muted/50"/>:
      <Combobox {...props} editable id={id} label={label} placeholder={shade?'Например, A2':'Введите или выберите'} maxLength={shade?40:80}
        value={value} defaultValue={defaultValue} onValueChange={onValueChange} swatches={shade}
        options={entries.map(option=>[option,option])} note={note}
        onExpand={shade?undefined:()=>setRequest(n=>n+1)}/>}
  </div>
}
