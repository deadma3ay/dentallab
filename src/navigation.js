import { recordTarget } from './record-row'

// Only resolve code for an intended destination. Never load patient data on hover.
const sections={
  production:'ProductionQueue', technicians:'Technicians', stock:'SupplyRegisters', suppliers:'SupplyRegisters',
  messages:'MessagesWorkspace', staff:'Staff', support:'Support', 'support-desk':'Support',
  catalog:'Catalog', analytics:'Analytics', logistics:'Logistics', piecework:'Piecework',
  settings:'Settings', finance:'Documents',
}
function destination(hash,journal) {
  const [section,id]=hash.slice(2).split('?')[0].split('/')
  if (!section||section==='journal') return journal?'Journal':'Orders'
  if (section==='orders') return id&&id!=='new'?'Order':'Orders'
  if (section==='purchases') return id?'PurchaseBatch':'SupplyRegisters'
  if (section==='suppliers'&&id) return 'Supplier'
  if (section==='clinics') return id?'ClinicWorkspace':'Clinics'
  if (section==='documents') return !id?'Documents':id==='new'?'NewDocument':id==='preparation'?'BillingPreparations':'Document'
  if (section==='finance'&&id==='reconciliation') return 'Reconciliation'
  if (section==='finance'&&id==='advances') return 'ClinicAdvances'
  if (section==='finance'&&id==='profitability') return 'Profitability'
  return sections[section]
}

// Overlap a direct link's module download with session validation.
export function warmEntry(modules,hash) {
  if (!hash.startsWith('#/')||hash.length<=2||navigator.connection?.saveData) return
  const load=modules.get(destination(hash,true))
  if (load) load().catch(()=>{})
}

export function warmNavigation(modules,journal) {
  const network=navigator.connection
  if (network?.saveData||network?.effectiveType?.endsWith('2g')) return
  const started=new Set()
  let timer
  function cancel() { clearTimeout(timer) }
  function intent(event) {
    cancel()
    if (event.type==='pointerover'&&event.pointerType!=='mouse') return
    const target=event.target
    const row=target.closest('tr,li')
    const link=target.closest('a,button,input,select,textarea,label,summary,[role="button"]')||
      (row&&recordTarget(row))
    const hash=link?.getAttribute('href')
    if (!hash?.startsWith('#/')||hash===location.hash) return
    const load=modules.get(destination(hash,journal))
    if (!load||started.has(load)) return
    const warm=()=>{
      started.add(load)
      load().catch(()=>started.delete(load))
    }
    if (event.type==='pointerover') timer=setTimeout(warm,65)
    else warm()
  }
  const events=['pointerover','pointerdown','focusin']
  for (const name of events) document.addEventListener(name,intent)
  document.addEventListener('pointerout',cancel)
  return ()=>{
    cancel()
    for (const name of events) document.removeEventListener(name,intent)
    document.removeEventListener('pointerout',cancel)
  }
}
