import { quantity } from './work-kinds'
export const workTotal = item => item.quantity*item.unit_price+Number(item.price_adjustment||0)
export const percentText = bp => (Math.abs(bp)/100).toLocaleString('ru-RU',{maximumFractionDigits:2})+'%'
export const ruleText = bp => bp ? (bp>0?'Надбавка ':'Скидка ')+percentText(bp) : 'Без корректировки'

export function percentValue(value) {
  const match=String(value).trim().match(/^(\d{1,6})(?:[,.](\d{1,2}))?$/)
  return match?Number(match[1])*100+Number((match[2]||'').padEnd(2,'0')):null
}

// Mirror journalAllocate. The server independently checks the rule, permissions,
// version, and every kopeck before creating production work or reserving stock.
export function estimate(works,rates,free=()=>false,override=null) {
  const policy=rates[works[0].catalog_id]
  const bp=override??policy.clinic_bp
  const lines=works.map(()=>({amount:0,units:[]}))
  let subtotal=0,eligible=0,fractions=0,invalid=''
  const shares=[]
  const units=[]
  works.forEach((w,index)=>{
    const rate=rates[w.catalog_id]
    const count=w.kind==='single'?w.teeth.length:1
    const base=free(index)?0:rate.base_price*(w.kind==='single'?1:quantity(w))
    for (let i=0;i<count;i++) {
      const row={number:units.length+1,base,change:0,tooth:w.kind==='single'?w.teeth[i]:null}
      units.push(row)
      subtotal+=base
      lines[index].units.push(row)
      if (!rate.eligible||!base) continue
      eligible+=base
      if (rate.base_price*(10000+bp)>10000000000000) {
        invalid='После надбавки цена превышает 10 000 000 ₽ за единицу.'
        continue
      }
      const scaled=base*Math.abs(bp)
      row.change=Math.floor(scaled/10000)
      row.remainder=scaled%10000
      fractions+=row.remainder
      shares.push(row)
    }
  })
  const extra=Math.floor((fractions+5000)/10000)
  shares.sort((a,b)=>b.remainder-a.remainder||a.number-b.number).forEach((row,i)=>{
    row.change=(row.change+Number(i<extra))*Math.sign(bp)
    if (row.base+row.change<=0) invalid='Скидка обнуляет изделие. Уменьшите процент или укажите основание бесплатной работы.'
  })
  for (const line of lines) line.amount=line.units.reduce((sum,row)=>sum+row.base+row.change,0)
  const amount=lines.reduce((sum,line)=>sum+line.amount,0)
  if (amount>10000000000) invalid='Сумма наряда превышает допустимый предел.'
  return {subtotal,eligible,amount,change:amount-subtotal,bp,lines,invalid,units}
}
