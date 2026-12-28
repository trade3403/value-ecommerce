import test from 'node:test'
import assert from 'node:assert/strict'
import { adaptProductReviews } from '../src/utils/product-reviews-map.js'

test('real review rows map to the consumer review card fields', () => {
  const mapped = adaptProductReviews('600126', {
    items: [{
      id: '9',
      product_rating: '5',
      service_rating: '4',
      review_text: '包装完整',
      published_at: '2026-12-21 08:00:00',
    }],
    page: 1,
    page_size: 10,
    total: 1,
  })
  assert.equal(mapped.query_ok, true)
  assert.equal(mapped.items[0].nickname, '匿名用户')
  assert.equal(mapped.items[0].rating, 5)
  assert.equal(mapped.items[0].content, '包装完整')
  assert.equal(mapped.items[0].display_date, '2026-12-21')
  assert.equal(mapped.summary.total_label, '1条评价')
  assert.equal(mapped.has_more, false)
})

test('review dates after 16:00 UTC roll to the next Beijing day', () => {
  const mapped = adaptProductReviews('600126', {
    items: [{
      id: '10',
      product_rating: '5',
      review_text: '隔日评价',
      published_at: '2026-12-21 16:00:00',
    }],
    page: 1,
    page_size: 10,
    total: 1,
  })
  assert.equal(mapped.items[0].display_date, '2026-12-22')
})

test('empty review payload stays an empty customer state', () => {
  const mapped = adaptProductReviews('600126', {
    items: [],
    page: 1,
    page_size: 10,
    total: 0,
  })
  assert.equal(mapped.empty.title, '暂无商品评价')
  assert.equal(mapped.summary, null)
})

test('review error payloads are left unchanged', () => {
  const payload = { query_ok: false, error: { title: '评价加载失败' } }
  assert.equal(adaptProductReviews('600126', payload), payload)
})
