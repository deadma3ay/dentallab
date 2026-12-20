// Measure a bounded sample. Keep only pixel widths in memory, never row values.
export function measureColumns(table,columns) {
  const context=document.createElement('canvas').getContext('2d')
  if (!context) return
  const font=getComputedStyle(table)
  context.font=font.fontSize+' '+font.fontFamily
  const widths=new Map()
  function textWidth(text) {
    const sample=text.slice(0,90)
    if (!widths.has(sample)) widths.set(sample,Math.ceil(context.measureText(sample).width))
    return widths.get(sample)
  }
  for (const column of columns) {
    const {cell,label}=column
    const silent=!!cell.querySelector('.sr-only')
    column.heading=silent?0:textWidth(label)+8+(cell.querySelector('button svg')?24:0)
    column.content=0
    column.controls=0
  }
  const rows=table.tBodies[0]?.rows
  for (let i=0;i<Math.min(rows?.length??0,32);i++) {
    const row=rows[i]
    if (row.cells.length!==columns.length&&row.cells.length!==columns.length+1) continue
    for (const cell of row.cells) {
      if (cell.hasAttribute('data-column-settings-cell')) continue
      const col=columns[Number(cell.dataset.columnSource)-1]??columns[cell.cellIndex]
      if (!col||cell.colSpan!==1) continue
      const text=cell.textContent.trim()
      const length=textWidth(text)
      const amount=text.match(/[\d \u00a0\u202f]+,\d\d\s*₽/)
      if (amount) col.controls=Math.max(col.controls,Math.min(156,textWidth(amount[0].trim())+14))
      col.content=Math.max(col.content,Math.min(length,340))
      if (cell.querySelector('input:not([type=hidden]),textarea,select')) col.controls=Math.max(col.controls,108)
      if (cell.querySelector('[aria-haspopup=menu]')) col.controls=Math.max(col.controls,36)
      const progress=cell.querySelector('[data-order-progress]')
      if (progress) {
        // Account for both icons, gaps, padding and border, excluding any hints below.
        const pill=textWidth(progress.textContent)+66
        col.controls=Math.max(col.controls,Math.min(150,pill))
        col.content=Math.max(col.content,pill)
      }
    }
  }
}

export const numericColumn=label=>/^(Цена|Сумма|Всего|Итого|Долг|Оплачено|Остаток|К оплате|Стоимость|Начислено|Скидка|Тариф|Количество|Кол-во|На складе|В резерве|Доступно|Минимум|Заблокировано)(?:$|[ ,])/i.test(label)

function limits(col,edge,menu) {
  const {label,heading=0,content=0,controls=0}=col
  const fixed=/^(Действия|Ед\.?|Ед\. изм\.|Зубы|Оттенок|Кол-во|№)$/.test(label)
  const date=/^(Дата|Создан|Срок|Годен до)/.test(label)
  const number=numericColumn(label)
  const padding=16+edge*12
  const minText=fixed?34:date?76:number?Math.min(96,content):64
  const min=Math.max(64,padding+Math.max(controls,minText,Math.min(heading,110)+menu))
  const ideal=Math.max(min,padding+Math.max(heading+menu,content+(fixed?0:6)))
  return {min,ideal,weight:fixed||date?0:number?1:Math.max(2,Math.min(6,ideal/48))}
}

// Manual columns are exact pixels. Share the remaining space between the
// readable minimum and the natural width. Long text gets most of the surplus.
export function fitColumns(visible,available,manual,menu) {
  const result=new Map(),free=[]
  let space=available
  for (const [i,col] of visible.entries()) {
    const width=manual(col)
    if (width) {
      result.set(col,width)
      space-=width
    } else {
      const last=i===visible.length-1
      free.push({col,...limits(col,Number(i===0)+Number(last),last&&menu?26:0)})
    }
  }
  const total=key=>free.reduce((n,c)=>n+c[key],0)
  const min=total('min'),ideal=total('ideal'),weight=total('weight')
  const ratio=Math.max(0,Math.min(1,(space-min)/Math.max(1,ideal-min)))
  const extra=Math.max(0,space-ideal)
  let used=0
  for (const c of free) {
    const next=used+c.min+ratio*(c.ideal-c.min)+extra*(weight?c.weight/weight:1/free.length)
    result.set(c.col,Math.round(next)-Math.round(used))
    used=next
  }
  return {widths:result,size:available-space+Math.round(used)}
}
