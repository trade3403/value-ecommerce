import test from 'node:test';
import assert from 'node:assert/strict';
import {clearStoredToken,hasStoredToken,readStoredToken,restoreSession,sessionTokenKey,writeStoredToken} from '../src/session-store.mjs';

const TOKEN='c'.repeat(64);

function memoryStorage(){
 const values=new Map();
 return {
  getItem:key=>values.has(key)?values.get(key):null,
  setItem:(key,value)=>values.set(key,String(value)),
  removeItem:key=>values.delete(key),
 };
}

test('provider session token survives refresh storage and clears on logout',async()=>{
 const previousSession=globalThis.sessionStorage,previousLocal=globalThis.localStorage;
 globalThis.sessionStorage=memoryStorage();
 globalThis.localStorage=memoryStorage();
 try{
  writeStoredToken(TOKEN);
  assert.equal(readStoredToken(),TOKEN);
  assert.equal(globalThis.localStorage.getItem(sessionTokenKey()),TOKEN);
  const restored=await restoreSession(async()=>({user:'provider-a',portal:'provider',permissions:['provider-overview']}),'provider');
  assert.equal(restored.status,'ok');
  const wrong=await restoreSession(async()=>({user:'admin',portal:'admin',permissions:['admin-users']}),'provider');
  assert.equal(wrong.status,'none');
  writeStoredToken(TOKEN);
  clearStoredToken();
  assert.equal(hasStoredToken(),false);
 }finally{
  if(previousSession===undefined)delete globalThis.sessionStorage;else globalThis.sessionStorage=previousSession;
  if(previousLocal===undefined)delete globalThis.localStorage;else globalThis.localStorage=previousLocal;
 }
});
