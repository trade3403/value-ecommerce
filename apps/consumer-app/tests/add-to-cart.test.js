import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { addCatalogProductToCart } from '../src/utils/add-to-cart.js'
import { setConsumerToken, clearConsumerToken } from '../src/api/client.js'

const TOKEN = 'c'.repeat(64)

function installUni(handler) {
  const store = new Map()
  globalThis.uni = {
    getStorageSync: (key) => store.get(key) || '',
    setStorageSync: (key, value) => { store.set(key, value) },
    removeStorageSync: (key) => { store.delete(key) },
    request(options) {
      handler(options)
    },
  }
  return store
}

test('mall and search no longer claim the cart API is missing', () => {
  const mall = readFileSync(new URL('../src/components/MallPage.vue', import.meta.url), 'utf8')
  const search = readFileSync(new URL('../src/components/SearchPage.vue', import.meta.url), 'utf8')
  const home = readFileSync(new URL('../src/pages/home/index.vue', import.meta.url), 'utf8')
  assert.equal(mall.includes('购物车接口尚未接入'), false)
  assert.equal(search.includes('购物车接口尚未接入'), false)
  assert.match(mall, /runCatalogAddToCart/)
  assert.match(search, /runCatalogAddToCart/)
  assert.match(home, /runCatalogAddToCart/)
  assert.match(home, /加入购物车/)
})

test('single-SKU catalog add writes the real cart item', async () => {
  const calls = []
  installUni((options) => {
    calls.push({ url: options.url, method: options.method, data: options.data })
    if (options.url === '/api/app/v1/products/994039') {
      options.success({
        statusCode: 200,
        data: { data: { id: '994039', skus: [{ id: '994041', store_id: '600049' }] } },
      })
      return
    }
    if (options.url.startsWith('/api/app/v1/cart?')) {
      options.success({ statusCode: 200, data: { data: { items: [], total: 0, page: 1, page_size: 100 } } })
      return
    }
    if (options.url === '/api/app/v1/cart/items') {
      options.success({
        statusCode: 200,
        data: { data: { id: '88', sku_id: '994041', store_id: '600049', quantity: 1 } },
      })
      return
    }
    options.success({ statusCode: 404, data: { code: 'NOT_FOUND' } })
  })
  setConsumerToken(TOKEN)
  const result = await addCatalogProductToCart({ id: '994039', name: '有线头戴耳机' })
  assert.equal(result.ok, true)
  assert.deepEqual(calls.map((row) => row.url), [
    '/api/app/v1/products/994039',
    '/api/app/v1/cart?page=1&page_size=100',
    '/api/app/v1/cart/items',
  ])
  assert.deepEqual(calls[2].data, {
    sku_id: '994041',
    store_id: '600049',
    quantity: 1,
    selected: true,
  })
  clearConsumerToken()
})

test('existing cart SKU increases quantity instead of resetting to 1', async () => {
  const calls = []
  installUni((options) => {
    calls.push({ url: options.url, method: options.method, data: options.data })
    if (options.url === '/api/app/v1/products/994039') {
      options.success({
        statusCode: 200,
        data: { data: { id: '994039', skus: [{ id: '994041', store_id: '600049' }] } },
      })
      return
    }
    if (options.url.startsWith('/api/app/v1/cart?')) {
      options.success({
        statusCode: 200,
        data: { data: { items: [{ id: '88', sku_id: '994041', store_id: '600049', quantity: 2 }], total: 1 } },
      })
      return
    }
    if (options.url === '/api/app/v1/cart/items/88') {
      options.success({
        statusCode: 200,
        data: { data: { id: '88', sku_id: '994041', store_id: '600049', quantity: 3 } },
      })
      return
    }
    options.success({ statusCode: 404, data: { code: 'NOT_FOUND' } })
  })
  setConsumerToken(TOKEN)
  const result = await addCatalogProductToCart({ id: '994039' })
  assert.equal(result.ok, true)
  assert.equal(calls[2].method, 'PATCH')
  assert.deepEqual(calls[2].data, { quantity: 3 })
  clearConsumerToken()
})
