
import React,{useState,useEffect} from 'react';
import {Alert,Button,Input,Space} from 'antd';
import {SearchOutlined} from '@ant-design/icons';

export const emptyOrderFilter={
 keyword:'',start_date:'',end_date:''
};

export function orderFilterQuery(filter){
 const params=new URLSearchParams();

 for(const key of Object.keys(emptyOrderFilter)){
  if(filter[key])params.set(key,filter[key]);
 }

 const value=params.toString();

 return value?'&'+value:'';
}

export function OrderSearchBar({value,onSearch,busy}){
 const [draft,setDraft]=useState(value);
 const [error,setError]=useState('');
useEffect(()=>{
    setDraft(value);
    setError('');
},[value]);


 function change(key,v){
  setDraft(old=>({...old,[key]:v}));
  setError('');
 }

 function search(){
  if(draft.start_date&&draft.end_date
   &&draft.start_date>draft.end_date){
   setError('结束日期不能早于开始日期');
   return;
  }

  onSearch({...draft,keyword:draft.keyword.trim()});
 }

 return <div className="order-search-bar">
  <div className="order-search-fields">
   <label className="order-search-field">
    <span>订单搜索</span>
    <Input
     allowClear
     maxLength={100}
     value={draft.keyword}
     placeholder="订单编号 / 商品名称 / SKU货号"
     onChange={e=>change('keyword',e.target.value)}
     onPressEnter={search}
    />
   </label>
   <label className="order-search-field">
    <span>开始日期（北京时间）</span>
    <Input type="date"
     value={draft.start_date}
     onChange={e=>change('start_date',e.target.value)}
    />
   </label>
   <label className="order-search-field">
    <span>结束日期（北京时间）</span>
    <Input type="date"
     value={draft.end_date}
     onChange={e=>change('end_date',e.target.value)}
    />
   </label>
   <Space className="order-search-actions">
    <Button type="primary"
     icon={<SearchOutlined/>}
     loading={busy}
     onClick={search}>查询</Button>
    <Button disabled={busy} onClick={()=>{
     setDraft({...emptyOrderFilter});
     setError('');
     onSearch({...emptyOrderFilter});
    }}>重置</Button>
   </Space>
  </div>
  {error&&<Alert type="error" message={error} showIcon/>}
 </div>;
}
