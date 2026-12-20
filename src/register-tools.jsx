import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Choice, FilterGroup, FilterPopover, SearchBox } from './ui'

// Keep uncommitted choices local to the popover. Closing it cancels changes.
export function RegisterTools({label,placeholder,query,onSearch,maxLength=160,groups,values,onApply,children,
  searchField,changeDraft,summary,columns}) {
  const [draft,setDraft]=useState(null)
  const defaults=()=>Object.fromEntries(groups.map(({key})=>[key,'all']))
  const applied=groups.flatMap(({key,label,options})=>{
    const value=values[key]
    return value&&value!=='all'?[label+' · '+(options.find(([id])=>id===value)?.[1]||value)]:[]
  })
  return <>
    <div className="toolbar visit-toolbar" role="search" aria-label={label}>
      <FilterPopover open={!!draft} onOpenChange={open=>setDraft(open?values:null)}>
        {draft&&<>
          <div className="filters-body">
            {groups.map(({key,label,options,select})=>{
              const choose=value=>setDraft(current=>changeDraft?changeDraft(current,key,value):{...current,[key]:value})
              return select?<Choice key={key} label={label} options={options} value={draft[key]} onValueChange={choose}
                className="min-w-0 w-full grid-cols-1"/>:
                <FilterGroup key={key} label={label} values={options} value={draft[key]} onChange={choose}/>
            })}
          </div>
          <div className="filter-buttons">
            <Button type="button" variant="outline" onClick={()=>setDraft(defaults())}>Сбросить</Button>
            <Button type="button" onClick={()=>{onApply(draft);setDraft(null)}}>Применить</Button>
          </div>
        </>}
      </FilterPopover>
      {columns}
      {searchField??<SearchBox label={label} placeholder={placeholder||label} maxLength={maxLength}
        value={query} onChange={event=>onSearch(event.target.value)}/>}
      {children}
    </div>
    {(summary||applied.length>0)&&<div className="registry-results">
      {summary}
      {applied.length>0&&<>
        <span className="min-w-0 [overflow-wrap:anywhere]">{applied.join(' · ')}</span>
        <Button type="button" size="sm" variant="link" onClick={()=>onApply(defaults())}>Сбросить фильтры</Button>
      </>}
    </div>}
  </>
}

// Short, fully loaded lists can filter the rows they already own.
export function LocalRegister({label,placeholder,rows,searchText,groups,matches,children,empty}) {
  const [query,search]=useState('')
  const [values,setValues]=useState(()=>Object.fromEntries(groups.map(({key})=>[key,'all'])))
  const normalize=value=>value.toLocaleLowerCase('ru').replaceAll('ё','е')
  const words=normalize(query).split(/\s+/).filter(Boolean)
  const filtered=rows.filter(row=>{
    if (!matches(row,values)) return false
    const text=normalize(searchText(row).join(' '))
    return words.every(word=>text.includes(word))
  })
  return <>
    <RegisterTools label={label} placeholder={placeholder} query={query} onSearch={search}
      groups={groups} values={values} onApply={setValues}
      columns={<span data-register-columns="" className="empty:hidden"/>}/>
    {filtered.length?children(filtered):rows.length?<p role="status" className="px-5 pb-4 text-sm">Ничего не найдено</p>:empty}
  </>
}
