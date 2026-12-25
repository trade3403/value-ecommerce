import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const home = readFileSync(new URL('../src/pages/home/index.vue', import.meta.url), 'utf8')

test('homepage shortcuts stay the five confirmed entries', () => {
  const block = home.match(/const features = \[([\s\S]*?)\]/)
  assert.ok(block, 'features array missing')
  const labels = [...block[1].matchAll(/label: '([^']+)'/g)].map((m) => m[1])
  assert.deepEqual(labels, ['贡献值', '券包', '本地生活', '激励视频', '签到'])
  assert.match(block[1], /static\/home\/coin\.webp/)
  assert.match(block[1], /static\/home\/ticket-customer-v3\.webp/)
  assert.match(block[1], /static\/home\/location-customer-v3\.webp/)
  assert.match(block[1], /static\/home\/video-customer-v3\.webp/)
  assert.match(block[1], /static\/home\/checkin-customer-v3\.webp/)
  assert.equal(labels.includes('大牌点餐'), false)
  assert.equal(labels.includes('扫码支付'), false)
})
