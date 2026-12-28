import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

import {
  blankConfig,findMode,validateCampaign
} from '../src/reward-campaign-config.mjs';

const policy={
  enabled:true,
  modes:[{
    funding_party:'merchant',
    budget_unit:'reward_units',
    max_total_budget_units:10000,
    max_daily_budget_units:1000
  }],
  min_reward_units:1,
  max_reward_units:100,
  min_watch_seconds:10,
  max_watch_seconds:120,
  max_daily_claim_limit:20,
  allow_repeat_reward:false
};

const config={
  funding_party:'merchant',
  budget_unit:'reward_units',
  total_budget_units:5000,
  daily_budget_units:500,
  reward_units:8,
  min_watch_seconds:15,
  daily_claim_limit:5,
  repeat_reward_enabled:false,
  starts_at:'2027-01-01 00:00:00',
  ends_at:'2027-02-01 00:00:00'
};

test('valid authorized configuration',()=>{
  assert.equal(
    validateCampaign('测试广告',config,policy),''
  );
});

test('no operating defaults',()=>{
  assert.equal(blankConfig().reward_units,null);
  assert.equal(blankConfig().funding_party,'');
});

test('disabled policy rejected',()=>{
  assert.notEqual(
    validateCampaign(
      '测试广告',config,{...policy,enabled:false}
    ),''
  );
});

for(const [name,patch] of [
  ['unauthorized funding',{funding_party:'platform'}],
  ['unauthorized budget unit',{budget_unit:'cny_fen'}],
  ['total budget limit',{total_budget_units:10001}],
  ['daily budget limit',{daily_budget_units:1001}],
  ['reward range',{reward_units:101}],
  ['daily budget covers reward',{daily_budget_units:5}],
  ['watch duration range',{min_watch_seconds:9}],
  ['claim frequency range',{daily_claim_limit:21}],
  ['repeat reward permission',{repeat_reward_enabled:true}],
  ['invalid date',{starts_at:'2027-02-30 00:00:00'}],
  ['reversed date range',{ends_at:'2026-01-01 00:00:00'}],
  ['unsafe integers',{reward_units:Number.MAX_SAFE_INTEGER+1}]
]){
  test(name,()=>{
    assert.notEqual(
      validateCampaign(
        '测试广告',{...config,...patch},policy
      ),''
    );
  });
}

const editor=readFileSync(
  new URL('../src/reward-campaign-editor.jsx',import.meta.url),
  'utf8'
);

const workspace=readFileSync(
  new URL('../src/video-workspace.jsx',import.meta.url),
  'utf8'
);

test('version conflict protection',()=>{
  assert.match(editor,/expected_revision:data\.item/);
  assert.match(editor,/setConflict\(true\)/);
});

test('real merchant endpoints',()=>{
  assert.match(editor,/merchant\/reward-campaign\?/);
  assert.match(editor,/merchant\/reward-campaign\/save/);
});

test('configuration is not activation',()=>{
  assert.match(editor,/result\.delivery_enabled!==false/);
  assert.match(editor,/result\.reward_enabled!==false/);
  assert.match(editor,/result\.budget_reserved!==false/);
});

test('single editor integration',()=>{
  assert.equal(
    [...workspace.matchAll(/<RewardCampaignEditor\b/g)].length,
    1
  );

  assert.match(
    workspace,
    /versionId=\{id\}/
  );
});
