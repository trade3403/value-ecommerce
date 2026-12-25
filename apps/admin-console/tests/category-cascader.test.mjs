import test from 'node:test';
import assert from 'node:assert/strict';
import {
 buildCategoryOptions,
 selectedCategory
} from '../src/category-cascader-model.mjs';

const items=[
 {value:'101',label:'科技数码 / 手机 / 耳机'},
 {value:'102',label:'科技数码 / 手机 / 配件'},
 {value:'103',label:'家居家装 / 家纺 / 床品'},
 {value:'104',label:'服饰鞋包 / 女装 / 衬衫',disabled:true},
 {value:'18446744073709551615',label:'其他 / 商品'}
];

test('分类路径分组',()=>{
 const {options}=buildCategoryOptions(items);
 assert.equal(options.length,4);
 assert.equal(options[0].children[0].children.length,2);
});

test('分类ID保持原始字符串',()=>{
 const {paths}=buildCategoryOptions(items);
 for(const id of ['101','102','103','18446744073709551615']){
  assert.equal(selectedCategory(paths.get(id),items),id);
 }
});

test('中间分类不能作为最终值',()=>{
 const {paths}=buildCategoryOptions(items);
 assert.equal(selectedCategory(paths.get('101').slice(0,2),items),'');
});

test('拒绝不可用及不存在的分类',()=>{
 const {paths}=buildCategoryOptions(items);
 assert.equal(selectedCategory(paths.get('104'),items),'');
 assert.equal(selectedCategory(['leaf:999'],items),'');
});

test('拒绝伪造分类路径',()=>{
 assert.equal(selectedCategory(['group:wrong','leaf:101'],items),'');
});

test('空列表及清除选择',()=>{
 assert.equal(buildCategoryOptions([]).options.length,0);
 assert.equal(selectedCategory([],[]),'');
});
