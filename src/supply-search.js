// Both endpoints already return the full register for this laboratory and role.
// Keep only the query in the route so returning always reads fresh balances.
export function supplyRoute(path, params, patch={}) {
  const next=new URLSearchParams(params)
  for (const [key,value] of Object.entries(patch)) {
    if (!value||key!=='q'&&value==='all') next.delete(key)
    else next.set(key,value)
  }
  return path+(next.size?'?'+next:'')
}

export function changeSupplySearch(section,params,patch) {
  const url=supplyRoute(section,params,patch)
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
