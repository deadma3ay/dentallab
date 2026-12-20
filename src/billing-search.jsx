import { useEffect, useState } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { useQuery } from './api'
import { SearchBox } from './ui'

export function useBillingSearch(action, params) {
  const [query,setQuery]=useState('')
  const [q,setQ]=useState('')
  const [page,setPage]=useState(1)
  useEffect(()=>{
    const timer=setTimeout(()=>{setQ(query.trim());setPage(1)},220)
    return ()=>clearTimeout(timer)
  },[query])
  const request={...params,page,q}
  const result=useQuery(action,request)
  const pending=query.trim()!==q||result.dataKey&&result.dataKey!==JSON.stringify(request)
  return {query,setQuery,page,setPage,result:pending?{loading:true}:result}
}

export function BillingSearch({ search, onEdit, invoiceOnly=false }) {
  const {query,setQuery,page,setPage,result}=search
  const count=Number(result.data?.count||0)
  return <div className="flex flex-wrap items-center gap-3">
    <div className="flex max-w-md grow">
      <SearchBox label="Поиск нарядов" value={query} placeholder={invoiceOnly?'Номер наряда или клиника':'Номер, код, клиника или врач'}
        onChange={event=>{setQuery(event.target.value);onEdit?.()}} />
    </div>
    {(count>30||page>1)&&<div className="flex items-center gap-2 text-sm text-muted-foreground">
      {count>0&&<span>{(page-1)*30+1}–{Math.min(page*30,count)} из {count}</span>}
      <Button type="button" size="icon-sm" variant="outline" aria-label="Предыдущая страница"
        disabled={page<=1||result.loading} onClick={()=>{setPage(page-1);onEdit?.()}}><ChevronLeft /></Button>
      <Button type="button" size="icon-sm" variant="outline" aria-label="Следующая страница"
        disabled={page*30>=count||result.loading} onClick={()=>{setPage(page+1);onEdit?.()}}><ChevronRight /></Button>
    </div>}
  </div>
}
