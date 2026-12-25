import {OrderCover} from './order-cover.jsx';

import React,{useEffect,useState} from 'react';
import {Alert,Tag} from 'antd';
import {
 ShoppingCartOutlined,
 WalletOutlined,
 CarOutlined,
 CheckCircleOutlined
} from '@ant-design/icons';
import {api} from './api.mjs';

const metrics=[
 {key:'all',label:'全部订单',
  status:'business_all',
  icon:ShoppingCartOutlined,color:'purple'},
 {key:'pending',label:'待付款订单',
  status:'pending_payment',
  icon:WalletOutlined,color:'pink'},
 {key:'paid',label:'待发货订单',
  status:'paid',
  icon:CheckCircleOutlined,color:'cyan'},
 {key:'shipped',label:'待收货订单',
  status:'shipped',
  icon:CarOutlined,color:'green'}
];

export function OrderMetrics({token,portal,refresh}){
 const [values,setValues]=useState(null);
 const [failed,setFailed]=useState(false);

 useEffect(()=>{
  const ctrl=new AbortController();
  setValues(null);
  setFailed(false);

  Promise.all(metrics.map(async m=>{
   const q=portal+'/orders?page=1&page_size=1'
    +(m.status?'&status='+m.status:'');
   const d=await api(q,{token,signal:ctrl.signal});

   if(!Number.isSafeInteger(d.total)||d.total<0)
    throw new Error('INVALID_TOTAL');

   return [m.key,d.total];
  })).then(entries=>{
   if(!ctrl.signal.aborted)
    setValues(Object.fromEntries(entries));
  }).catch(()=>{
   if(!ctrl.signal.aborted)setFailed(true);
  });

  return()=>ctrl.abort();
 },[token,portal,refresh]);

 return <>
  <div className="order-metrics">
   {metrics.map(m=>{
    const Icon=m.icon;
    return <div className="order-metric" key={m.key}>
     <div className={'order-metric-icon '+m.color}><Icon/></div>
     <div>
      <div className="order-metric-label">{m.label}</div>
      <div className="order-metric-value">
       {values?values[m.key].toLocaleString('zh-CN'):'—'}
      </div>
     </div>
    </div>;
   })}
  </div>
  {failed&&<Alert type="warning" showIcon
   message="订单统计暂不可用，请刷新重试"/>}
 </>;
}

export function OrderProductSummary({record:r}){
 
 return <div className="order-product-with-cover">
  <OrderCover
   key={r.cover_url||'empty'}
   url={r.cover_url}
   name={r.product_name}
  />
  <div className="order-product-summary">

  <div className="order-product-name">
   {r.product_name||'暂无商品快照'}
  </div>
  {r.spec_label&&<div className="order-product-spec">
   规格：{r.spec_label}
  </div>}
  <div className="order-product-spec">
   {r.item_count==null?'':r.item_count+'项商品'}
   {r.total_quantity==null?'':' · 共'+r.total_quantity+'件'}
  </div>
 </div></div>;
}

export function OrderPaymentTag({value}){
 return String(value)==='1'
  ?<Tag color="green">已核验支付</Tag>
  :<Tag>未见核验记录</Tag>;
}

export function OrderStatusTag({value,label}){
 const colors={
  draft:'orange',
  reserved:'orange',
  paid:'green',
  shipped:'blue',
  received:'green',
  cancelled:'red',
  expired:'default'
 };

 return <Tag color={colors[value]||'default'}>{label}</Tag>;
}
