export const explicitQuantity=kind=>kind==='repair'||kind==='kit'
export const contentLabel=kind=>kind==='kit'?'Состав комплекта':'Что отремонтировать'
export const quantity=w=>explicitQuantity(w.kind)?Number(w.quantity)||0:w.kind==='model'?1:w.teeth.length
export const quantityLabel=unit=>'Количество по тарифу'+(unit?', '+unit:'')
export const groupHint='Зубы указываются для описания. Цена и расход зависят от количества по тарифу. Для отдельной выдачи добавьте ещё одну строку.'
