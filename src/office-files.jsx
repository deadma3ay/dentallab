import { createContext, useEffect, useState } from 'react'

export const FileContext=createContext(null)

// Only unfinished uploads need a browser File. Confirmed scans live in the
// private draft and can be resumed from another device by the same employee.
export function OfficeFiles({children}) {
  const [cache]=useState(()=>new Map())
  useEffect(()=>{
    function warn(e) {
      if (!cache.size) return
      e.preventDefault()
      e.returnValue=true
    }
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[cache])
  return <FileContext.Provider value={cache}>{children}</FileContext.Provider>
}
