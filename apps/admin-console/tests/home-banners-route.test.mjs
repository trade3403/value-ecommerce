import test from 'node:test';
import assert from 'node:assert/strict';
import {homeBannerRoute,parseHomeBannerRoute} from '../src/home-banners-route.mjs';
test('home banner routes accept list, create and edit pages',()=>{
 assert.deepEqual(parseHomeBannerRoute(homeBannerRoute()),{kind:'list',page:1,size:10});
 assert.deepEqual(parseHomeBannerRoute(homeBannerRoute('new',null,2,20)),{kind:'new',page:2,size:20});
 assert.deepEqual(parseHomeBannerRoute('#/home-banners/12?page=3&size=10'),{kind:'edit',id:'12',page:3,size:10});
 assert.equal(parseHomeBannerRoute('#/home-banners/abc').kind,'invalid');
 assert.equal(parseHomeBannerRoute('#/products'),null);
 assert.equal(homeBannerRoute('edit','9',1,10),'#/home-banners/9?page=1&size=10');
});
