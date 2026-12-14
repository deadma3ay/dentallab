import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react'
import { Check, ChevronDown, CornerDownRight, X } from 'lucide-react'
import { Input } from '@/components/ui/input'
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover'
import { cn } from '@/lib/utils'

const normalize = text => String(text).toLowerCase().replaceAll('ё','е')
const layout='qwertyuiop[]asdfghjkl;\'zxcvbnm,.'
const ru='йцукенгшщзхъфывапролджэячсмитьбю'
// A keyboard mismatch can suggest an option, but must never silently
// rewrite free text, identifiers or reference fields.
function otherLayout(text,shade) {
  const [from,to]=shade?[ru,layout]:[layout,ru]
  return Array.from(text,c=>from.includes(c)?to[from.indexOf(c)]:c).join('')
}

// Keep the full label as the accessible name, including when a match only
// covers part of a word. Never render catalogue text as markup.
function matchedTitle(title,terms,fold) {
  if (!terms.length) return title
  const text=String(title)
  const key=fold(text)
  const spans=[]
  for (const term of terms) {
    const start=key.indexOf(term)
    if (start>=0) spans.push([start,start+term.length])
  }
  if (!spans.length) return title
  const content=[]
  let at=0
  for (const [start,end] of spans.sort((a,b)=>a[0]-b[0])) {
    if (end<=at) continue
    if (start>at) content.push(text.slice(at,start))
    content.push(<strong className="font-semibold" key={end}>{text.slice(Math.max(start,at),end)}</strong>)
    at=end
  }
  content.push(text.slice(at))
  return content
}

