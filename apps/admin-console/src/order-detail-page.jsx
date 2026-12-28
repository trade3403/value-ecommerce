import {OrderCover} from './order-cover.jsx';
import {OrderProgress} from './order-progress.jsx';
import {OrderNoteEditor} from './order-note-editor.jsx';
import './order-upgrade.css';
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Collapse,Descriptions,Space,Spin,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {eventKindLabel,eventSourceLabel,mappedLabel} from './display-labels.mjs';

const text=v=>String(v??'—');
const stateLabel=s=>({draft:'待付款',reserved:'待付款',paid:'待发货',shipped:'待收货',received:'已收货',cancelled:'已取消',expired:'已关闭'}[s]??mappedLabel(s,'其他状态'));

export function OrderDetailPage({id,token,onBack,onExpired}){
 const [data,setData]=useState(null),[error,setError]=useState(''),[attempt,retry]=useState(0);
 const heading=useRef(null);
 useEffect(()=>{heading.current?.focus();},[id]);
 useEffect(()=>{const ctrl=new AbortController();setData(null);setError('');
 api('admin/orders/detail?public_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{
  if(!d?.order||d.order.public_id!==id||!Array.isArray(d.items)||!Array.isArray(d.events)||typeof d.truncated!=='boolean')throw Error('INVALID_ORDER');
  if(!ctrl.signal.aborted)setData(d);
 }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(e.status===403?'没有订单访问权限':e.status===404?'订单不存在或不可访问':e.status===422?'订单编号无效':'读取失败，请重试');});
 return()=>ctrl.abort();},[id,token,attempt,onExpired]);
 return <section className="product-detail-page order-detail-workspace" data-testid="order-detail" aria-labelledby="order-detail-title">
  <div className="head"><div><h1 id="order-detail-title" ref={heading} tabIndex={-1}>订单详情</h1><p>订单与支付 / 订单详情 / {id}</p></div><Space wrap><Tag>真实 API · 只读</Tag>
<Button
  htmlType="button"
  onClick={()=>retry(n=>n+1)}
>刷新详情</Button>
<Button aria-label="关闭详情" onClick={onBack}>返回订单列表</Button></Space></div>
  {error?<Alert type="error" message={error} showIcon action={<Button onClick={()=>retry(n=>n+1)}>重试</Button>}/>:!data?<Card><div role="status"><Spin/> 正在读取订单</div></Card>:<>
   <OrderProgress data={data} label={stateLabel(data.order.status)}/>
<nav
  className="v3-order-detail-nav"
  aria-label="订单详情分区"
>
  {[
    ['basic','订单资料'],
    ['delivery','收货信息'],
    ['items','商品明细'],
    ['notes','订单备注'],
    ['payments','支付记录'],
    ['shipping','发货物流'],
    ['events','状态日志']
  ].map(([key,label])=>
    <button
      key={key}
      type="button"
      onClick={()=>document.getElementById(
        'v3-order-'+key
      )?.scrollIntoView({
        block:'start',
        behavior:window.matchMedia(
          '(prefers-reduced-motion: reduce)'
        ).matches?'auto':'smooth'
      })}
    >{label}</button>
  )}
</nav>

<Card id="v3-order-basic" title="订单资料"><Descriptions bordered size="small" column={{xs:1,sm:1,md:2}} items={[
    {key:'id',label:'订单编号',children:data.order.public_id},{key:'status',label:'状态',children:stateLabel(data.order.status)},
    {key:'store',label:'门店',children:text(data.order.store_name)},{key:'total',label:'订单金额',children:text(data.order.total_amount)},
    {key:'merchant',label:'商家',children:text(data.order.merchant_name)},{key:'time',label:'创建时间',children:formatUtcTime(data.order.created_at)},
    {key:'carrier',label:'承运商核验',children:data.carrier_verified?'已核验':'未核验'}
   ]}/></Card>
   <Alert type="info" showIcon message="订单金额、物流登记与收货状态不代表承运商签收、结算或可提现。"/>
   {data.truncated&&<Alert type="warning" message="部分关联记录未显示（每类最多100条）"/>}
   
    <div className="order-information-grid">
     <Card id="v3-order-delivery" title="收货信息">
      {data.delivery?<Descriptions size="small" column={1} items={[
       {key:'name',label:'收货人',children:text(data.delivery.recipient_name)},
       {key:'phone',label:'联系电话',children:text(data.delivery.recipient_phone)},
       {key:'address',label:'收货地址',children:[data.delivery.province_name,data.delivery.city_name,data.delivery.district_name,data.delivery.street_address].filter(Boolean).join(' ')||'—'},
       {key:'postal',label:'邮政编码',children:text(data.delivery.postal_code)}
      ]}/>:<div>暂无收货地址快照</div>}
     </Card>
     
    </div>
    
    <Card id="v3-order-items" title="商品明细"><Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.items} columns={[{title:'商品信息',key:'product',
render:(_,r)=><div className="order-product-with-cover">
<OrderCover
 key={r.cover_url||'empty'}
 url={r.cover_url}
 name={r.product_name_snapshot||r.sku_name_snapshot}
/>
<div style={{minWidth:180}}>
<div style={{fontWeight:500}}>{text(r.product_name_snapshot||r.sku_name_snapshot)}</div><div style={{fontSize:12,color:'#595959',marginTop:4}}>规格：{text(r.spec_label_snapshot)}</div>
{Array.isArray(r.gift_snapshot?.items) && (
  <div style={{
    marginTop:8,padding:'10px 12px',
    background:'#f5f7fa',
    border:'1px solid #e8ebf0',
    borderRadius:8,
    maxWidth:360,whiteSpace:'normal'
  }}>
    <div style={{fontWeight:600,marginBottom:6}}>
      下单时礼包内容
    </div>
    {r.gift_snapshot.items.map(part=>(
      <div key={part.sku_id} style={{
        display:'flex',
        justifyContent:'space-between',
        gap:12,fontSize:13,lineHeight:1.8
      }}>
        <span style={{overflowWrap:'anywhere'}}>
          {part.product_name} {part.spec_label||''}
        </span>
        <span style={{flexShrink:0}}>
          ×{part.total_quantity}
        </span>
      </div>
    ))}
    {!r.gift_snapshot.items.length &&
      <div>无独立组合商品清单</div>}
  </div>
)}
</div></div>},{title:'SKU货号',dataIndex:'sku_code_snapshot',render:text},{title:'单价',dataIndex:'unit_price',align:'right',render:v=>v==null?'—':'¥'+v},{title:'数量',dataIndex:'quantity',render:text},{title:'小计',dataIndex:'line_amount',align:'right',render:v=>v==null?'—':'¥'+v}]}/></Card>
<div className="order-remarks-grid">
<Card id="v3-order-message" title="买家留言">
     <div style={{
      background:'#f5f7fa',
      padding:16,
      borderRadius:4,
      whiteSpace:'pre-wrap',
      overflowWrap:'anywhere'
     }}>
      {data.buyer_message||'暂无买家留言'}
     </div>
    </Card>
    <Card id="v3-order-notes" title="平台内部备注" extra={data.can_edit_note===true&&<OrderNoteEditor key={id} id={id} token={token} current={data.notes?.[0]?.note_text||""} onExpired={onExpired} onSaved={()=>retry(n=>n+1)}/>}>
     <div style={{background:'#f5f7fa',padding:16,borderRadius:4,whiteSpace:'pre-wrap',overflowWrap:'anywhere'}}>
      {data.notes?.length?(data.notes[0].note_text||'备注已清空'):'暂无备注'}
     </div>
     {!!data.notes?.length&&<Collapse style={{marginTop:12}} items={[{
      key:'history',label:'备注修改记录',
      children:<Table size="small" rowKey="id" pagination={false}
       dataSource={data.notes}
       columns={[
        {title:'备注内容',dataIndex:'note_text',render:text},
        {title:'操作人编号',dataIndex:'actor_user_id',render:text},
        {title:'操作时间',dataIndex:'created_at',render:formatUtcTime}
       ]}/>
     }]}/>}
     {data.notes_truncated&&<Alert type="warning" message="部分历史备注未显示"/>}
    </Card>
