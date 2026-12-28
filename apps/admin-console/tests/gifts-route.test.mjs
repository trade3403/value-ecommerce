import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {parseGiftsRoute,giftsRoute,giftCatalogRoute,giftPageKey,giftMenuRoute} from '../src/gifts-route.mjs';
import {menus} from '../src/menu.mjs';
import {pagePermission} from '../src/api.mjs';

test('gift zone routes stay independent from rules hashes',()=>{
  assert.deepEqual(parseGiftsRoute('#/gifts'),{kind:'home',page:1,size:10});
  assert.deepEqual(parseGiftsRoute(giftsRoute('product')),{kind:'product',id:null,page:1,size:10});
  assert.equal(parseGiftsRoute('#/gifts/2?page=1&page_size=10').id,'2');
  assert.equal(parseGiftsRoute('#/gifts/reward').kind,'reward');
  assert.equal(parseGiftsRoute('#/gifts/member').kind,'member');
  assert.equal(parseGiftsRoute('#/gifts/identity').kind,'identity');
  assert.equal(parseGiftsRoute('#/rules'),null);
  assert.equal(pagePermission('gifts'),'admin-tasks');
});

test('contribution menu keeps seventeen primary menus and a gift zone entry',()=>{
  assert.equal(menus.length,17);
  const contribution=menus.find(m=>m.key==='contribution');
  const products=menus.find(m=>m.key==='products');
  const users=menus.find(m=>m.key==='users');
  assert.ok(products.children.some(c=>c.key==='gifts'));
  assert.ok(!contribution.children.some(c=>c.key==='gifts'));
  assert.ok(contribution.children.some(c=>c.key==='gift-settlement'));
  assert.ok(users.children.some(c=>c.key==='member-gift'));
  assert.ok(users.children.some(c=>c.key==='identity-review'));
  assert.equal(menus[0].children.some(c=>c.key==='gifts'),false);
  const main=readFileSync(new URL('../src/main.jsx',import.meta.url),'utf8');
  assert.match(main,/giftPageKey\(location\.hash\)/);
  assert.match(main,/giftMenuRoute/);
  assert.match(main,/GiftZoneWorkspace/);
  assert.match(main,/GiftZoneWorkspace/);
});

test('gift zone workspace reuses mall products and keeps reward grants closed',()=>{
  const workspace=readFileSync(new URL('../src/gift-zone-workspace.jsx',import.meta.url),'utf8');
  assert.match(workspace,/新增礼包/);
  assert.match(workspace,/礼包组成（选填）/);
  assert.match(workspace,/admin\/gift-zone\/products/);
  assert.match(workspace,/admin\/gift-zone\/reward/);
  assert.match(workspace,/admin\/member-gift\/config/);
  assert.match(workspace,/编辑商品资料/);
  assert.match(workspace,/发放开关/);
  assert.match(workspace,/未启用/);
  assert.equal(workspace.includes('保存并发布礼包'),false);
  assert.equal(workspace.includes('上传礼包封面'),false);
});

