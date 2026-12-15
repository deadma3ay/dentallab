export const explicitQuantity=kind=>kind==='repair'||kind==='kit'
export const contentLabel=kind=>kind==='kit'?'Состав комплекта':'Что отремонтировать'
export const quantity=w=>explicitQuantity(w.kind)?Number(w.quantity)||0:w.kind==='model'?1:w.teeth.length
export const quantityLabel=unit=>'Количество по тарифу'+(unit?', '+unit:'')
export const groupHint='Зубы указываются для описания. Цена и расход зависят от количества по тарифу. Для отдельной выдачи добавьте ещё одну строку.'

// Old drafts stored the default «1» (or an empty bridge count) even when
// the formula supplied the quantity. Preserve larger quantities on resume.
export function toothQuantity(kind,selected,count,manual=Number(count)>1) {
  const byTeeth=selected>0&&(kind==='single'||kind==='bridge')
  const automatic=byTeeth&&!manual
  const quantity=automatic?selected:Number(count)
  const mismatch=byTeeth&&Number.isInteger(quantity)&&quantity>0&&quantity!==selected
  return {byTeeth,automatic,quantity,partial:mismatch&&selected<quantity,excess:mismatch&&selected>quantity}
}
