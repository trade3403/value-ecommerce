import React,{useState,useEffect,useCallback} from 'react';
import {Alert,Button,Spin} from 'antd';
import {api,portal} from './api.mjs';
import {clearStoredToken,hasStoredToken,restoreSession,writeStoredToken} from './session-store.mjs';

export function usePersistedSession(){
 const [session,setSession]=useState(null);
 const [restoring,setRestoring]=useState(()=>hasStoredToken());
 const [restoreError,setRestoreError]=useState('');
 const enter=useCallback(next=>{if(next?.token)writeStoredToken(next.token);setSession(next);setRestoreError('');},[]);
 const forget=useCallback(()=>{clearStoredToken();setSession(null);},[]);
 const retryRestore=useCallback(()=>{setRestoreError('');setRestoring(true);},[]);
 useEffect(()=>{
  if(!restoring)return undefined;
  let cancelled=false;
  restoreSession(api,portal).then(result=>{
   if(cancelled)return;
   if(result.status==='ok')setSession(result.session);
   else if(result.status==='unavailable')setRestoreError('暂时无法恢复登录，请重试');
   setRestoring(false);
  });
  return()=>{cancelled=true;};
 },[restoring]);
 return {session,enter,forget,restoring,restoreError,retryRestore};
}

export function SessionRestoreScreen({error,onRetry}){
 if(error)return <main className="login-wrap"><section className="login-card"><h1>价值电商平台</h1><Alert type="error" showIcon message={error} role="alert"/><Button type="primary" htmlType="button" onClick={onRetry} style={{marginTop:16}}>重试恢复登录</Button></section></main>;
 return <main className="login-wrap" role="status" aria-live="polite"><div style={{textAlign:'center'}}><Spin size="large"/><p>正在恢复登录</p></div></main>;
}
