import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const text=readFileSync(
  new URL('../src/reward-campaign-funding.jsx',import.meta.url),
  'utf8'
);
const workspace=readFileSync(
  new URL('../src/rules-workspace.jsx',import.meta.url),
  'utf8'
);

for(const [name,pattern] of [
  ['real accounts api',/admin\/reward-campaign-funding\/accounts/],
  ['real credits api',/admin\/reward-campaign-funding\/credits/],
  ['real holds api',/admin\/reward-campaign-funding\/holds/],
  ['credit apply',/admin\/reward-campaign-funding\/credit-apply/],
  ['credit decide',/admin\/reward-campaign-funding\/credit-decide/],
  ['credit post',/admin\/reward-campaign-funding\/credit-post/],
  ['empty real state',/暂无真实资金或投放数据/],
  ['posting closed copy',/真实资金入账尚未开放/],
  ['independent page back',/返回激励视频管理/],
  ['centered apply modal',/centered/]
]){
  test(name,()=>assert.match(text,pattern));
}

test('funding workspace entry',()=>{
  assert.match(workspace,/RewardCampaignFundingWorkspace/);
  assert.match(workspace,/打开广告资金管理/);
});
