import assert from 'node:assert/strict'
import { test } from 'node:test'
import { extractRequisites } from '../src/requisites.js'

test('extracts IDs, address, bank and contacts from a Russian requisites card', () => {
  const result=extractRequisites([
    'ООО «Проверка»', 'ИНН: 7701 234 560 / КПП: 770101001', 'ОГРН: 1234567890123',
    'Юридический адрес: Тестовая улица, 10', 'Адрес доставки: Другая улица, 20',
    'Банк: Тестовый банк', 'БИК: 044525225', 'р/с: 40702810000000000001', 'к/с: 30101810000000000001',
    'Телефон: +7 900 000-00-00', 'Email: fixture@example.test',
    'Почтовый адрес: Тестовая улица, 11', 'ФИО подписанта: Тестовый Сотрудник', 'Должность: Директор',
  ].join('\n'))
  assert.deepEqual(result,{
    name:'ООО «Проверка»',legal_name:'ООО «Проверка»',inn:'7701234560',kpp:'770101001',
    ogrn:'1234567890123',bik:'044525225',bank_account:'40702810000000000001',correspondent_account:'30101810000000000001',
    address:'Тестовая улица, 10',delivery_address:'Другая улица, 20',bank_name:'Тестовый банк',
    mailing_address:'Тестовая улица, 11',phone:'+7 900 000-00-00',email:'fixture@example.test',
    signer_name:'Тестовый Сотрудник',signer_position:'Директор',signer_authority:'',
  })
})

test('never substitutes an unrelated number or incomplete identifier', () => {
  const result=extractRequisites('ИНН: 123\nКПП: 12345\nКорр. счёт: 30101810000000000001')
  assert.equal(result.inn,'')
  assert.equal(result.kpp,'')
  assert.equal(result.bank_account,'')
})
