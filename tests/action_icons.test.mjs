import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createElement as h, createRef } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { ArrowLeft, ChartNoAxesColumn, Factory, Link2, PackageCheck, Save, X } from 'lucide-react'
import { actionContent } from '../src/components/ui/action-icons.ts'

test('links stay a single anchor with their props and ref for Radix Slot',()=>{
  for (const [label,Icon] of [['Выручка и затраты',ChartNoAxesColumn],['Загрузка производства',Factory]]) {
    const ref=createRef(),onClick=()=>{}
    const anchor=h('a',{href:'#/target',ref,onClick,'aria-label':'Раздел'},label)
    const result=actionContent(anchor,true,false)
    assert.equal(result.type,'a')
    assert.equal(result.props.href,'#/target')
    assert.equal(result.props.ref,ref)
    assert.equal(result.props.onClick,onClick)
    assert.equal(result.props['aria-label'],'Раздел')
    assert.equal(result.props.children[0].type,Icon)
    assert.equal(result.props.children[1],label)
    assert.equal(renderToStaticMarkup(result).match(/<svg /g)?.length,1)
  }
})

test('plain and dynamic commands have a decorative icon and keep their original text',()=>{
  for (const [label,Icon] of [['Назад',ArrowLeft],['Отмена',X],['Сохранить',Save],
    ['Связать с нарядом',Link2],[['Выдать · ',2],PackageCheck]]) {
    const [icon,content]=actionContent(label,false,false).props.children
    assert.equal(icon.type,Icon)
    assert.equal(icon.props['aria-hidden'],true)
    assert.equal(content,label)
  }
})

test('existing icons, numeric controls and non-anchor slots are untouched',()=>{
  for (const value of [11,'01.02.2027','…',null,h(X),[h(X),'Отмена'],h('span',{},h(X),'Назад')])
    assert.equal(actionContent(value,false,false),value)
  for (const child of [h('a',{href:'#/'},h(ArrowLeft),'Назад'),h('div',{},'Выбрать')])
    assert.equal(actionContent(child,true,false),child)
})
