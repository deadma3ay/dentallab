import { Field } from './ui'

export function StockLotFields({ suffix='',unit,unitCost }) {
  return <div className="form-grid">
    <Field label="Партия поставщика" name={'lot'+suffix} maxLength={80} />
    <Field label="Годен до" name={'expires_on'+suffix} type="date" />
    {unit&&<Field label={'Закупочная цена за '+unit+', ₽'} name={'unit_cost'+suffix} defaultValue={unitCost} inputMode="decimal" />}
  </div>
}
