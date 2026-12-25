import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { buildProductFixtureDetail } from '../src/api/product-fixtures.js'

test('unknown catalog ids do not resolve to the apple preview fixture', () => {
  assert.equal(buildProductFixtureDetail('994039'), null)
  assert.equal(buildProductFixtureDetail('994015'), null)
  assert.equal(buildProductFixtureDetail('fixture-apple')?.name.includes('红富士苹果'), true)
})

test('detail page and demo fallback no longer substitute fixture-apple for a missing id', () => {
  const detail = readFileSync(new URL('../src/components/ProductDetailPage.vue', import.meta.url), 'utf8')
  const fallback = readFileSync(new URL('../src/api/demo-client-fallback.js', import.meta.url), 'utf8')
  assert.equal(detail.includes("buildProductFixtureDetail('fixture-apple')"), false)
  assert.equal(fallback.includes("buildProductFixtureDetail('fixture-apple')"), false)
  assert.match(detail, /consumerApi\.products\.detail\(productId\.value\)/)
})
