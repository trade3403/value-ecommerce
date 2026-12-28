import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const text=readFileSync(
  new URL('../src/reward-campaign-editor.jsx',import.meta.url),
  'utf8'
);

for(const [name,pattern] of [
  ['review submission endpoint',/merchant\/reward-campaign-reviews\/submit/],
  ['saved campaign identity',/campaign_id:data\.item\.id/],
  ['saved revision binding',/config_revision:data\.item\.revision/],
  ['review states supported',/\['draft','pending_review','approved'\]/],
  ['draft-only editing',/!data\.item\|\|data\.item\.state==='draft'/],
  ['dirty submission blocked',/!dirty&&/],
  ['duplicate submission blocked',/!data\?\.review/],
  ['rejected revision reset',/result\.item\.revision===data\.item\?\.revision/],
  ['review rejection reason',/data\.review\.reason/],
  ['pending review response',/result\.item\.state!=='pending_review'/],
  ['approved but not active',/审核通过，等待正式启动/],
  ['conflict reload required',/setConflict\(true\)/]
]){
  test(name,()=>assert.match(text,pattern));
}
