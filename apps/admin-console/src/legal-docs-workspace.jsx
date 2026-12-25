import {businessDialog} from './business-dialog.mjs';
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Input,Space,Spin,Switch,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {legalDocsRoute,parseLegalRoute} from './legal-docs-route.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===404?'协议文档不存在':e.status===422?'请核对标题、版本号和正文后再保存':e.status===503?'协议配置暂不可用':'服务暂不可用，请稍后重试';
const labelFor=key=>key==='privacy'?'隐私政策':'用户协议';

function useDirtyGuard(dirty,onDirty){
 useEffect(()=>{onDirty?.(dirty);const unload=e=>{if(dirty){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);return()=>{window.removeEventListener('beforeunload',unload);onDirty?.(false);};},[dirty,onDirty]);
}

export function LegalDocsWorkspace({token,onExpired,onDirty}){
 const [route,setRoute]=useState(()=>parseLegalRoute(location.hash)||{kind:'list'});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseLegalRoute(location.hash)||{kind:'list'});},[]);
 useEffect(()=>{
  if(!parseLegalRoute(location.hash))go(legalDocsRoute(),true);
  const sync=()=>setRoute(parseLegalRoute(location.hash)||{kind:'list'});
  window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);
  return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};
 },[go]);
 if(route.kind==='invalid')return <Card title="用户协议"><Alert type="error" showIcon message="协议地址无效"/><Button aria-label="返回协议列表" onClick={()=>go(legalDocsRoute())}>返回协议列表</Button></Card>;
 if(route.kind==='edit')return <LegalDocEditor docKey={route.doc_key} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(legalDocsRoute())}/>;
 return <LegalDocsList token={token} onExpired={onExpired} onOpen={key=>go(legalDocsRoute('edit',key))}/>;
}

function LegalDocsList({token,onExpired,onOpen}){
 const [items,setItems]=useState([]),[loading,setLoading]=useState(true),[error,setError]=useState(''),[refresh,setRefresh]=useState(0);
 useEffect(()=>{
  const ctrl=new AbortController();setLoading(true);setError('');
  api('admin/legal-documents',{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setItems(d.items||[]);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[token,refresh,onExpired]);
 return <Card title="用户协议与隐私政策" extra={<Button aria-label="刷新协议列表" disabled={loading} onClick={()=>setRefresh(x=>x+1)}>刷新</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="这里保存消费者端展示的用户协议和隐私政策。发布后立即在对应页面显示；取消发布后前台不再展示正文。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {loading?<Spin/>:<Table scroll={{x:'max-content'}} rowKey="doc_key" pagination={false} dataSource={items} locale={{emptyText:'暂无协议文档'}} columns={[
   {title:'文档',dataIndex:'doc_key',render:v=>labelFor(v)},
   {title:'标题',dataIndex:'title'},
   {title:'版本',dataIndex:'version_label'},
   {title:'状态',dataIndex:'published',render:v=>v?<Tag color="green">已发布</Tag>:<Tag>未发布</Tag>},
   {title:'正文字数',dataIndex:'body_length'},
   {title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},
   {title:'操作',key:'ops',render:(_,r)=><Button type="link" aria-label={'编辑'+labelFor(r.doc_key)} onClick={()=>onOpen(r.doc_key)}>编辑</Button>}
  ]}/>}
 </Card>;
}

function LegalDocEditor({docKey,token,onExpired,onDirty,onBack}){
 const [data,setData]=useState(null),[title,setTitle]=useState(''),[version,setVersion]=useState(''),[body,setBody]=useState(''),[published,setPublished]=useState(true);
 const [error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(true);
 const dirty=!!data&&(title!==(data.title||'')||version!==(data.version_label||'')||body!==(data.body_text||'')||published!==!!data.published);
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{
  const ctrl=new AbortController();setLoading(true);setError('');setSaved('');
  api('admin/legal-documents/detail?doc_key='+encodeURIComponent(docKey),{token,signal:ctrl.signal}).then(d=>{
   if(ctrl.signal.aborted)return;
   setData(d);setTitle(d.title||'');setVersion(d.version_label||'');setBody(d.body_text||'');setPublished(!!d.published);
  }).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[docKey,token,onExpired]);
 function restore(){
  if(!data)return;
  setTitle(data.title||'');setVersion(data.version_label||'');setBody(data.body_text||'');setPublished(!!data.published);setSaved('');setError('');
 }
 async function save(){
  setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/legal-documents/save',{token,body:{doc_key:docKey,title:title.trim(),version_label:version.trim(),body_text:body,published}});
   setData(d);setTitle(d.title||'');setVersion(d.version_label||'');setBody(d.body_text||'');setPublished(!!d.published);
   setSaved(d.published?'已保存并发布，消费者端将展示当前正文。':'已保存为未发布，消费者端暂不展示正文。');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function cancel(){
  if(dirty&&!(await businessDialog.leave('有未保存的协议内容，确定离开？')))return;
  onDirty?.(false);onBack();
 }
 return <Card title={'编辑'+labelFor(docKey)} extra={<Button aria-label="返回协议列表" onClick={cancel}>返回列表</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="正文按纯文本保存，空行分段。消费者端不会执行 HTML。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {loading||!data?<Spin/>:<form onSubmit={e=>{e.preventDefault();save();}}>
   <label htmlFor="legal-title">标题</label>
   <Input id="legal-title" aria-label="协议标题" value={title} maxLength={80} onChange={e=>setTitle(e.target.value)} style={{maxWidth:420,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="legal-version">版本号</label>
   <Input id="legal-version" aria-label="协议版本号" value={version} maxLength={32} onChange={e=>setVersion(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <Space style={{marginBottom:12}}><span>向消费者发布</span><Switch checked={published} onChange={setPublished} aria-label="向消费者发布协议"/></Space>
   <label htmlFor="legal-body">正文</label>
   <Input.TextArea id="legal-body" aria-label="协议正文" value={body} onChange={e=>setBody(e.target.value)} rows={18} style={{display:'block',margin:'8px 0 16px'}}/>
   <Space>
    <Button type="primary" htmlType="submit" aria-label="保存协议" loading={busy}>保存</Button>
    <Button aria-label="取消并返回协议列表" onClick={cancel}>取消</Button>
    <Button aria-label="恢复为已保存内容" disabled={!dirty||busy} onClick={restore}>恢复</Button>
   </Space>
  </form>}
 </Card>;
}
