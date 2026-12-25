
import {
 OrderSearchBar,emptyOrderFilter,orderFilterQuery
} from './order-search-bar.jsx';
import {OrderMetrics,OrderProductSummary,OrderPaymentTag,OrderStatusTag} from './order-list-ui.jsx';
import './order-upgrade.css';
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Space,Table,Tag,Tabs,Pagination} from 'antd';
import {api} from './api.mjs';
import {parseOrderRoute,orderRoute} from './order-route.mjs';
import {OrderDetailPage} from './order-detail-page.jsx';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入信息':e.status===503?'订单资料暂不可用':'服务暂不可用，请稍后重试';
const stateLabel=s=>({draft:'待付款',reserved:'待付款',pending_payment:'待付款',business_all:'全部订单',paid:'待发货',shipped:'待收货',received:'已收货',cancelled:'已取消',expired:'已关闭'}[s]??mappedLabel(s,'其他状态'));
const STATUS_OPTS=['business_all','pending_payment','paid','shipped','received','cancelled','expired'];

export function OrderWorkspace({token,onExpired}){
 const [filter,setFilter]=useState({...emptyOrderFilter});

 const [route,setRoute]=useState(()=>parseOrderRoute(location.hash)||{id:null,page:1,size:10,status:''});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseOrderRoute(location.hash)||{id:null,page:1,size:10,status:''});},[]);
 useEffect(()=>{if(!parseOrderRoute(location.hash))go(orderRoute(null,1,10,''),true);const sync=()=>setRoute(parseOrderRoute(location.hash)||{id:null,page:1,size:10,status:''});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card title="订单列表"><Alert type="error" showIcon message="订单编号无效"/><Button aria-label="返回订单列表" onClick={()=>go(orderRoute(null,route.page,route.size,route.status))}>返回列表</Button></Card>;
 if(route.id)return <OrderDetailPage id={route.id} token={token} onExpired={onExpired} onBack={()=>go(orderRoute(null,route.page,route.size,route.status))}/>;
 return <OrderList filter={filter} setFilter={setFilter} route={route} token={token} onExpired={onExpired} onOpen={(id,page,size,status)=>go(orderRoute(id,page,size,status))} onPage={(page,size,status)=>go(orderRoute(null,page,size,status),true)}/>;
}

function OrderList({route,token,onExpired,onOpen,onPage,filter,setFilter}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,status=route?.status||'';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  const q='admin/orders?page='+page+'&page_size='+size+('&status='+encodeURIComponent(status||'business_all'))+orderFilterQuery(filter);
  api(q,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,status,refresh,onExpired,filter]);
 const columns=[{title:'订单编号',dataIndex:'public_id'},{title:'商家',dataIndex:'merchant_name'},{title:'商品信息',key:'product',render:(_,r)=><OrderProductSummary record={r}/>},{title:'支付核验',dataIndex:'payment_verified',render:v=><OrderPaymentTag value={v}/>},{title:'订单金额',dataIndex:'total_amount',align:'right',render:v=><span className="order-list-amount">{v==null?'—':'¥'+v}</span>},{title:'状态',dataIndex:'status',render:v=><Tag color={({
 paid:'green',
 shipped:'blue',
 received:'green',
 cancelled:'red',
 expired:'default',
 reserved:'orange'
})[v]||'default'}>{stateLabel(v)}</Tag>},{title:'创建时间',dataIndex:'created_at',render:formatUtcTime},{title:'操作',key:'detail',fixed:'right',render:(_,r)=><Button type="link" aria-label={'查看详情 '+r.public_id} onClick={()=>onOpen(r.public_id,page,size,status)}>查看详情</Button>}];
 return <Card className="order-list-workspace" title="订单列表" extra={<Space><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  

  
            <OrderSearchBar
             value={filter}
             busy={busy}
             onSearch={v=>{
              setFilter(v);
              onPage(1,size,status);
             }}
            />
            <OrderMetrics token={token} portal="admin" refresh={refresh}/>
  <Tabs
   activeKey={status||'business_all'}
   onChange={v=>onPage(1,size,v==='business_all'?'business_all':v)}
   items={STATUS_OPTS.map(v=>({
    key:v||'all',
    label:v==='business_all'?'全部订单':stateLabel(v)
   }))}
  />

  {error&&<Alert type="error" showIcon message={error}/>}
  <Table locale={{
                    emptyText:error?'订单读取失败':
                    busy?'正在读取':'暂无匹配订单'
                }} size="small" scroll={{x:'max-content'}} rowKey="public_id" loading={busy} columns={columns} dataSource={rows} pagination={false}/>

  <div className="order-list-pagination">
   <Pagination showLessItems
    current={page}
    pageSize={size}
    total={error?0:Math.min(total,10000*size)}
    showSizeChanger
    showQuickJumper
    pageSizeOptions={[10,20,50,100]}
    showTotal={n=>`共 ${n} 条`}
    disabled={busy||Boolean(error)}
    onChange={(p,n)=>onPage(
     n!==size?1:p,n,status
    )}
   />
  </div>

 </Card>;
}
