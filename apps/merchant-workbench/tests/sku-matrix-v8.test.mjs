import test from 'node:test';
import assert from 'node:assert/strict';
import {
 blankSku,generateSkuMatrix,applySkuBatch
} from '../src/sku-matrix.mjs';
import {
 prepareDraftForm
} from '../src/product-editor-check.mjs';

const options=[
 {option_name:'颜色',values:['红色','蓝色']},
 {option_name:'尺寸',values:['S','M','L']}
];

const fresh=()=>({
 specEnabled:true,
 options,
 skus:[blankSku(options)]
});

test('生成六种规格组合',()=>{
 const f=generateSkuMatrix(fresh());
 assert.equal(f.skus.length,6);
 assert.equal(new Set(f.skus.map(
  s=>JSON.stringify(s.detail.selected)
 )).size,6);
});

test('重复生成不增加重复SKU',()=>{
 const f=generateSkuMatrix(fresh());
 assert.equal(generateSkuMatrix(f).skus.length,6);
});

test('保留已有正式SKU及图片',()=>{
 const f=generateSkuMatrix(fresh());
 f.skus[0]={
  ...f.skus[0],id:'123',
  sku_code:'OLD-1',price:'39.90',
  imageKey:'existing-image'
 };
 const next=generateSkuMatrix(f);
 assert.deepEqual(next.skus[0],f.skus[0]);
});

test('商家批量价格支持整数和一位小数',()=>{
 const f=generateSkuMatrix(fresh());
 const next=applySkuBatch(f,[0,2],'price','12.5');
 assert.equal(next.skus[0].price,'12.50');
 assert.equal(next.skus[2].price,'12.50');
 assert.equal(next.skus[1].price,'');
 assert.equal(
  applySkuBatch(f,[0],'price','12').skus[0].price,
  '12.00'
 );
});

test('拒绝非法金额及无效选中行',()=>{
 const f=generateSkuMatrix(fresh());
 assert.throws(()=>applySkuBatch(f,[0],'price','-1'));
 assert.throws(()=>applySkuBatch(f,[0],'price','1.234'));
 assert.throws(()=>applySkuBatch(f,[99],'price','12'));
});

test('批量设置物理属性不影响价格',()=>{
 const f=generateSkuMatrix(fresh());
 const next=applySkuBatch(f,[0],'weight_grams','500');
 assert.equal(next.skus[0].detail.weight_grams,'500');
 assert.equal(next.skus[0].price,'');
});

test('拒绝超过100条规格组合',()=>{
 const f={
  specEnabled:true,
  options:[
   {option_name:'颜色',values:Array.from(
    {length:11},(_,i)=>'颜色'+i
   )},
   {option_name:'尺寸',values:Array.from(
    {length:10},(_,i)=>'尺寸'+i
   )}
  ],
  skus:[blankSku(options)]
 };
 assert.throws(()=>generateSkuMatrix(f));
});

test('保留商家自动生成货号机制',()=>{
 let f=generateSkuMatrix(fresh());
 f=applySkuBatch(f,[0,1,2,3,4,5],'price','19.9');
 const prepared=prepareDraftForm(f);
 assert.equal(
  new Set(prepared.skus.map(s=>s.sku_code)).size,6
 );
 assert.ok(prepared.skus.every(s=>s.price==='19.90'));
});

test('未选择完整规格的已有SKU不得被覆盖',()=>{
 const f=fresh();
 f.skus[0].sku_code='KEEP-001';
 f.skus[0].price='20.00';
 assert.throws(()=>generateSkuMatrix(f));
});
