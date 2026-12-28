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

test('keeps platform reward video apis',()=>{
  assert.match(api,/\/reward-videos\/catalog/)
  assert.match(api,/\/reward-videos\/watch\/start/)
  assert.match(page,/consumerApi\.rewardVideos\.catalog/)
})

test('adds merchant campaign apis separately',()=>{
  assert.match(api,/\/reward-campaigns\/catalog/)
  assert.match(api,/\/reward-campaigns\/watch\/start/)
  assert.match(api,/\/reward-campaigns\/claim/)
  assert.match(page,/商家激励广告/)
  assert.match(page,/safeCampaignPath/)
  assert.match(page,/request_key/)
  assert.match(page,/sendCampaignProgress/)
  assert.match(page,/onCampaignPlay/)
  assert.match(page,/campaignRestorePhase/)
  assert.match(page,/onCampaignSeeked/)
  assert.match(page,/failCampaignRestore/)
  assert.match(page,/resumeCampaignAfterReload/)
  assert.doesNotMatch(page,/campaignRestoreSeek = false/)
})

test('reward records include merchant campaign claims',()=>{
  const records=readFileSync(
    new URL('../src/components/RewardWatchRecordsPage.vue',import.meta.url),
    'utf8'
  )
  assert.match(records,/rewardCampaigns\.records/)
  assert.match(records,/商家激励广告/)
})