</div>
<Card id="v3-order-payments" title="支付记录">
      <Table size="small" rowKey="id" pagination={false}
       scroll={{x:'max-content'}}
       dataSource={data.payments||[]}
       locale={{emptyText:'暂无支付记录'}}
       columns={[
        {title:'支付渠道',dataIndex:'payment_channel',render:v=>({local_test:'本地测试支付',wechat:'微信支付'}[v]||text(v))},
        {title:'申请金额',dataIndex:'requested_amount',render:text},
        {title:'核验状态',dataIndex:'state',render:v=>v==='verified_paid'?<Tag color="green">已核验支付</Tag>:mappedLabel(v,'未确认支付')},
        {title:'核验时间',dataIndex:'verified_at',render:formatUtcTime}
       ]}/>
      {data.payments_truncated&&<Alert type="warning" message="部分支付记录未显示"/>}
     </Card>

    
   
   <Card id="v3-order-shipping" title="发货物流"><Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.shipments||[]} locale={{emptyText:'暂无发货记录'}} columns={[{title:'发货编号',dataIndex:'id'},{title:'承运商',dataIndex:'carrier_code'},{title:'运单号',dataIndex:'tracking_number'},{title:'状态',dataIndex:'state',render:stateLabel},{title:'发货时间',dataIndex:'shipped_at',render:formatUtcTime}]}/></Card>
   {(data.shipments||[]).map(s=><Card key={'ev-'+s.id} title={'物流事件 · '+s.id} size="small"><Table size="small" rowKey="id" pagination={false} dataSource={s.events||[]} columns={[{title:'事件',dataIndex:'event_kind',render:eventKindLabel},{title:'来源',dataIndex:'event_source',render:eventSourceLabel},{title:'发生时间',dataIndex:'occurred_at',render:formatUtcTime},{title:'核验时间',dataIndex:'verified_at',render:formatUtcTime}]}/></Card>)}
   <Card id="v3-order-events" title="状态日志"><Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.events} columns={[{title:'原状态',dataIndex:'from_status',render:stateLabel},{title:'新状态',dataIndex:'to_status',render:stateLabel},{title:'时间',dataIndex:'created_at',render:formatUtcTime}]}/></Card>
   <Collapse items={[{key:"inventory",label:"库存预占记录（内部记录）",children:<><Table scroll={{x:'max-content'}} size="small" rowKey="sku_id" pagination={false} dataSource={data.reservations||[]} columns={[{title:'SKU编号',dataIndex:'sku_id'},{title:'数量',dataIndex:'quantity',render:text},{title:'释放状态',dataIndex:'released_at',render:v=>v?'已释放':'预占中'}]}/></>}]} />
  </>}
 </section>;
}
