import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'

const text=readFileSync(
  new URL(
    '../src/video-workspace.jsx',
    import.meta.url
  ),
  'utf8'
)

const start=text.indexOf(
  'function MerchantRewardStatistics('
)

const end=text.indexOf(
  'function VideoList(',start
)

assert.ok(start>=0&&end>start)

const component=text.slice(start,end)

test('statistics use authorized list response',()=>{
  assert.match(
    text,
    /setRewardStatistics\(d\.reward_statistics\?\?null\)/
  )
})

test('statistics use latest reward versions',()=>{
  assert.match(
    component,
    /latest_reward_versions/
  )
})

test('all seven preparation metrics are shown',()=>{
  for(const key of [
    'total','uploaded','draft',
    'pending_review','rejected',
    'awaiting_configuration','unavailable'
  ]){
    assert.ok(component.includes(`'${key}'`))
  }
})

test('unavailable data is not replaced by fake zero',()=>{
  assert.match(
    component,
    /激励视频统计暂不可用/
  )
  assert.match(
    component,
    /Number\.isSafeInteger/
  )
})

test('unopened delivery metrics are explicit',()=>{
  assert.match(component,/消费者观看量/)
  assert.match(component,/消费值奖励发放量/)
  assert.match(component,/广告预算消耗/)
  assert.match(component,/暂未开放/)
})

test('statistics reset on list reload',()=>{
  assert.match(
    text,
    /setRewardStatistics\(null\)/
  )
})

test('statistics panel is scoped to video management',()=>{
  assert.match(
    text,
    /\{!audit&&<MerchantRewardStatistics/
  )
})

test('statistics retain existing server pagination',()=>{
  assert.match(
    text,
    /page_size:String\(size\)/
  )
  assert.match(text,/setTotal\(d\.total\)/)
})
