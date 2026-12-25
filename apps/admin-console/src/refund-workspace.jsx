import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Space,Spin,Table,Tag,Tabs,Pagination} from 'antd';
import {api} from './api.mjs';
import {parseRefundRoute,refundRoute} from './refund-route.mjs';
import {eventKindLabel,mappedLabel,reasonCodeLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入信息':e.status===503?'售后退款资料暂不可用':'服务暂不可用，请稍后重试';
const stateLabels={submitted:'待商家审核',approved:'已通过',rejected:'已拒绝',dispatch_pending:'退款执行中',verified_refunded:'渠道退款已核验',awaiting_merchant_review:'待商家审核',awaiting_dispatch_claim:'待退款认领',closed_rejected:'已拒绝关闭',provider_query_required:'需渠道查询核验',verified_observation_pending_application:'已观察待应用',verified_refund_applied:'退款证据已应用',manual_reconciliation:'需人工对账',draft:'草稿'};
const label=v=>stateLabels[v]??mappedLabel(v,'其他状态');
const STATE_OPTS=['','submitted','approved','rejected','dispatch_pending','verified_refunded'];

export function RefundWorkspace({token,onExpired}){
 const [route,setRoute]=useState(()=>parseRefundRoute(location.hash)||{id:null,page:1,size:10,state:''});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseRefundRoute(location.hash)||{id:null,page:1,size:10,state:''});},[]);
 useEffect(()=>{if(!parseRefundRoute(location.hash))go(refundRoute(null,1,10,''),true);const sync=()=>setRoute(parseRefundRoute(location.hash)||{id:null,page:1,size:10,state:''});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card title="售后退款"><Alert type="error" showIcon message="退款编号无效"/><Button aria-label="返回退款列表" onClick={()=>go(refundRoute(null,route.page,route.size,route.state))}>返回列表</Button></Card>;
 if(route.id)return <RefundDetail id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onBack={()=>go(refundRoute(null,route.page,route.size,route.state))}/>;
 return <RefundList route={route} token={token} onExpired={onExpired} onOpen={(id,page,size,state)=>go(refundRoute(id,page,size,state))} onPage={(page,size,state)=>go(refundRoute(null,page,size,state),true)}/>;
}

function RefundList({route,token,onExpired,onOpen,onPage}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,state=route?.state||'';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  const q='admin/refund-requests?page='+page+'&page_size='+size+(state?'&state='+encodeURIComponent(state):'');
  api(q,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,state,refresh,onExpired]);
 const columns=[{title:'退款编号',dataIndex:'id'},{title:'商家编号',dataIndex:'merchant_public_id'},{title:'订单编号',dataIndex:'order_public_id'},{title:'买家编号',dataIndex:'buyer_public_id'},{title:'申请金额',dataIndex:'requested_amount'},{title:'币种',dataIndex:'currency_code'},{title:'状态',dataIndex:'state',render:label},{title:'申请时间',dataIndex:'submitted_at',render:formatUtcTime},{title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'查看退款详情 '+r.id} onClick={()=>onOpen(r.id,page,size,state)}>查看详情</Button>}];
 return <Card className="v3-refund-list" title="退款审核" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="售后退款真实记录。渠道核验不等于资金已到账；库存回补与订单退款态按已确认规则推进，未确认项保持隔离。"/>
  
<Tabs
  aria-label="退款状态筛选"
  activeKey={state||'all'}
  items={STATE_OPTS.map(s=>({
    key:s||'all',
    label:s?label(s):'全部退款'
  }))}
  onChange={s=>onPage(
    1,size,s==='all'?'':s
  )}
/>

  {error&&<Alert type="error" showIcon message={error}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} columns={columns} dataSource={rows} pagination={false}/>
  
<div className="v3-user-pagination">
  <span data-testid="page-summary">
    {error?'总数未读取':'共 '+total+' 条退款记录'}
  </span>
  <Pagination
    aria-label="售后退款分页"
    current={page}
    pageSize={size}
    total={Math.min(total,10000*size)}
    showSizeChanger
    showQuickJumper
    showLessItems
    pageSizeOptions={[10,20,50,100]}
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(s===size?p:1,s,state)}
  />
</div>

 </Card>;
}

function RefundDetail({id,page,size,token,onExpired,onBack}){
 const [data,setData]=useState(null),[error,setError]=useState('');
 useEffect(()=>{const ctrl=new AbortController();api('admin/refund-requests/detail?refund_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired]);
 return <Card className="v3-refund-detail" title="退款详情" extra={<Button aria-label="返回退款列表" onClick={onBack}>返回列表</Button>} data-testid="refund-detail">
  <Alert type="info" showIcon style={{marginBottom:12}} message="只读运营视图。异常对账分类不授权重发渠道退款，也不表示库存或订单已变更。"/>
  {error?<Alert type="error" message={error}/>:!data?<Spin/>:<>
   <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'退款编号',children:data.request.id},{key:'merchant',label:'商家编号',children:data.request.merchant_public_id},
    {key:'order',label:'订单编号',children:data.request.order_public_id},{key:'kind',label:'申请类型',children:data.request.request_kind==='refund'?'明细退款':data.request.request_kind==='full_order'?'整单退款':data.request.request_kind},{key:'order_status',label:'订单状态',children:data.request.order_status},
    {key:'buyer',label:'买家编号',children:data.request.buyer_public_id},{key:'amount',label:'申请金额',children:data.request.requested_amount+' '+data.request.currency_code},
    {key:'state',label:'退款状态',children:label(data.request.state)},{key:'recovery',label:'对账分类',children:label(data.recovery_status)},
    {key:'reviewer',label:'审核人',children:data.request.reviewer_public_id||'—'},{key:'submitted',label:'申请时间',children:formatUtcTime(data.request.submitted_at)}
   ]}/>
   {data.truncated&&<Alert type="warning" style={{marginTop:12}} message="部分明细未显示（最多100条）"/>}
   <h3>退款明细</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="order_item_id" pagination={false} dataSource={data.items} columns={[{title:'商品快照',dataIndex:'sku_name_snapshot'},{title:'数量',dataIndex:'requested_quantity'},{title:'金额',dataIndex:'requested_amount'}]}/>
   <h3>退货物流草稿</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.return_shipments} columns={[{title:'承运商',dataIndex:'carrier_code'},{title:'运单号',dataIndex:'tracking_number'},{title:'状态',dataIndex:'state',render:label},{title:'创建时间',dataIndex:'created_at',render:formatUtcTime}]} locale={{emptyText:'暂无退货物流草稿'}}/>
   <h3>操作审计</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.events} columns={[{title:'操作人',dataIndex:'actor_public_id'},{title:'事件',dataIndex:'event_kind',render:eventKindLabel},{title:'原状态',dataIndex:'from_state',render:label},{title:'新状态',dataIndex:'to_state',render:label},{title:'原因',dataIndex:'reason_code',render:reasonCodeLabel},{title:'时间',dataIndex:'created_at',render:formatUtcTime}]}/>
  </>}
 </Card>;
}
