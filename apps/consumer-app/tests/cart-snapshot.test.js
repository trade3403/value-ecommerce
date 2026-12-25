import test from 'node:test'
import assert from 'node:assert/strict'
import { adaptCartSnapshot } from '../src/utils/cart-snapshot-map.js'

test('real cart rows keep store name, cover and selected goods total', () => {
  const snapshot = adaptCartSnapshot({
    items: [{
      id: '6',
      product_id: '600122',
      sku_id: '1',
      store_id: '600049',
      store_name: '8181流程店-中心店',
      name: '2',
      spec_label: '22',
      price: '22.00',
      quantity: 1,
      selected: true,
      available: true,
      cover_url: '/api/app/v1/products/600122/cover',
    }],
    total: '1',
    page: 1,
    page_size: 100,
  })
  assert.equal(snapshot.groups[0].store_name, '8181流程店-中心店')
  assert.equal(snapshot.groups[0].items[0].cover_url, '/api/app/v1/products/600122/cover')
  assert.equal(snapshot.summary.display_total, '¥ 22.00')
  assert.equal(snapshot.summary.selected_count, 1)
})

test('real cart total stays blank when a selected price is missing', () => {
  const snapshot = adaptCartSnapshot({
    items: [{
      id: '7',
      store_id: '600049',
      name: '下架商品',
      price: null,
      quantity: 1,
      selected: true,
    }],
  })
  assert.equal(snapshot.groups[0].store_name, '门店 600049')
  assert.equal(snapshot.summary.display_total, '¥ —')
})
