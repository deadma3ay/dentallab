import { RegisterSwitch } from './register-switch'
import { Boxes, Building2, ShoppingBasket } from 'lucide-react'
import { replaceSupplyRoute, supplyRoute } from './supply-search'

const sections=[
  ['stock','Склад',Boxes],
  ['suppliers','Поставщики',Building2],
  ['purchases','Закупки',ShoppingBasket]
]

export function SupplySwitch({active,params,role}) {
  // Keep the search and filters of each tab in one flat set of return parameters.
  const stock=new URLSearchParams(active==='stock'?params:params.get('stock')||'')
  const shared={}
  for (const key of ['supplierQ','auto','mail','batch_q','batch_status','batch_invoice','review']) {
    shared[key]=params.get(key)??stock.get(key)
    stock.delete(key)
  }
  if (active==='suppliers') shared.supplierQ=params.get('q')
  const {supplierQ,...other}=shared
  const routes={
    stock:supplyRoute('#/stock',stock,shared),
    suppliers:supplyRoute('#/suppliers',undefined,{...other,stock:stock.toString(),q:supplierQ}),
    purchases:supplyRoute('#/purchases',undefined,{...shared,stock:stock.toString()})
  }
  routes[active]=supplyRoute('#/'+active,params)
  return <RegisterSwitch label="Разделы склада" active={active} routes={routes} onSelect={replaceSupplyRoute}
    sections={sections.filter(([key])=>key!=='suppliers'||role!=='storekeeper')} />
}