test('gift editor pages catalog and SKU search and prevents duplicate saves',()=>{
 const source=readFileSync(new URL('../src/gift-zone-workspace.jsx',import.meta.url),'utf8');
 assert.match(source,/import '\.\/gift-zone-editor-v2\.css'/);
 assert.match(source,/function GiftCatalogPicker/);
 assert.match(source,/page_size:'20'/);
 assert.match(source,/onChange=\{setPage\}/);
 assert.match(source,/ctrl\.abort\(\)/);
 assert.match(source,/if\(lock\.current\|\|!ready\)return/);
 assert.match(source,/finally\{lock\.current=false/);
 assert.ok(source.includes("mayLeave&&!(await mayLeave())"));
});


test('gift pages contain no internal development notices',()=>{
 const workspace=readFileSync(
  new URL('../src/gift-zone-workspace.jsx',import.meta.url),
  'utf8'
 );
 for(const word of [
  'V1.0','V1.1','技术方案','尚未确认',
  '当前不入账','已核验能力',
  'message={reward.note','description={cfg.note}'
 ]){
  assert.equal(workspace.includes(word),false,word);
 }
 assert.match(workspace,/发放开关/);
 assert.match(workspace,/未启用/);
 assert.match(workspace,/type="error"/);
});


test('gift catalog editor stays in gift workspace',()=>{
 const merchant='fixture-merchant';

 const url=giftCatalogRoute(
  'edit','123',merchant,3,20,'123'
 );

 assert.ok(url.startsWith('#/gifts/catalog/edit/'));

 const route=parseGiftsRoute(url);

 assert.equal(route.kind,'catalog');
 assert.equal(route.product.mode,'edit');
 assert.equal(route.product.id,'123');
 assert.equal(route.product.merchant,merchant);
 assert.equal(route.giftId,'123');
 assert.equal(route.page,3);
 assert.equal(route.size,20);

 const draft=parseGiftsRoute(giftCatalogRoute(
  'draft','456',merchant,3,20,'123'
 ));

 assert.equal(draft.product.mode,'draft');
 assert.equal(draft.product.id,'456');
 assert.equal(draft.giftId,'123');

 const created=parseGiftsRoute(giftCatalogRoute('new'));

 assert.equal(created.product.mode,'new');
 assert.equal(created.giftId,null);

 assert.equal(
  parseGiftsRoute('#/gifts/catalog/edit/bad').kind,
  'invalid'
 );

 assert.throws(()=>giftCatalogRoute(
  'edit','123',merchant,1,10,'bad'
 ));

 const workspace=readFileSync(
  new URL('../src/gift-zone-workspace.jsx',import.meta.url),
  'utf8'
 );

 assert.ok(workspace.includes('giftContext={true}'));
 assert.ok(workspace.includes('backFromCatalog'));
 assert.ok(workspace.includes('canEditCatalog'));
 assert.ok(!workspace.includes('productEditorRoute('));

 const editor=readFileSync(
  new URL('../src/product-editor.jsx',import.meta.url),
  'utf8'
 );

 assert.ok(editor.includes('返回礼包配置'));
 assert.ok(editor.includes('giftContext=false'));
 assert.ok(editor.includes('ProductPublication'));
});


test('gift business menus preserve scope and independent routes',()=>{
 const cases=[
  ['gifts','home'],
  ['member-gift','member'],
  ['identity-review','identity'],
  ['gift-settlement','reward']
 ];
 for(const [key,kind] of cases){
  const url=giftMenuRoute(key);
  assert.equal(parseGiftsRoute(url).kind,kind);
  assert.equal(giftPageKey(url),key);
  assert.equal(pagePermission(key),'admin-tasks');
 }
 assert.equal(giftPageKey('#/products'),null);
 assert.equal(giftPageKey('#/gifts/123'),'gifts');

 const workspace=readFileSync(
  new URL('../src/gift-zone-workspace.jsx',import.meta.url),
  'utf8'
 );
 const list=workspace.slice(
  workspace.indexOf('function GiftProductList('),
  workspace.indexOf('function CatalogPicker(')
 );
 assert.ok(list.includes('新增礼包'));
 for(const label of [
  '实名审核记录','会员大礼包配置',
  '消费值结算规则','关联礼包商品','新建商品'
 ]){
  assert.ok(!list.includes(label),label);
 }
 assert.ok(list.includes('条/页'));
});


test('gift editor exposes explicit publication controls',()=>{
 const source=readFileSync(
  new URL('../src/gift-zone-workspace.jsx',import.meta.url),
  'utf8'
 );
 assert.ok(source.includes('保存并上架'));
 assert.ok(source.includes('onClick={()=>save(0)}'));
 assert.ok(source.includes('onClick={()=>save(1)}'));
 assert.ok(source.includes('listed:targetListed'));
 assert.ok(source.includes('礼包组成（选填）'));
 assert.ok(source.includes("detail?.review_status!=='approved'"));
 assert.ok(!source.includes('label="礼包专区上架"'));
});
