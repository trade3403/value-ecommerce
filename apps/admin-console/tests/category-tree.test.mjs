import test from 'node:test';
import assert from 'node:assert/strict';
import {buildCategoryTree,collectExpandableIds,filterCategoryTree,platformStatusLabel,shopVisibilityLabel} from '../src/category-tree.mjs';

const rows=[
 {id:'3',parent_id:'2',name:'日用商品',sort_order:'1',level:'3'},
 {id:'1',parent_id:null,name:'本地生活',sort_order:'2',level:'1'},
 {id:'2',parent_id:'1',name:'日用百货',sort_order:'1',level:'2'},
 {id:'4',parent_id:null,name:'食品',sort_order:'1',level:'1'}
];

test('platform categories nest by parent and sort',()=>{
 const tree=buildCategoryTree(rows);
 assert.deepEqual(tree.map(row=>row.name),['食品','本地生活']);
 assert.equal(tree[1].children[0].name,'日用百货');
 assert.equal(tree[1].children[0].children[0].name,'日用商品');
 assert.equal(tree[0].children,undefined);
 assert.deepEqual(collectExpandableIds(tree),['1','2']);
});

test('search keeps ancestors of matching names',()=>{
 const tree=filterCategoryTree(buildCategoryTree(rows),'商品');
 assert.equal(tree.length,1);
 assert.equal(tree[0].name,'本地生活');
 assert.equal(tree[0].children[0].children[0].name,'日用商品');
});

test('status labels stay on stored values',()=>{
 assert.equal(platformStatusLabel('draft'),'草稿');
 assert.equal(shopVisibilityLabel('1'),'显示');
 assert.equal(shopVisibilityLabel(null),'—');
});
