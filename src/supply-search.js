// Shareable URLs contain the filters only. The rows live in the current warehouse screen.
export function supplyRoute(path, params, patch={}) {
  const next=new URLSearchParams(params)
  for (const [key,value] of Object.entries(patch)) {
    if (!value||value==='all'&&!['q','supplierQ','batch_q','stock'].includes(key)) next.delete(key)
    else next.set(key,value)
  }
  return path+(next.size?'?'+next:'')
}

export function changeSupplySearch(section,params,patch) {
  replaceSupplyRoute(supplyRoute(section,params,patch))
}

export function replaceSupplyRoute(url) {
  if (url===window.location.hash) return
  window.history.replaceState(window.history.state,'',url)
  window.dispatchEvent(new HashChangeEvent('hashchange'))
}

const fold=value=>String(value??'').normalize('NFKC').toLowerCase().replaceAll('ё','е')
  .replace(/[^\p{L}\p{N}]+/gu,'')

export function supplyMatch(query) {
  const terms=query.split(/\s+/).map(fold).filter(Boolean)
  if (!terms.length) return ()=>true
  return (...fields)=>{
    const parts=fields.map(fold)
    return terms.every(term=>parts.some(field=>field.includes(term)))
  }
}
