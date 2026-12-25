const TOKEN_KEY='ve-provider-session-token';
const TOKEN_RE=/^[a-f0-9]{64}$/;

function readFrom(storage){
 try{
  const token=storage?.getItem(TOKEN_KEY)||'';
  return TOKEN_RE.test(token)?token:'';
 }catch{
  return '';
 }
}

export function sessionTokenKey(){return TOKEN_KEY;}

export function readStoredToken(){
 const session=readFrom(globalThis.sessionStorage);
 if(session)return session;
 return readFrom(globalThis.localStorage);
}

export function writeStoredToken(token){
 if(!TOKEN_RE.test(token))return;
 try{globalThis.sessionStorage?.setItem(TOKEN_KEY,token);}catch{}
 try{globalThis.localStorage?.setItem(TOKEN_KEY,token);}catch{}
}

export function clearStoredToken(){
 try{globalThis.sessionStorage?.removeItem(TOKEN_KEY);}catch{}
 try{globalThis.localStorage?.removeItem(TOKEN_KEY);}catch{}
}

export function hasStoredToken(){return Boolean(readStoredToken());}

export async function restoreSession(api,portal){
 const token=readStoredToken();
 if(!token)return {status:'none'};
 try{
  const me=await api('auth/me',{token});
  if(!me||me.portal!==portal||typeof me.user!=='string'||!me.user||!Array.isArray(me.permissions)){
   clearStoredToken();
   return {status:'none'};
  }
  writeStoredToken(token);
  return {status:'ok',session:{token,me}};
 }catch(error){
  if(error?.status===401||error?.status===403){
   clearStoredToken();
   return {status:'none'};
  }
  return {status:'unavailable'};
 }
}
