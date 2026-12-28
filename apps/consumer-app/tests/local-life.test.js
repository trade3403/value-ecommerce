import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const listPage = readFileSync(new URL('../src/components/LocalLifePage.vue', import.meta.url), 'utf8')
const detailPage = readFileSync(new URL('../src/components/LocalServiceDetailPage.vue', import.meta.url), 'utf8')
const listCss = readFileSync(new URL('../src/components/local-life-page.css', import.meta.url), 'utf8')
const home = readFileSync(new URL('../src/pages/home/index.vue', import.meta.url), 'utf8')
const publicRead = readFileSync(new URL('../../../services/backend/src/app/LocalLifePublicRead.php', import.meta.url), 'utf8')
const ops = readFileSync(new URL('../../../services/backend/src/app/LocalLifeOps.php', import.meta.url), 'utf8')

test('local life list keeps four original categories and view-service action', () => {
  assert.match(listPage, /label: '美食'/)
  assert.match(listPage, /label: '到店服务'/)
  assert.match(listPage, /label: '休闲娱乐'/)
  assert.match(listPage, /label: '生活服务'/)
  assert.match(listPage, />\s*查看服务/)
  assert.equal(listPage.includes("item.action?.label || '查看服务'"), false)
})

test('local life list reads cover_url and safe homepage cover keys', () => {
  assert.match(listPage, /function serviceCover/)
  assert.match(listPage, /cover_object_key/)
  assert.match(listPage, /static\\\/\(\?:home\|local-life\)/)
  assert.match(listPage, /cover_url/)
  assert.match(publicRead, /cover_url/)
  assert.match(publicRead, /store_name/)
  assert.match(publicRead, /merchant_name/)
  assert.match(ops, /publicCoverUrl/)
  assert.match(ops, /cover_object_key/)
})

test('homepage local cards open matching local-life categories without inventing hotels', () => {
  assert.match(home, /附近美食: 'food'/)
  assert.match(home, /休闲娱乐: 'entertainment'/)
  assert.match(home, /openLocalLifeCard/)
  assert.equal(home.includes("酒店住宿: '"), false)
})

test('service detail shows cover, store entry and login gate without fake payment', () => {
  assert.match(detailPage, /cover_src/)
  assert.match(detailPage, /pages\/store\/index\?id=/)
  assert.match(detailPage, /needsConsumerLogin/)
  assert.match(detailPage, /不会直接扣款/)
  assert.equal(detailPage.includes('支付成功'), false)
})

test('local life tap targets keep a 48px floor', () => {
  assert.match(listCss, /\.ll-location-btn[\s\S]*min-height:\s*48px/)
  assert.match(listCss, /\.ll-search-btn[\s\S]*min-height:\s*48px/)
  assert.match(listCss, /\.ll-service-btn[\s\S]*min-height:\s*48px/)
})
