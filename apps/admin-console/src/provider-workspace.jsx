import {businessDialog} from "./business-dialog.mjs";
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Descriptions,Space,Spin,Table,Tag,Pagination,Tabs} from 'antd';
import {api} from './api.mjs';
import {parseProviderRoute,providerRoute} from './provider-route.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入信息':e.status===503?'服务商资料暂不可用':'服务暂不可用，请稍后重试';
const statusLabel=v=>Number(v)===1?'启用':Number(v)===0?'停用':String(v??'—');

export function ProviderWorkspace({token,onExpired}){
 const [route,setRoute]=useState(()=>parseProviderRoute(location.hash)||{id:null,page:1,size:10,status:''});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseProviderRoute(location.hash)||{id:null,page:1,size:10,status:''});},[]);
 useEffect(()=>{if(!parseProviderRoute(location.hash))go(providerRoute(null,1,10,''),true);const sync=()=>setRoute(parseProviderRoute(location.hash)||{id:null,page:1,size:10,status:''});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card className="v3-provider-list" title="服务商列表"><Alert type="error" showIcon message="服务商编号无效"/><Button aria-label="返回服务商列表" onClick={()=>go(providerRoute(null,route.page,route.size,route.status))}>返回列表</Button></Card>;
 if(route.id)return <ProviderDetail id={route.id} page={route.page} size={route.size} status={route.status} token={token} onExpired={onExpired} onBack={()=>go(providerRoute(null,route.page,route.size,route.status))} onChanged={()=>go(providerRoute(route.id,route.page,route.size,route.status),true)}/>;
 return <ProviderList route={route} token={token} onExpired={onExpired} onOpen={(id,page,size,status)=>go(providerRoute(id,page,size,status))} onPage={(page,size,status)=>go(providerRoute(null,page,size,status),true)}/>;
}

function ProviderList({route,token,onExpired,onOpen,onPage}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,status=route?.status||'';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  const q='admin/providers?page='+page+'&page_size='+size+(status!==''?'&status='+encodeURIComponent(status):'');
  api(q,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,status,refresh,onExpired]);
 const columns=[{title:'服务商编号',dataIndex:'id'},{title:'用户编号',dataIndex:'user_public_id'},{title:'状态',dataIndex:'status',render:statusLabel},{title:'关联区域数',dataIndex:'region_count'},{title:'团队数',dataIndex:'team_count'},{title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'查看服务商详情 '+r.id} onClick={()=>onOpen(r.id,page,size,status)}>查看详情</Button>}];
 return <Card className="v3-provider-list" title="服务商列表" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="可启用/停用服务商主体；不开放分佣、职级奖励、结算打款或区域树写入。"/>
  
<Tabs
  aria-label="服务商状态筛选"
  activeKey={status||'all'}
  items={[
    {key:'all',label:'全部服务商'},
    {key:'1',label:'已启用'},
    {key:'0',label:'已停用'}
  ]}
  onChange={key=>onPage(
    1,size,key==='all'?'':key
  )}
/>

  {error&&<Alert type="error" showIcon message={error}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} columns={columns} dataSource={rows} pagination={false}/>
  
<div className="v3-user-pagination">
  <span data-testid="page-summary">
    {error?'总数未读取':'共 '+total+' 条服务商记录'}
  </span>
  <Pagination
    aria-label="服务商列表分页"
    current={page}
    pageSize={size}
    total={Math.min(total,10000*size)}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(s===size?p:1,s,status)}
  />
</div>

 </Card>;
}

function ProviderDetail({id,token,onExpired,onBack,onChanged}){
const statusLock=useRef(false);
const [detailRevision,setDetailRevision]=useState(0);

 const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[actionError,setActionError]=useState('');
 const load=useCallback(()=>{const ctrl=new AbortController();setError("");setData(null);api('admin/providers/detail?provider_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired,detailRevision]);
 useEffect(()=>load(),[load]);
 async function setStatus(status){
  if(statusLock.current||busy||!data?.provider)return;
if(Number(data.provider.status)===status)return;
if(!(await businessDialog.confirm(status===1
      ?'确认启用该服务商？仅变更主体状态。'
      :'确认停用该服务商？仅变更主体状态。')))return;
statusLock.current=true;
setBusy(true);setActionError('');
  try{
   await api('admin/providers/status',{token,body:{provider_id:id,status,reason_code:status===1?'platform_enable':'platform_disable'}});
   setData(null);onChanged();setDetailRevision(n=>n+1);
  }catch(e){setActionError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{statusLock.current=false;setBusy(false);}
 }
 return <Card className="v3-provider-detail" title="服务商详情" extra={
<Space wrap>
  <Button
    disabled={busy}
    onClick={()=>setDetailRevision(n=>n+1)}
  >刷新详情</Button>
  <Button
    disabled={busy}
    aria-label="返回服务商列表"
    onClick={onBack}
  >返回列表</Button>
</Space>
} data-testid="provider-detail">
  <Alert type="info" showIcon style={{marginBottom:12}} message="启用/停用仅变更服务商主体状态。分佣比例在「结算与分佣」后台配置并随结算单计算；银行打款未接前 funds_moved 保持否。"/>
  {error?<Alert type="error" message={error}/>:!data?<Spin/>:<>
   <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'服务商编号',children:data.provider.id},{key:'user',label:'用户编号',children:data.provider.user_public_id},
    {key:'status',label:'状态',children:statusLabel(data.provider.status)},{key:'regions',label:'区域数',children:data.provider.region_count},
    {key:'teams',label:'团队数',children:data.provider.team_count},{key:'members',label:'成员关联数',children:data.provider.membership_count}
   ]}/>
   {data.truncated&&<Alert type="warning" style={{marginTop:12}} message="部分区域/团队未显示（最多100条）"/>}
   <h3>关联区域</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.regions} columns={[{title:'编码',dataIndex:'code'},{title:'名称',dataIndex:'name'},{title:'层级',dataIndex:'level'}]} locale={{emptyText:'暂无区域'}}/>
   <h3>团队</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.teams} columns={[{title:'名称',dataIndex:'name'},{title:'上级',dataIndex:'parent_name'},{title:'成员数',dataIndex:'membership_count'}]} locale={{emptyText:'暂无团队'}}/>
   <Card size="small" style={{marginTop:16}} title="主体状态">
    {actionError&&<Alert type="error" showIcon message={actionError} style={{marginBottom:12}}/>}
    <Space wrap>
     <Button type="primary" disabled={busy||Number(data.provider.status)===1} aria-label="启用服务商" onClick={()=>setStatus(1)}>启用</Button>
     <Button danger disabled={busy||Number(data.provider.status)===0} aria-label="停用服务商" onClick={()=>setStatus(0)}>停用</Button>
    </Space>
   </Card>
  </>}
 </Card>;
}
