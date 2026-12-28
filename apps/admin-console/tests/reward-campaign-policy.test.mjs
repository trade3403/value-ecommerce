import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const text=readFileSync(
  new URL(
    '../src/reward-campaign-policy.jsx',
    import.meta.url
  ),
  'utf8'
);

const start=text.indexOf('const modes=');
const end=text.indexOf('export default function');

assert.ok(start>=0&&end>start);

const validate=vm.runInNewContext(
  text.slice(start,end)
    .replace('export function','function')
    +'\nvalidateCampaignPolicy;'
);

const base={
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

test('valid configurable policy',()=>{
  assert.equal(validate(base),'');
});

test('no enabled policy without modes',()=>{
  assert.notEqual(
    validate({...base,modes:[]}),
    ''
  );
});

test('disabled policy can have no modes',()=>{
  assert.equal(
    validate({...base,enabled:false,modes:[]}),
    ''
  );
});

test('invalid reward range rejected',()=>{
  assert.notEqual(
    validate({...base,min_reward_units:101}),
    ''
  );
});

test('invalid watch range rejected',()=>{
  assert.notEqual(
    validate({...base,min_watch_seconds:121}),
    ''
  );
});

test('invalid daily budget rejected',()=>{
  assert.notEqual(validate({
    ...base,
    modes:[{
      ...base.modes[0],
      max_daily_budget_units:10001
    }]
  }),'');
});

test('duplicate modes rejected',()=>{
  assert.notEqual(validate({
    ...base,
    modes:[base.modes[0],base.modes[0]]
  }),'');
});

test('unsafe integers rejected',()=>{
  assert.notEqual(validate({
    ...base,
    max_reward_units:Number.MAX_SAFE_INTEGER+1
  }),'');
});

test('optimistic policy revision included',()=>{
  assert.match(
    text,/expected_revision:revision/
  );
});

test('conflict blocks saving until reload',()=>{
  assert.match(text,/e\.status===409/);
  assert.match(text,/setConflict\(true\)/);
  assert.match(text,/setConflict\(false\)/);
});

test('existing authorization endpoints used',()=>{
  assert.match(
    text,/admin\/reward-campaign-policy\?/
  );

  assert.match(
    text,/admin\/reward-campaign-policy\/save/
  );
});

test('no fake budget debit or activation',()=>{
  assert.match(text,/不会直接启动广告/);
  assert.match(text,/不会自动按消费值等额换算/);
});
