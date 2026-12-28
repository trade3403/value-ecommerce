import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { taskDisplayTitle, taskKindLabel } from '../src/utils/display-labels.js'

const tasksPage = readFileSync(new URL('../src/components/TasksPage.vue', import.meta.url), 'utf8')
const taskDetail = readFileSync(new URL('../src/components/TaskDetailPage.vue', import.meta.url), 'utf8')
const productDetail = readFileSync(new URL('../src/components/ProductDetailPage.vue', import.meta.url), 'utf8')
const videoDetail = readFileSync(new URL('../src/components/VideoDetailPage.vue', import.meta.url), 'utf8')
const home = readFileSync(new URL('../src/pages/home/index.vue', import.meta.url), 'utf8')
const records = readFileSync(new URL('../src/components/TaskRecordsPage.vue', import.meta.url), 'utf8')
const rewardVideo = readFileSync(new URL('../src/components/RewardVideoPage.vue', import.meta.url), 'utf8')
const completion = readFileSync(new URL('../../../services/backend/src/app/DailyTaskCompletion.php', import.meta.url), 'utf8')

test('designed daily tasks keep confirmed titles and kinds', () => {
  assert.equal(taskDisplayTitle('每日签到', 'checkin'), '每日签到')
  assert.equal(taskDisplayTitle('观看短视频', 'video'), '观看短视频')
  assert.equal(taskDisplayTitle('浏览商品', 'browse'), '浏览商品')
  assert.equal(taskDisplayTitle('关注店铺', 'follow'), '关注店铺')
  assert.equal(taskKindLabel('video'), '观看视频')
  assert.equal(taskKindLabel('follow'), '关注店铺')
})

test('task list keeps original check-in copy and daily completion states', () => {
  assert.match(tasksPage, /登录完成每日签到/)
  assert.equal(tasksPage.includes('签到可得'), false)
  assert.match(tasksPage, /待完成/)
  assert.match(tasksPage, /已完成/)
  assert.match(tasksPage, /去完成/)
})

test('follow completion uses today store favorites and a store entry from product detail', () => {
  assert.match(completion, /FROM store_favorites[\s\S]*created_at>=\? AND created_at<\?/)
  assert.match(taskDetail, /今日在店铺页收藏至少/)
  assert.match(productDetail, /pages\/store\/index\?id=/)
  assert.match(productDetail, /进店收藏/)
})

test('video playback stays on the site origin and reports play only after progress', () => {
  assert.match(videoDetail, /return catalogMediaUrl\(url\)/)
  assert.match(videoDetail, /@timeupdate="onMediaTimeUpdate"/)
  assert.match(videoDetail, /current > 0/)
})

test('homepage keeps the confirmed daily task card', () => {
  assert.match(home, /每日任务/)
  assert.match(home, /完成任务获得消费值/)
  assert.match(home, /去完成/)
  assert.match(home, /\/pages\/tasks\/index/)
})

test('homepage check-in opens the published sign-in task instead of a hardcoded id', () => {
  assert.equal(home.includes('id=600001'), false)
  assert.match(home, /kind \|\| ''\) === 'checkin'/)
  assert.match(home, /needsConsumerLogin/)
  assert.match(taskDetail, /goConsumerLogin/)
  assert.match(taskDetail, /请先登录/)
})

test('reward video media stays on the site origin under the consumer-app base', () => {
  assert.match(rewardVideo, /catalogMediaUrl\(data\.play_path\)/)
  assert.equal(rewardVideo.includes('playbackPath.value = data.play_path'), false)
  assert.equal(rewardVideo.includes('campaignPath.value = data.play_path'), false)
})

test('video list copy follows specified or any published video', () => {
  assert.match(tasksPage, /观看已发布短视频/)
  assert.match(tasksPage, /观看指定视频内容/)
  assert.match(completion, /观看已发布短视频/)
  assert.match(completion, /观看指定视频内容/)
  assert.match(completion, /COUNT\(DISTINCT e.video_id\)/)
})

test('completion records load verified rows without a fake status filter', () => {
  assert.equal(records.includes('trc-filter'), false)
  assert.equal(records.includes("id: 'completed'"), false)
  assert.match(records, /consumerApi\.tasks\.completions/)
  assert.match(completion, /ORDER BY created_at DESC, id DESC/)
  assert.match(completion, /LIMIT \{\$size\} OFFSET \{\$offset\}/)
})
