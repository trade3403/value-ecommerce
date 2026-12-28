import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const listPage = readFileSync(new URL('../src/components/FoodOrderPage.vue', import.meta.url), 'utf8')
const detailPage = readFileSync(new URL('../src/components/FoodBrandDetailPage.vue', import.meta.url), 'utf8')
const listCss = readFileSync(new URL('../src/components/food-order-page.css', import.meta.url), 'utf8')
const ops = readFileSync(new URL('../../../services/backend/src/app/FoodBrandOps.php', import.meta.url), 'utf8')

test('food list keeps original categories and view-menu action', () => {
  assert.match(listPage, /label: '全部'/)
  assert.match(listPage, /label: '汉堡'/)
  assert.match(listPage, /label: '咖啡'/)
  assert.match(listPage, /label: '轻食'/)
  assert.match(listPage, /label: '面食'/)
  assert.match(listPage, />\s*查看菜单/)
  assert.equal(listPage.includes('品牌详情'), false)
})

test('food list reads published covers and menu prices', () => {
  assert.match(listPage, /function storeCover/)
  assert.match(listPage, /cover_object_key/)
  assert.match(listPage, /static\\\/\(\?:home\|food\)/)
  assert.match(ops, /cover_url/)
  assert.match(ops, /min_price_cents/)
  assert.match(ops, /food_menu_items m/)
  assert.match(ops, /多样选择 · 轻松点餐/)
  assert.equal(ops.includes('可点餐下单'), false)
})

test('food detail shows menu, login gate and intent confirm without fake payment', () => {
  assert.match(detailPage, /cover_src/)
  assert.match(detailPage, /needsConsumerLogin/)
  assert.match(detailPage, /ConsumerConfirmDialog/)
  assert.match(detailPage, /不会直接扣款/)
  assert.match(detailPage, /请先选择菜品/)
  assert.equal(detailPage.includes('支付成功'), false)
})

test('food tap targets keep a 48px floor', () => {
  assert.match(listCss, /\.fo-search-btn[\s\S]*min-height:\s*48px/)
  assert.match(listCss, /\.fo-categories[\s\S]*grid-template-columns:\s*repeat\(5/)
  assert.match(listCss, /\.fo-category[\s\S]*min-height:\s*48px/)
  assert.match(listCss, /\.fo-menu[\s\S]*min-height:\s*48px/)
  assert.match(listCss, /\.fo-retry[\s\S]*min-height:\s*max\(calc\(var\(--or\) \* 72\), 48px\)/)
})

test('food detail keeps confirm dialog buttons readable', () => {
  const detailCss = readFileSync(new URL('../src/components/b16-detail-page.css', import.meta.url), 'utf8')
  assert.match(detailCss, /:deep\(\.ve-confirm-ok\)/)
  assert.match(detailCss, /:deep\(\.ve-confirm-button\)[\s\S]*min-height:\s*48px/)
})
