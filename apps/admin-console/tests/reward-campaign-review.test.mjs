import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const text=readFileSync(
  new URL('../src/reward-campaign-review.jsx',import.meta.url),
  'utf8'
);

const workspace=readFileSync(
  new URL('../src/rules-workspace.jsx',import.meta.url),
  'utf8'
);

for(const [name,pattern] of [
  ['real review list',/admin\/reward-campaign-reviews\?/],
  ['real review decision',/admin\/reward-campaign-reviews\/decide/],
  ['revision binding',/config_revision:selected\.config_revision/],
  ['merchant binding',/merchant_id:selected\.merchant_id/],
  ['pending state guard',/selected\?\.state!=='pending_review'/],
  ['rejection reason required',/decision==='rejected'&&!message/],
  ['pagination',/pageSizeOptions:\[10,20,50,100\]/],
  ['configuration snapshot',/selected\?\.config/],
  ['no automatic delivery',/result\.delivery_enabled!==false/],
  ['no automatic rewards',/result\.reward_enabled!==false/],
  ['no automatic budget reserve',/result\.budget_reserved!==false/],
  ['discard review confirmation',/审核意见尚未保存/]
]){
  test(name,()=>assert.match(text,pattern));
}

test('single review entry',()=>{
  assert.equal(
    [...workspace.matchAll(/<RewardCampaignReviewEditor\b/g)].length,
    1
  );
});
