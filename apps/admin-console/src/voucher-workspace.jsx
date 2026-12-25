import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Space,Spin,Table,Tag,Pagination,Tabs} from 'antd';
import {api} from './api.mjs';
import {parseVoucherRoute,voucherRoute} from './ledger-route.mjs';
import {financeLabel,voucherKindLabel,voucherStateLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入信息':e.status===503?'消费券资料暂不可用':'服务暂不可用，请稍后重试';
const ownerLabel=v=>financeLabel(v);
const kindLabel=v=>voucherKindLabel(v);
const OWNER_OPTS=['','user','merchant'];

export function VoucherWorkspace({token,onExpired,portal='admin'}){
 const [route,setRoute]=useState(()=>parseVoucherRoute(location.hash)||{id:null,page:1,size:10,owner_type:''});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseVoucherRoute(location.hash)||{id:null,page:1,size:10,owner_type:''});},[]);
 useEffect(()=>{if(!parseVoucherRoute(location.hash))go(voucherRoute(null,1,10,''),true);const sync=()=>setRoute(parseVoucherRoute(location.hash)||{id:null,page:1,size:10,owner_type:''});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card className="v3-ledger-list" title="消费券账户"><Alert type="error" showIcon message="账户编号无效"/><Button aria-label="返回消费券列表" onClick={()=>go(voucherRoute(null,route.page,route.size,route.owner_type))}>返回列表</Button></Card>;
 if(route.id)return <AccountDetail id={route.id} token={token} onExpired={onExpired} portal={portal} onBack={()=>go(voucherRoute(null,route.page,route.size,route.owner_type))}/>;
 return <AccountList route={route} token={token} onExpired={onExpired} portal={portal} onOpen={(id,page,size,owner)=>go(voucherRoute(id,page,size,owner))} onPage={(page,size,owner)=>go(voucherRoute(null,page,size,owner),true)}/>;
}

function AccountList({route,token,onExpired,portal,onOpen,onPage}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,owner=route?.owner_type||'';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  const q=portal+'/voucher-accounts?page='+page+'&page_size='+size+(portal==='admin'&&owner?'&owner_type='+encodeURIComponent(owner):'');
  api(q,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,owner,refresh,onExpired,portal]);
 const columns=[{title:'账户编号',dataIndex:'account_id'},{title:'主体类型',dataIndex:'owner_type',render:ownerLabel},{title:'主体编号',dataIndex:'owner_public_id'},{title:'余额（内部单位）',dataIndex:'balance_units'},{title:'创建时间',dataIndex:'created_at',render:formatUtcTime},{title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'查看消费券账户 '+r.account_id} onClick={()=>onOpen(r.account_id,page,size,owner)}>查看详情</Button>}];
 return <Card className="v3-ledger-list" title="消费券账户" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="消费券账户只读。余额按内部单位记账，不代表可以抵扣订单现金。"/>
  {portal==='admin'&&
<Tabs
  aria-label="消费券账户主体筛选"
  activeKey={owner||'all'}
  items={[
    {key:'all',label:'全部账户'},
    {key:'user',label:'用户账户'},
    {key:'merchant',label:'商家账户'}
  ]}
  onChange={key=>onPage(
    1,size,key==='all'?'':key
  )}
/>
}
  {error&&<Alert type="error" showIcon message={error}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="account_id" loading={busy} columns={columns} dataSource={rows} pagination={false}/>
  
<div className="v3-user-pagination">
  <span data-testid="page-summary">
    {error?'总数未读取':'共 '+total+' 条账户记录'}
  </span>
  <Pagination
    aria-label="消费券账户分页"
    current={page}
    pageSize={size}
    total={error?0:Math.min(total,10000*size)}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(
      s===size?p:1,s,owner
    )}
  />
</div>

 </Card>;
}

function AccountDetail({id,token,onExpired,portal,onBack}){
const [detailRevision,setDetailRevision]=useState(0);

 const [data,setData]=useState(null),[error,setError]=useState('');
 useEffect(()=>{setData(null);setError("");const ctrl=new AbortController();api(portal+'/voucher-accounts/detail?account_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired,portal,detailRevision]);
 return <Card className="v3-ledger-detail" title="消费券账户详情" extra={
<Space wrap>
  <Button
    onClick={()=>setDetailRevision(n=>n+1)}
  >刷新详情</Button>
  <Button
    aria-label="返回消费券列表"
    onClick={onBack}
  >返回列表</Button>
</Space>
} data-testid="voucher-detail">
  <Alert type="info" showIcon style={{marginBottom:12}} message="只读。这里只展示消费券账户和记录，不代表可以抵扣订单现金。"/>
  {error?<Alert type="error" message={error}/>:!data?<Spin/>:<>
   <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'账户编号',children:data.account.account_id},{key:'owner',label:'主体',children:ownerLabel(data.account.owner_type)+' · '+data.account.owner_public_id},
    {key:'balance',label:'余额（内部单位）',children:data.account.balance_units},{key:'redeem',label:'可核销',children:data.redeemable?'是':'否'}
   ]}/>
   {data.truncated&&<Alert type="warning" style={{marginTop:12}} message="部分记录未显示（最多100条）"/>}
   <h3>消费券记录</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.intents} columns={[{title:'类型',dataIndex:'event_kind',render:kindLabel},{title:'计划数量',dataIndex:'planned_units'},{title:'状态',dataIndex:'state',render:voucherStateLabel},{title:'时间',dataIndex:'created_at',render:formatUtcTime}]} locale={{emptyText:'暂无消费券记录'}}/>
  </>}
 </Card>;
}