// Reference fields submit only an option key. A preset is editable and submits
// the typed text even if the laboratory uses a designation outside the list.
export function Combobox({ id, label, options, value, defaultValue='', name, disabled, required,
  triggerRef, placeholder, onValueChange, editable=false, swatches=false, onExpand, note,
  onSearchChange, pending=false, emptyMessage, confirmMultiple=false, restoreFocus=false, ...inputProps }) {
  const listId = useId()
  const anchor = useRef(null)
  const inlineList = useRef(null)
  const input = useRef(null)
  const restoring = useRef(false)
  const selectAfterPick = useRef(false)
  const replaceOnType = useRef(false)
  const [local,setLocal] = useState(defaultValue ?? '')
  const [open,setOpen] = useState(false)
  const [query,setQuery] = useState(null)
  const [cursor,setCursor] = useState(null)
  const current = value ?? local
  const chosen = editable ? current : options.find(([key])=>key===current)?.[1] ?? ''
  const fold = text => swatches ? normalize(text).replaceAll('а','a').replaceAll('в','b').replaceAll('с','c').replaceAll(',','.') : normalize(text)
  // Editable fields keep the actual input as the search term across focus
  // changes. A completed option opens the whole list for replacement.
  const partial = editable && current && !options.some(([key])=>key===current) ? current : ''
  const search = query ?? partial
  const phrase = fold(search).trim()
  let terms = phrase.split(/\s+/).filter(Boolean)
  const match = parts => options.filter(([,title])=>{
    const words=fold(title)
    return parts.every(part=>words.includes(part))
  })
  let filtered = pending ? [] : terms.length && !onSearchChange ? match(terms) : options
  let alternative=false
  if (editable && !pending && !onSearchChange && !filtered.length && phrase.length>=2) {
    const alt=otherLayout(normalize(search).trim(),swatches)
    if (alt!==phrase) {
      const parts=alt.split(/\s+/).map(fold)
      const matches=match(parts)
      if (matches.length) { terms=parts;filtered=matches;alternative=true }
    }
  }
  // Keep reference data in catalogue order. For presets show the base
  // material before its longer variants, even if they arrive later.
  const rank = title => fold(title).trim()===phrase?0:fold(title).trimStart().startsWith(terms[0])?1:2
  const results = terms.length && !onSearchChange ?
    [...filtered].sort((a,b)=>rank(a[1])-rank(b[1]) || (editable && !swatches ? a[1].length-b[1].length : 0)) : filtered
  const completeOnTab = open && editable && !alternative && query!==null && terms.length>0 &&
    results.length===1 && results[0][0]!==current && !pending
  const replaceSelection = query===null && !partial && !!chosen
  function selectLabel(node) {
    replaceOnType.current=true
    node.select()
  }
  // Chromium may collapse select() to the start of the field after a
  // pointer click, even when the list is already open (e.g. after Tab).
  // Guard just the first insertion. Explicit caret navigation still edits
  // the existing label. Native beforeinput also covers paste and mobile.
  useLayoutEffect(()=>{
    const node=input.current
    if (!replaceSelection) {
      replaceOnType.current=false
      return
    }
    const prepare=event=>{
      if (replaceOnType.current && !event.isComposing && node.selectionStart===node.selectionEnd)
        node.select()
      replaceOnType.current=false
    }
    node.addEventListener('beforeinput',prepare)
    return ()=>node.removeEventListener('beforeinput',prepare)
  },[replaceSelection])
  // A late catalogue response can change a single match into many. Keep
  // the same list and hit targets in the form for the entire query.
  const inline = !disabled && editable && terms.length>0
  const inlineOpen = open && inline
  const suggestions = inlineOpen ? results : inline && partial ? results.slice(0,3) : []
  const canClear = !disabled && !!(editable ? open ? current : partial : query)
  const highlighted = cursor ?? (query===null ? current : null)
  const active = highlighted===null ? -1 : results.findIndex(([key])=>key===highlighted)
  const index = active<0 && !alternative && terms.length && results.length && !(confirmMultiple&&results.length>1) ? 0 : active
  const optionId = i => listId+'-'+i
  // Keep the search and results together above a phone keyboard. Let Radix
  // flip the menu only if its container really cannot scroll any farther.
  const searching = open && !disabled && !!terms.length
  useEffect(()=>{
    if (!open || !inline) return
    // Collapsing results on pointerdown moves the next field or button
    // between press and release. Let that click land before closing.
    let pressing=false
    const press=()=>{ pressing=true }
    const release=()=>{ pressing=false }
    const outside=event=>{
      if (event.type==='focusin' && pressing) return
      if (anchor.current?.contains(event.target)||inlineList.current?.contains(event.target)) return
      close()
    }
    // Let Escape dismiss the options before a surrounding Radix dialog.
    const escape=event=>{
      if (event.key==='Escape' && event.target===input.current && !event.isComposing) event.preventDefault()
    }
    // On touch screens the focus-producing mousedown follows pointerup.
    document.addEventListener('mousedown',press,true)
    document.addEventListener('mouseup',release,true)
    document.addEventListener('click',outside,true)
    document.addEventListener('focusin',outside,true)
    document.addEventListener('keydown',escape,true)
    return ()=>{
      document.removeEventListener('mousedown',press,true)
      document.removeEventListener('mouseup',release,true)
      document.removeEventListener('click',outside,true)
      document.removeEventListener('focusin',outside,true)
      document.removeEventListener('keydown',escape,true)
    }
  },[open,inline])
  useLayoutEffect(()=>{
    if (!searching) return
    const reveal=()=>{
      const field=anchor.current
      if (!field || document.activeElement!==input.current) return
      const viewport=window.visualViewport
      const height=viewport?.height??window.innerHeight
      const available=height+(viewport?.offsetTop??0)-field.getBoundingClientRect().bottom
      const room=Math.min(inline ? 176 : 306,Math.floor(height/2))
      if (available>=room) return
      field.style.scrollMarginBottom=room+'px'
      field.scrollIntoView({block:'nearest',inline:'nearest',behavior:'instant'})
      field.style.scrollMarginBottom=''
    }
    reveal()
    window.visualViewport?.addEventListener('resize',reveal)
    return ()=>window.visualViewport?.removeEventListener('resize',reveal)
  },[searching,inline])
  // The portal mounts after the input. Wait for the list before revealing
  // a previous choice and keep scrolling local to the menu.
  const [popup,setPopup]=useState(null)
  useLayoutEffect(()=>{
    const list=inline ? inlineList.current : popup
    if (!open||!list) return
    if (index<=0) { list.scrollTop=0; return }
    const frame=requestAnimationFrame(()=>{
      const option=document.getElementById(listId+'-'+index)
      if (!option||!list.contains(option)) return
      const top=option.offsetTop
      const bottom=top+option.offsetHeight
      if (top<list.scrollTop) list.scrollTop=top
      else if (bottom>list.scrollTop+list.clientHeight) list.scrollTop=bottom-list.clientHeight
    })
    return ()=>cancelAnimationFrame(frame)
  },[open,index,listId,inline,popup,search,results.length])
  useEffect(()=>{
    if (!open) return
    const reveal=()=>input.current?.scrollIntoView({block:'nearest',inline:'nearest'})
    window.addEventListener('resize',reveal)
    return ()=>window.removeEventListener('resize',reveal)
  },[open])
  function show() {
    if (open || disabled || input.current?.matches(':disabled')) return
    setOpen(true)
    onExpand?.()
  }
  function close() {
    setOpen(false)
    setQuery(null)
    onSearchChange?.('')
    setCursor(null)
  }
  function change(key) {
    if (value==null) setLocal(key)
    if (key!==current) onValueChange?.(key)
  }
  function focusInput() {
    restoring.current=true
    input.current?.focus({preventScroll:true})
    restoring.current=false
  }
  // Selecting a recipient expands the journal form and moves this control.
  // Restore keyboard focus without opening a second popup over the next field.
  useLayoutEffect(()=>{if (restoreFocus) focusInput()},[restoreFocus])
  // Picking leaves the field focused. Select the committed label after React
  // writes it, so the next typed or pasted query replaces the previous choice.
  useLayoutEffect(()=>{
    if (!selectAfterPick.current) return
    selectAfterPick.current=false
    if (document.activeElement===input.current) selectLabel(input.current)
  })
  function pick(key) {
    selectAfterPick.current=true
    close()
    focusInput()
    change(key)
  }
  function searchFor(text) {
    show()
    setQuery(text)
    onSearchChange?.(text)
    setCursor(null)
    if (editable) change(text)
  }
  function navigate(event) {
    if (event.nativeEvent.isComposing) return
    const key=event.key
    if (['ArrowLeft','ArrowRight','Home','End'].includes(key)) replaceOnType.current=false
    if (key==='Tab') {
      // Do not trap focus. Shift+Tab, Escape, a click outside or ambiguous
      // input keep a custom designation exactly as typed.
      if (!event.shiftKey && completeOnTab) change(results[0][0])
      close()
      return
    }
    if (open && key==='Escape') {
      event.preventDefault()
      event.stopPropagation()
      close()
      return
    }
    if (key==='Enter' && open) {
      event.preventDefault()
      if (index>=0) pick(results[index][0])
      else if (confirmMultiple&&results.length>1) setCursor(results[0][0])
      else if (editable) close()
      return
    }
    if (!['ArrowDown','ArrowUp'].includes(key)) return
    event.preventDefault()
    if (!open) { show(); return }
    if (!results.length) return
    const next=key==='ArrowDown' ? (index+1)%results.length : index<=0 ? results.length-1 : index-1
    setCursor(results[next][0])
  }
  return <Popover open={open && !disabled && !inline} onOpenChange={next=>next?show():close()}>
    <PopoverAnchor asChild>
      <div className="relative min-w-0" ref={anchor}>
        {!editable&&name&&<input type="hidden" name={name} disabled={disabled} value={chosen!==''?current:''}/>}
        <Input {...inputProps} id={id} ref={node=>{
          input.current=node
          if (typeof triggerRef==='function') triggerRef(node)
          else if (triggerRef) triggerRef.current=node
        }} name={editable?name:undefined} type="text" role="combobox" aria-expanded={open&&!disabled}
          aria-controls={open?listId:undefined} aria-autocomplete="list" aria-activedescendant={open&&index>=0?optionId(index):undefined}
          className={cn("truncate pr-10",canClear&&"pr-[4.5rem]")} value={editable?current:query??chosen} disabled={disabled} required={required}
          placeholder={placeholder} autoComplete="off" spellCheck={false}
          onMouseDown={e=>{
            // After Tab the preset is already selected. A second press inside
            // that selection can collapse it on mouseup before typing starts.
            if (e.button===0 && replaceSelection && document.activeElement===e.currentTarget) {
              e.preventDefault()
              selectLabel(e.currentTarget)
            }
          }}
          onClick={e=>{
            if (replaceSelection && !e.currentTarget.matches(':disabled')) selectLabel(e.currentTarget)
            show()
          }}
          onFocus={e=>{
            if (!partial && chosen) selectLabel(e.currentTarget)
            if (!restoring.current) show()
          }}
          onKeyDown={navigate}
          onChange={event=>searchFor(event.target.value)}/>
        {canClear&&<button type="button" className="absolute inset-y-0 right-10 grid w-8 place-items-center text-muted-foreground hover:text-foreground"
          tabIndex={-1} aria-label={'Очистить поле «'+label+'»'} onMouseDown={e=>e.preventDefault()}
          onClick={()=>{focusInput();searchFor('')}}>
          <X className="size-4"/>
        </button>}
        <button type="button" className="absolute inset-y-0 right-0 grid w-10 place-items-center text-muted-foreground hover:text-foreground disabled:opacity-50"
          tabIndex={-1} aria-label={'Выбрать '+String(label).toLowerCase()} disabled={disabled}
          onMouseDown={e=>e.preventDefault()} onClick={()=>{
            focusInput()
            if (open) close()
            else show()
          }}>
          <ChevronDown className={cn('size-4',open&&'rotate-180')}/>
        </button>
      </div>
    </PopoverAnchor>
    {(inlineOpen || suggestions.length>0)&&<div ref={inlineList} id={inlineOpen?listId:undefined}
      role={inlineOpen?'listbox':undefined} aria-label={inlineOpen?'Варианты · '+label:undefined}
      className={cn("relative min-w-0 space-y-1 rounded-lg border bg-popover p-1",
        inlineOpen&&"max-h-40 overflow-y-auto overscroll-contain shadow-sm")}>
      {alternative&&<p className="px-2 py-1 text-xs text-muted-foreground">Возможно, вы искали</p>}
      {!results.length&&<p role="status" className="px-2 py-1.5 text-sm text-muted-foreground">
        {pending?'Ищу…':emptyMessage||'Нет совпадений. Можно оставить свой вариант.'}
      </p>}
      {suggestions.map(([key,title],i)=><button key={key} type="button" aria-label={title}
        id={inlineOpen?optionId(i):undefined} role={inlineOpen?'option':undefined}
        aria-selected={inlineOpen?current===key:undefined} tabIndex={inlineOpen?-1:0}
        onMouseDown={event=>event.preventDefault()} onClick={()=>pick(key)}
        className={cn("flex min-h-9 w-full items-center gap-1.5 rounded-md px-2 py-1.5 text-left text-sm text-primary hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring max-lg:min-h-11",
          (i===index||!inlineOpen)&&'bg-accent')}>
        {!inlineOpen&&<CornerDownRight className="size-4 shrink-0" aria-hidden="true"/>}
        <span className="min-w-0 [overflow-wrap:anywhere]">{matchedTitle(title,terms,fold)}</span>
        {inlineOpen&&completeOnTab&&!swatches&&<kbd aria-hidden="true" className="ml-auto hidden shrink-0 rounded border bg-card px-1 text-xs text-muted-foreground lg:block">Tab</kbd>}
      </button>)}
      {note&&<p className="p-2 text-xs text-muted-foreground">{note}</p>}
    </div>}
    {/* A portalled menu is outside the dialog's scroll lock. Keep wheel
        and touch events local without cancelling the browser's own scroll. */}
    {!inline&&<PopoverContent ref={setPopup} align="start" sideOffset={5} collisionPadding={8} role="listbox" id={listId}
      onWheel={e=>e.stopPropagation()} onTouchMove={e=>e.stopPropagation()}
      aria-label={'Варианты · '+label} onOpenAutoFocus={e=>{
        e.preventDefault()
        // Mounting the popup can collapse an existing selection to offset
        // zero in Chromium. A new search must replace the committed label.
        if (replaceSelection&&replaceOnType.current&&document.activeElement===input.current) input.current.select()
      }} onCloseAutoFocus={e=>e.preventDefault()}
      onInteractOutside={e=>{if(anchor.current?.contains(e.target))e.preventDefault()}}
      className="relative max-h-[min(18rem,var(--radix-popover-content-available-height))] w-[var(--radix-popover-trigger-width)] max-w-[calc(100vw-16px)] overflow-y-auto overscroll-contain rounded-lg p-1">
      {alternative&&<p className="px-2.5 py-1.5 text-xs text-muted-foreground">Возможно, вы искали</p>}
      <div className={cn('@container',swatches&&'grid grid-cols-4 gap-1')}>
        {results.map(([key,title],i)=><button type="button" role="option" aria-label={title} aria-selected={current===key} key={key}
          id={optionId(i)} tabIndex={-1} onMouseDown={event=>event.preventDefault()} onClick={()=>pick(key)}
          className={cn('flex min-h-9 w-full items-center gap-1 rounded-md py-2 text-left text-sm leading-5 hover:bg-accent hover:text-accent-foreground max-lg:min-h-11',
            swatches?'justify-center px-1':'justify-between px-2.5',i===index&&'bg-accent text-accent-foreground',
            key===current&&(swatches?'bg-primary text-primary-foreground hover:bg-primary hover:text-primary-foreground':'font-semibold text-primary'))}>
          <span className="min-w-0 [overflow-wrap:anywhere]">{matchedTitle(title,terms,fold)}</span>
          {completeOnTab&&!swatches&&<kbd aria-hidden="true" className="hidden shrink-0 rounded border bg-card px-1 text-xs text-muted-foreground lg:@min-[212px]:block">Tab</kbd>}
          {!swatches&&current===key&&<Check className="size-4 shrink-0"/>}
        </button>)}
      </div>
      {!results.length&&<p role="status" className="px-2.5 py-2 text-sm text-muted-foreground">
        {pending?'Ищу…':emptyMessage||(editable?'Нет совпадений. Можно оставить свой вариант.':'Нет совпадений')}
      </p>}
      {note&&<p className="p-2 text-xs text-muted-foreground">{note}</p>}
    </PopoverContent>}
  </Popover>
}
