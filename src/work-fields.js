export const fieldNames={shade:'Оттенок',material:'Материал',implant_system:'Система импланта'}

export function workFields(item,kind=item?.journal_kind) {
  const standard=kind==='model'?'hidden':['single','bridge'].includes(kind)?'required':'optional'
  return {
    shade:item?.shade_rule&&item.shade_rule!=='auto'?item.shade_rule:standard,
    material:item?.material_rule||'optional',
    implant_system:item?.implant_required?'required':item?.implant_hidden?'hidden':'optional',
  }
}

export function neededFields(item,kind=item?.journal_kind,filled={}) {
  const parts=['single','bridge'].includes(kind)&&!filled.teeth?['зубы FDI']:[]
  for (const [key,mode] of Object.entries(workFields(item,kind))) {
    if (mode==='required'&&!(key==='material'&&item?.material)&&!filled[key]?.trim()) parts.push(key==='implant_system'?'систему импланта':fieldNames[key].toLowerCase())
  }
  return parts
}

// A restored draft can contain values that can no longer be submitted.
// Keep them visible until the user explicitly resolves the conflict.
export function workParameters(work,rates) {
  const item=rates?.[work.item?.id]||work.item
  const rules=workFields(item,work.kind)
  const retired=Object.keys(rules).filter(key=>work[key]?.trim()&&(rules[key]==='hidden'||
    (key==='material'&&item?.material&&work.material!==item.material)))
  if (work.requires_implant&&rules.implant_system!=='hidden') rules.implant_system='required'
  return {item,rules,retired}
}
