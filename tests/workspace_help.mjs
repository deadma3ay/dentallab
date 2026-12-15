import assert from 'node:assert/strict'
import { helpTopics, findTopics, journalShortcut } from '../src/help.js'

const pilot={journal:true,piecework:true}
const owner={role:'owner',...pilot}
const admin={role:'administrator',journal:true}
const tech={role:'technician',piecework:true}
const controller={role:'controller'}
const courier={role:'courier'}
const buyer={role:'purchaser'}
const warehouse={role:'storekeeper'}
const accountant={role:'accountant'}
const doctor={role:'clinic',clinic_doctor_id:'1'}
const top=(user,term)=>findTopics(helpTopics(user),term,'journal')[0]?.href
const office={role:'administrator'}
const questions=[
  [admin,'кто делает наряд','#/journal','этап и техник'],
  [office,'Кто выполняет заказ?','#/orders','Исполнители'],
  [office,'Кто какой заказ выполняет?','#/orders','Исполнители'],
  [admin,'кто какой наряд делает','#/journal','этап и техник'],
  [admin,'как удалить наряд','#/journal','необратимо'],
  [owner,'ошиблись в наряде','#/journal','Отменить наряд'],
  [owner,'как удалить ошибочно созданный наряд','#/journal','необратимо'],
  [office,'почему наряд нельзя удалить если по ошибке сделали','#/orders','необратимо'],
  [admin,'как выдать часть наряда','#/journal','переданные изделия'],
  [office,'что значит запросить исходные данные','#/orders','Отправить запрос'],
  [office,'зачем кнопка запроса данных','#/orders','Отправить запрос'],
  [office,'И что за кнопка запроса данных? Что она делает?','#/orders','Отправить запрос'],
  [office,'а каталог для чего','#/catalog','Новый наряд'],
  [tech,'забыл включить таймер','#/production','Внести вручную'],
  [tech,'работа без таймера','#/production','Завершить операцию'],
  [buyer,'не хватает материала','#/purchases','Как рассчитано'],
  [owner,'какая поставка опаздывает','#/purchases','позже срока'],
  [warehouse,'привезли меньше','#/purchases','накладной'],
  [doctor,'где скачать счёт','#/documents','PDF'],
  [admin,'прайс','#/catalog','В наряд'],
  [office,'каталог','#/catalog','Новый наряд']
]
for (const [user,q,path,detail] of questions) {
  const first=findTopics(helpTopics(user),q,'journal')[0]
  assert.equal(first?.href,path,q)
  assert.ok(first.description.includes(detail),q)
}
for (const [user,q] of [[doctor,'удалить наряд'],[admin,'запросить исходные данные'],[office,'выдать часть наряда'],
  [tech,'прайс'],[admin,'включить таймер'],[buyer,'привезли меньше'],[warehouse,'поставщик'],[admin,'как']]) {
  assert.equal(top(user,q),undefined,q)
}
assert.equal(journalShortcut(admin,'удалить наряд'),null)
assert.equal(findTopics(helpTopics(owner),'','journal').some(item=>item.trigger),false)

for (const user of [owner,admin]) {
  for (const q of ['Заказчик','заказчика','где теперь заказчики',' КЛИНИКИ ']) assert.equal(top(user,q),'#/clinics',q)
  for (const q of ['технаряд','Печать задания','тех-наряд','как мне распечатать технаряды']) assert.equal(top(user,q),'#/journal?select=print',q)
}
for (const user of [owner,tech]) assert.equal(top(user,'оплата труда'),'#/piecework')
assert.equal(top(owner,'ведомость'),'#/logistics/routes')
assert.equal(journalShortcut(owner,'ВЕДОМОСТЬ').href,'#/logistics/routes')
assert.equal(journalShortcut(admin,'ТЕХ-НАРЯД').href,'#/journal?select=print')
assert.equal(journalShortcut(admin,'оплата труда'),null)
assert.equal(journalShortcut(admin,'технаряд 207'),null)
assert.equal(journalShortcut(owner,'Белая линия'),null)
assert.equal(top(courier,'ведомость'),'#/logistics')
assert.equal(top(accountant,'сверка расчётов'),'#/finance/reconciliation')
assert.equal(top(warehouse,'приемка'),'#/purchases')
assert.equal(top(controller,'ОТК'),'#/quality')
assert.equal(top(buyer,'поставщик'),'#/suppliers')
assert.equal(top({role:'administrator'},'технаряд'),'#/documents?kind=work_order')
assert.equal(top({role:'technician'},'оплата труда'),undefined)
assert.equal(top(doctor,'вызвать курьера'),undefined)
assert.equal(top({...doctor,standalone_pickup:true},'вызвать курьера'),'#/logistics/new')
assert.equal(top(owner,'неизвестный термин'),undefined)

const allowed=[
  [admin,'journal catalog clinics documents logistics messages'],
  [office,'orders catalog clinics documents logistics messages'],
  [tech,'production piecework'],[courier,'logistics'],[buyer,'stock purchases suppliers'],
  [controller,'quality'],
  [warehouse,'stock purchases'],[accountant,'finance'],[doctor,'orders documents logistics messages'],
  [{role:'unknown'},'']
]
for (const [user,sections] of allowed) {
  const links=helpTopics(user)
  const permitted=new Set([...sections.split(' '),'notifications','support'])
  for (const {href} of links) assert.ok(permitted.has(href.split(/[/?]/)[1]),user.role+' '+href)
  assert.ok(links.every(t=>t.href.startsWith('#/')))
  assert.equal(new Set(links.map(t=>t.title)).size,links.length)
  if (user!==tech) assert.equal(top(user,'оплата труда'),undefined)
  if (user!==courier) assert.equal(top(user,'ведомость'),undefined)
  if (user.role!=='administrator') assert.equal(top(user,'заказчик'),undefined)
}
for (const u of [{role:'owner'},{role:'administrator'}]) {
  assert.ok(!helpTopics(u).some(({href})=>href.startsWith('#/journal')||href.startsWith('#/piecework')||href==='#/settings/import'))
}
assert.equal(findTopics(helpTopics(owner),'','stock')[0].href,'#/stock')
console.log('Help OK.',questions.length,'task queries, legacy terms, journal shortcuts, pilot and pickup switches, no cross-role links.')
