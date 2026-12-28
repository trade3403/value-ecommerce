import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const page = readFileSync(
  new URL('../src/components/RewardWatchRecordsPage.vue', import.meta.url),
  'utf8'
)

const oldPage = readFileSync(
  new URL('../src/components/B6Page.vue', import.meta.url),
  'utf8'
)

test('records use server pagination', () => {
  assert.match(page, /page:\s*nextPage/)
  assert.match(page, /page_size:\s*pageSize/)
  assert.match(page, /const pageSize = 10/)
})

test('records use real cumulative reward', () => {
  assert.match(page, /total_reward_units/)
  assert.match(page, /totalReward/)
})

test('records do not send unsupported demo filters', () => {
  assert.doesNotMatch(page, /forceEmpty|forceFail|forceUnavailable/)
  assert.doesNotMatch(page, /status:\s*activeFilter/)
})

test('records do not expose debug data', () => {
  assert.doesNotMatch(page, /__rewardRecordsDebug/)
})

test('records retain common pagination component', () => {
  assert.match(page, /<AppPagination/)
  assert.match(page, /@prev="goPrev"/)
  assert.match(page, /@next="goNext"/)
})

test('records guard concurrent and stale requests', () => {
  assert.match(page, /bootLoading\.value \|\|/)
  assert.match(page, /current !== generation/)
  assert.match(page, /onUnmounted/)
})

test('records distinguish unverified rewards', () => {
  assert.match(page, /verification === 'unverified'/)
  assert.match(page, /contribution_entry_id/)
})

test('legacy reward page cannot claim fake watch time', () => {
  assert.doesNotMatch(
    oldPage,
    /consumerApi\.rewardVideos\.claim\(/
  )
  assert.doesNotMatch(oldPage, /watch_seconds: watch/)
  assert.match(oldPage, /\/pages\/reward-video\/index/)
})
