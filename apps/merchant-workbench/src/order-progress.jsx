
import React from 'react';
import {Card,Steps,Tag} from 'antd';

const steps=[
 {title:'提交订单'},
 {title:'支付完成'},
 {title:'商家发货'},
 {title:'确认收货'}
];

export function OrderProgress({data,label}){
 const order=data.order;
 const businessLabel={
  draft:'待付款',
  reserved:'待付款',
  paid:'待发货',
  shipped:'待收货',
  received:'已收货',
  cancelled:'已取消',
  expired:'已关闭'
 }[order.status]||label;

 const positions={
  draft:0,
  reserved:0,
  paid:1,
  shipped:2,
  received:3
 };

 const current=positions[order.status];
 const stopped=['cancelled','expired'].includes(order.status);

 const verified=(data.payments||[])
  .some(p=>p.state==='verified_paid');

 return <Card className="order-progress-card">
  <div className="order-progress-header">
   <div>
    <div className="order-progress-caption">当前订单状态</div>
    <div className="order-progress-title">{businessLabel}</div>
    <Tag color={verified?'green':'default'}>
     {verified?'支付成功':'支付未核验'}
    </Tag>
   </div>
   <div className="order-progress-amount">
    <div className="order-progress-caption">订单金额</div>
    <strong>¥{order.total_amount??'—'}</strong>
   </div>
  </div>

  {!stopped&&current!==undefined&&
   <Steps
    size="small"
    current={current}
    status={order.status==='received'?'finish':'process'}
    items={steps.map((step,i)=>
      i===1&&!verified
       ?{...step,title:'支付核验',status:'wait'}
       :step
     )}
   />
  }

  {stopped&&<div className="order-progress-caption">
   当前订单已终止，具体原因请查看状态日志。
  </div>}
 </Card>;
}
