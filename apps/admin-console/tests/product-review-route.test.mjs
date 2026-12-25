import test from 'node:test';
import assert from 'node:assert/strict';
import {parseProductReviewRoute,productReviewRoute} from '../src/product-review-route.mjs';
test('admin independent product review route and pagination',()=>{
 assert.deepEqual(parseProductReviewRoute(productReviewRoute('101',2,20)),{id:'101',page:2,size:20,state:'pending',invalid:false});
 assert.deepEqual(parseProductReviewRoute(productReviewRoute(null,2,20,'approved')),{id:null,page:2,size:20,state:'approved'});
 assert.equal(parseProductReviewRoute('#/product-reviews/18446744073709551616').invalid,true);
 assert.equal(parseProductReviewRoute('#/product-reviews/../admin').invalid,true);
 assert.equal(parseProductReviewRoute('#/other'),null);
 assert.throws(()=>productReviewRoute('0'));
 assert.deepEqual(parseProductReviewRoute('#/product-reviews?merchant=other&page=0&size=999'),{id:null,page:1,size:10,state:'pending'});
 assert.equal(productReviewRoute(),'#/product-reviews?page=1&size=10&state=pending');
});
