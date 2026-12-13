import { quantity } from './work-kinds'
export const workTotal = item => item.quantity*item.unit_price+Number(item.price_adjustment||0)
export const percentText = bp => (Math.abs(bp)/100).toLocaleString('ru-RU',{maximumFractionDigits:2})+'%'
export const ruleText = bp => bp ? (bp>0?'Надбавка ':'Скидка ')+percentText(bp) : 'Без корректировки'

export function percentValue(value) {
  const match=String(value).trim().match(/^(\d{1,6})(?:[,.](\d{1,2}))?$/)
  return match?Number(match[1])*100+Number((match[2]||'').padEnd(2,'0')):null
}

export function oneTimeCents(value) {
  const match=String(value).trim().match(/^(\d{1,8})(?:[,.](\d{1,2}))?$/)
  if (!match) return null
  const cents=Number(match[1])*100+Number((match[2]||'').padEnd(2,'0'))
  return cents<=1000000000?cents:null
}

// Never apply a saved decision to another tooth, bridge, doctor or tariff.
export function priceTargets(work) {
  if (work.kind==='single') return work.teeth.map(t=>['single:'+t,'Зуб '+t])
  const qty=quantity(work)
  if (!qty||work.kind==='bridge'&&qty<2) return []
  return [[work.kind+':'+work.teeth.join(',')+':'+qty,
    {bridge:'Мост',kit:'Комплект',repair:'Ремонт',model:'Модель'}[work.kind]]]
}

// Every form distributes the same rounded adjustment, in production unit order.
export function distributeAdjustment(shares,bp) {
  let fractions=0,invalid=''
  for (const row of shares) {
    const scaled=row.base*Math.abs(bp)
    row.change=Math.floor(scaled/10000)
    row.remainder=scaled%10000
    fractions+=row.remainder
  }
  const extra=Math.floor((fractions+5000)/10000)
  shares.sort((a,b)=>b.remainder-a.remainder||a.number-b.number).forEach((row,i)=>{
    row.change=(row.change+Number(i<extra))*Math.sign(bp)
    if (row.base+row.change<=0) invalid='Скидка обнуляет изделие. Уменьшите процент или укажите основание бесплатной работы.'
  })
  return invalid
}

// Mirror journalAllocate. The server independently checks the rule, permissions,
// version, and every kopeck before creating production work or reserving stock.
export function estimate(works,rates,free=()=>false,override=null) {
  const policy=rates[works[0].catalog_id]
  const bp=override??policy.clinic_bp
  const lines=works.map(()=>({amount:0,units:[]}))
  let subtotal=0,eligible=0,invalid=''
  const shares=[]
  const units=[]
  works.forEach((w,index)=>{
    const rate=rates[w.catalog_id]
    const qty=w.kind==='single'?1:quantity(w)
    const targets=priceTargets(w)
    const prices=new Map((w.one_time||[]).map(entry=>[entry.target,entry]))
    if (prices.size&&(free(index)||!rate.can_override||[...prices.values()].some(entry=>
      entry.version!==rate.version||!targets.some(([key])=>key===entry.target)||!oneTimeCents(entry.price)))) {
      invalid='Проверьте разовые цены. Изменились условия или состав работы.'
    }
    for (const [i,[key]] of targets.entries()) {
      const entry=prices.get(key)
      const custom=entry?.version===rate.version&&rate.can_override?oneTimeCents(entry.price):null
      const base=free(index)?0:(custom||rate.base_price)*qty
      const row={number:units.length+1,base,custom,change:0,tooth:w.kind==='single'?w.teeth[i]:null}
      units.push(row)
      subtotal+=base
      lines[index].units.push(row)
      if (custom||!rate.eligible||!base) continue
      eligible+=base
      if (rate.base_price*(10000+bp)>10000000000000) {
        invalid='После надбавки цена превышает 10 000 000 ₽ за единицу.'
        continue
      }
      shares.push(row)
    }
  })
  invalid=distributeAdjustment(shares,bp)||invalid
  for (const line of lines) line.amount=line.units.reduce((sum,row)=>sum+row.base+row.change,0)
  const amount=lines.reduce((sum,line)=>sum+line.amount,0)
  if (amount>10000000000) invalid='Сумма наряда превышает допустимый предел.'
  return {subtotal,eligible,amount,change:amount-subtotal,bp,lines,invalid,units}
}
