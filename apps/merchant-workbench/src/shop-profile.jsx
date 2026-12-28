
import React,{useEffect,useState} from 'react';
import {
 Alert,Button,Card,Descriptions,Space,
 Spin,Tag,Empty
} from 'antd';
import {api} from './api.mjs';

export function ShopProfile({
 token,onExpired,onStores
}){
 const [data,setData]=useState(null);
 const [busy,setBusy]=useState(true);
 const [error,setError]=useState('');
 const [retry,setRetry]=useState(0);

 useEffect(()=>{
  const ctrl=new AbortController();
  setBusy(true);
  setError('');

  api('merchant/shop-profile',{
   token,signal:ctrl.signal
  }).then(result=>{
   if(ctrl.signal.aborted)return;
   setData(result);
  }).catch(e=>{
   if(ctrl.signal.aborted)return;
   if(e.status===401)onExpired();
   else setError(
    e.status===403?'当前账号没有访问权限':
    '店铺资料读取失败，请重试'
   );
  }).finally(()=>{
   if(!ctrl.signal.aborted)setBusy(false);
  });

  return()=>ctrl.abort();
 },[token,retry,onExpired]);

 const show=v=>v===null||v===undefined||v===''
  ?'未填写':String(v);

 return <div style={{display:'grid',gap:16}}>
  <Card
   title="店铺资料"
   extra={<Button onClick={()=>setRetry(n=>n+1)}
    loading={busy}>刷新</Button>}
  >
   {error?<Alert type="error" showIcon
    message={error}
    action={<Button onClick={()=>setRetry(n=>n+1)}>
     重试
    </Button>}
   />:busy?<Spin/>:data?
    <Descriptions
     bordered
     column={{xs:1,sm:1,md:2}}
     items={[
      {key:'name',label:'店铺名称',
       children:show(data.name)},
      {key:'code',label:'商家编号',
       children:show(data.merchant_code)},
      {key:'brand',label:'品牌名称',
       children:show(data.brand_name)},
      {key:'status',label:'营业状态',
       children:<Tag color={
        Number(data.status)===1?'green':'default'
       }>{Number(data.status)===1?'正常':'停用'}</Tag>},
      {key:'review',label:'审核状态',
       children:<Tag color={
        data.review_status==='approved'?'green':'default'
       }>{({
        approved:'已通过',
        pending:'待审核',
        rejected:'未通过'
       })[data.review_status]||show(data.review_status)}</Tag>},
      {key:'stores',label:'所属门店',
       children:<Space>
        {data.store_count} 家
        <Button type="link" onClick={onStores}>
         查看门店
        </Button>
       </Space>},
      {key:'description',label:'店铺简介',
       span:2,children:show(data.description)}
     ]}
    />:<Empty description="暂无店铺资料"/>}
  </Card>
 </div>;
}
