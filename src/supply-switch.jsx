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
  return <nav aria-label="Разделы склада" className="supply-switch inline-flex max-w-full items-stretch rounded-lg bg-secondary p-1">
    {sections.map(([key,title,Icon])=>key==='suppliers'&&role==='storekeeper'?null:
      <a key={key} href={active===key?supplyRoute('#/'+key,params):routes[key]} aria-current={active===key?'page':undefined}
        className="inline-flex min-h-9 items-center justify-center gap-2 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground aria-[current=page]:bg-white aria-[current=page]:text-primary aria-[current=page]:shadow-sm max-lg:min-h-11 max-sm:px-2 max-[380px]:px-1.5">
        <Icon className="size-4 shrink-0 max-sm:hidden" aria-hidden="true"/>{title}
      </a>)}
  </nav>
}
