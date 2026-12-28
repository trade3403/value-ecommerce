import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const text=readFileSync(
  new URL('../src/reward-campaign-funding.jsx',import.meta.url),
  'utf8'
);
const editor=readFileSync(
  new URL('../src/reward-campaign-editor.jsx',import.meta.url),
  'utf8'
);
const workspace=readFileSync(
  new URL('../src/video-workspace.jsx',import.meta.url),
  'utf8'
);

for(const [name,pattern] of [
  ['merchant accounts api',/merchant\/reward-campaign-funding\/accounts/],
  ['merchant credits api',/merchant\/reward-campaign-funding\/credits/],
  ['merchant holds api',/merchant\/reward-campaign-funding\/holds/],
  ['merchant entries api',/merchant\/reward-campaign-funding\/entries/],
  ['credit apply',/merchant\/reward-campaign-funding\/credit-apply/],
  ['insufficient funds copy',/广告资金不足|没有可用广告资金/],
  ['empty accounts',/暂无广告资金账户/]
]){
  test(name,()=>assert.match(text,pattern));
}

test('lifecycle actions',()=>{
  assert.match(editor,/merchant\/reward-campaign-lifecycle/);
  assert.match(editor,/启动投放/);
  assert.match(editor,/暂停投放/);
  assert.match(editor,/终止投放/);
});

test('funding panel on video list',()=>{
  assert.match(workspace,/RewardCampaignFundingPanel/);
});
