import test from 'node:test';
import assert from 'node:assert/strict';
import {parseProductRoute,productEditorRoute} from '../src/product-route.mjs';
import {hydrateExtensions,serializeExtensions} from '../src/product-extensions.mjs';
import {hydrateMedia,serializeMedia} from '../src/product-media.mjs';
import {collectDraftIssues,normalizeMoney,prepareDraftForm} from '../src/product-editor-check.mjs';
test('merchant editor routes never encode merchant or tokens',()=>{
 for(const mode of ['new','drafts','edit','draft']){
  const id=['edit','draft'].includes(mode)?'101':null;
  const hash=productEditorRoute(mode,id,2,20);
  assert.deepEqual(parseProductRoute(hash),{id,page:2,size:20,mode});
  assert.ok(!hash.includes('merchant='));
 }
 assert.equal(parseProductRoute('#/products/edit/0').invalid,true);
 assert.throws(()=>productEditorRoute('draft','../admin'));
});
test('merchant existing draft preserves extensions and image relations across SKU rename',()=>{
 const p={attributes:{spu_code:'SPU',barcode:'0001',search_keywords:null,manufacturer_name:null,origin_country_code:null,warranty_summary:null,parameters:[]},specifications:{options:[{option_name:'Size',values:['S']}],sku_details:[{sku_code:'A',barcode:'0002',weight_grams:'0',length_mm:'4294967295',width_mm:null,height_mm:null,selections:[{option_name:'Size',value_label:'S'}]}]},media:{cover_key:'demo-products/apple.jpg',gallery:[{object_key:'demo-products/apple.jpg',alt_text:'Apple'}],detail:[],sku_images:[{sku_code:'A',object_key:'demo-products/apple.jpg'}]},skus:[{id:'201',sku_code:'A',price:'12.50'}]};
 const e=hydrateExtensions(p,p.skus),f={...e,...hydrateMedia(p,e.skus)};
 assert.deepEqual(serializeExtensions(f),{attributes:p.attributes,specifications:p.specifications});
 assert.deepEqual(serializeMedia(f),{media:p.media});
 f.skus[0].sku_code='B';
 assert.equal(serializeMedia(f).media.sku_images[0].sku_code,'B');
 assert.equal(serializeExtensions(f).specifications.sku_details[0].barcode,'0002');
});
test('merchant draft accepts common prices and lists missing fields in merchant language',()=>{
 assert.equal(normalizeMoney('1'),'1.00');
 assert.equal(normalizeMoney('1.5'),'1.50');
 assert.equal(normalizeMoney('12.50'),'12.50');
 assert.equal(normalizeMoney('1.001'),'1.001');
 const prepared=prepareDraftForm({merchant_public_id:'shop',category_id:'1',platform_category_id:'3',brand_id:'',name:' 苹果 ',subtitle:'',summary:'',unit_name:'',skus:[{sku_code:'',spec_label:'',price:'1',list_price:''}]});
 assert.equal(prepared.name,'苹果');
 assert.match(prepared.skus[0].sku_code,/^SKU[A-F0-9]{32}$/);
 const second=prepareDraftForm({...prepared,skus:[{...prepared.skus[0],sku_code:''}]});
 assert.notEqual(second.skus[0].sku_code,prepared.skus[0].sku_code);
 assert.equal(prepareDraftForm(prepared).skus[0].sku_code,prepared.skus[0].sku_code);
 assert.equal(prepared.skus[0].price,'1.00');
 const all={merchant:[{value:'shop'}],platform_category:[{value:'3'}]};
 const tenant={category:[{value:'1'}],brand:[]};
 assert.deepEqual(collectDraftIssues(prepared,all,tenant),[]);
 const missing=collectDraftIssues(prepareDraftForm({merchant_public_id:'shop',category_id:'',platform_category_id:'',brand_id:'',name:'',subtitle:'',summary:'',unit_name:'',skus:[{sku_code:'中文货号',spec_label:'',price:'',list_price:'1.001'}]}),all,tenant);
 assert.ok(missing.some(i=>i.text.includes('商品分类')));
 assert.ok(missing.every(i=>!i.text.includes('商家分类')));
 assert.ok(missing.some(i=>i.text.includes('商品名称')));
 assert.ok(missing.some(i=>i.text.includes('货号')));
 assert.ok(missing.some(i=>i.text.includes('售价')));
 assert.ok(missing.every(i=>!i.text.includes('SKU')));
});
