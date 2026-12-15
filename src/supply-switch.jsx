import { RegisterSwitch } from './register-switch'
import { Boxes, Building2, ShoppingBasket } from 'lucide-react'
import { supplyRoute } from './supply-search'

const sections=[
  ['stock','Склад',Boxes],
  ['suppliers','Поставщики',Building2],
  ['purchases','Закупки',ShoppingBasket]
]

export function SupplySwitch({active,params,role}) {
  // Save each register's own search without nesting return URLs on every switch.
  const stock=new URLSearchParams(active==='stock'?params:params.get('stock')||'')
  const supplierQuery=params.get(active==='suppliers'?'q':'supplierQ')
  stock.delete('supplierQ')
  const routes={
    stock:supplyRoute('#/stock',stock,{supplierQ:supplierQuery}),
    suppliers:supplyRoute('#/suppliers',undefined,{stock:stock.toString(),q:supplierQuery}),
    purchases:supplyRoute('#/purchases',undefined,{stock:stock.toString(),supplierQ:supplierQuery})
  }
  routes[active]=supplyRoute('#/'+active,params)
  return <RegisterSwitch label="Разделы склада" active={active} routes={routes}
    sections={sections.filter(([key])=>key!=='suppliers'||role!=='storekeeper')} />
}
