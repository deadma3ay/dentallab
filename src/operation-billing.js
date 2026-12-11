export const operationUnitOptions = [
  ['minute','За минуту'],['hour','За час'],['piece','За штуку'],
  ['gram','За грамм'],['ml','За миллилитр'],['fixed','За операцию'],
]

const units = {piece:'шт.',gram:'г',ml:'мл'}
const quantityFormat = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})

export function operationRateUnit(operation) {
  const unit=operation.billing_unit
  return units[unit]??({hour:'ч',fixed:'операцию'}[unit]??'мин')
}

export function operationQuantityLabel(operation) {
  const {billing_unit:unit,minutes}=operation
  if (unit==='hour') return Math.floor(minutes/60)+' ч '+minutes%60+' мин'
  if (unit==='fixed') return '1 операция'
  if (units[unit]) return quantityFormat.format(Number(operation.billing_quantity)/1000)+' '+units[unit]
  return minutes+' мин'
}

export function operationAmount(operation) {
  return operation.included?0:Number(operation.billing_amount??operation.minutes*operation.rate)
}
