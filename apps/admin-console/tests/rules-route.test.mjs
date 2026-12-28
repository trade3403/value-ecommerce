import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {parseRulesRoute,rulesRoute} from '../src/rules-route.mjs';

test('rules routes keep gift editor hashes without credentials',()=>{
  assert.deepEqual(parseRulesRoute('#/rules'),{kind:'home',page:1,size:10});
  assert.deepEqual(parseRulesRoute(rulesRoute('gift')),{kind:'gift',id:null,page:1,size:10});
  assert.equal(parseRulesRoute('#/rules/gift/new?page=1&page_size=10').kind,'gift');
  assert.equal(parseRulesRoute('#/dashboard'),null);
});

test('admin shell restores rules hash instead of dropping it to dashboard',()=>{
  const main=readFileSync(new URL('../src/main.jsx',import.meta.url),'utf8');
  assert.match(main,/parseRulesRoute\(location\.hash\)\?'contribution-3'/);
  assert.match(main,/key==='contribution-3'/);
  assert.match(main,/rulesRoute\(\)/);
});
