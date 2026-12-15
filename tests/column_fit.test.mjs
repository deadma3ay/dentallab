import { test } from 'node:test'
import assert from 'node:assert/strict'
import { fitColumns } from '../src/column-fit.js'

test('auto widths share the available pixels, control and manual widths stay exact',()=>{
  const keys=['Работа','Кол-во','Клиника','Срок','Цена','Действия','Дата','Врач','Статус','Контакты','Наряд','Операция']
  const all=keys.map((label,i)=>({label,heading:label.length*8,content:i%3===0?300:80,controls:i%4===0?90:0}))
  for (let n=1;n<=all.length;n++) for (const available of [320,760,880,940,1024,1136,1456,1920]) {
    const visible=all.slice(0,n).reverse()
    for (const locked of [0,1,n]) {
      const manual=c=>visible.indexOf(c)<locked?173:null
      const {size,widths}=fitColumns(visible,available,manual,true)
      assert.equal([...widths.values()].reduce((sum,w)=>sum+w,0),size)
      if (locked<n) assert.ok(size>=available)
      if (available>=1456&&locked<2&&locked<n) assert.equal(size,available)
      for (const col of visible) {
        const width=widths.get(col)
        assert.ok(Number.isInteger(width)&&width>=64)
        if (manual(col)) assert.equal(width,173)
        else assert.ok(width>=col.controls+16)
      }
    }
  }
})

test('space for longer descriptions is not distributed to a narrow icon column',()=>{
  const columns=[{label:'Материал',heading:72,content:310},{label:'Действия',heading:0,content:0,controls:36}]
  const {size,widths}=fitColumns(columns,1180,()=>null,false)
  assert.equal(size,1180)
  assert.equal(widths.get(columns[1]),64)
  assert.equal(widths.get(columns[0]),1116)
})
