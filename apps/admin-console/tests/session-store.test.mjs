import test from 'node:test';
import assert from 'node:assert/strict';
import {clearStoredToken,hasStoredToken,readStoredToken,restoreSession,sessionTokenKey,writeStoredToken} from '../src/session-store.mjs';

const TOKEN='a'.repeat(64);

function memoryStorage(){
 const values=new Map();
 return {
  getItem:key=>values.has(key)?values.get(key):null,
  setItem:(key,value)=>values.set(key,String(value)),
  removeItem:key=>values.delete(key),
 };
}

test('admin session token survives refresh storage and clears on logout',async()=>{
 const previousSession=globalThis.sessionStorage,previousLocal=globalThis.localStorage;
 globalThis.sessionStorage=memoryStorage();
 globalThis.localStorage=memoryStorage();
 try{
  assert.equal(hasStoredToken(),false);
  writeStoredToken('not-a-token');
  assert.equal(readStoredToken(),'');
  writeStoredToken(TOKEN);
  assert.equal(readStoredToken(),TOKEN);
  assert.equal(globalThis.sessionStorage.getItem(sessionTokenKey()),TOKEN);
  assert.equal(globalThis.localStorage.getItem(sessionTokenKey()),TOKEN);
  globalThis.sessionStorage.removeItem(sessionTokenKey());
  assert.equal(readStoredToken(),TOKEN);
  const restored=await restoreSession(async()=>({user:'admin',portal:'admin',permissions:['admin-users']}),'admin');
  assert.equal(restored.status,'ok');
  assert.equal(restored.session.me.user,'admin');
  const wrong=await restoreSession(async()=>({user:'admin',portal:'merchant',permissions:['merchant-products']}),'admin');
  assert.equal(wrong.status,'none');
  writeStoredToken(TOKEN);
  const expired=await restoreSession(async()=>{const error=new Error('UNAUTHENTICATED');error.status=401;throw error;},'admin');
  assert.equal(expired.status,'none');
  assert.equal(hasStoredToken(),false);
  writeStoredToken(TOKEN);
  const offline=await restoreSession(async()=>{throw new Error('network');},'admin');
  assert.equal(offline.status,'unavailable');
  assert.equal(readStoredToken(),TOKEN);
  clearStoredToken();
  assert.equal(hasStoredToken(),false);
 }finally{
  if(previousSession===undefined)delete globalThis.sessionStorage;else globalThis.sessionStorage=previousSession;
  if(previousLocal===undefined)delete globalThis.localStorage;else globalThis.localStorage=previousLocal;
 }
});
