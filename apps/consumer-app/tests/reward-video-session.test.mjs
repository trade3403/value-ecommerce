import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'

const page=readFileSync(
  new URL('../src/components/RewardVideoPage.vue',import.meta.url),
  'utf8'
)

const api=readFileSync(
  new URL('../src/api/consumer.js',import.meta.url),
  'utf8'
)

test('不使用客户端自行累计时长',()=>{
  assert.doesNotMatch(page,/watchedSeconds\.value\s*[+=]/)
  assert.doesNotMatch(page,/watch_seconds\s*:/)
})

test('奖励以服务端ready状态为准',()=>{
  assert.match(page,/session\.value\?\.state === 'ready'/)
  assert.match(page,/session\.value\?\.can_claim === true/)
})

test('奖励请求仅提交会话编号',()=>{
  assert.match(page,/rewardVideos\.claim\(\{\s*session_key:key\s*\}/)
  assert.match(page,/contribution_entry_id/)
})

test('播放地址不携带登录Token',()=>{
  assert.doesNotMatch(page,/getConsumerToken|access_token=/)
  assert.match(page,/playback_token=/)
})

test('切换后台及离开页面中断播放',()=>{
  assert.match(page,/onHide\(interrupt\)/)
  assert.match(page,/visibilitychange/)
  assert.match(page,/onUnmounted/)
})

test('使用正式观看会话接口',()=>{
  assert.match(api,/reward-videos\/watch\/start/)
  assert.match(api,/reward-videos\/watch\/progress/)
})
