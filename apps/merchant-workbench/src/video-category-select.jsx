import React,{
 useEffect,useState
} from 'react';

import {Alert,Button,Select,Space} from 'antd';
import {api} from './api.mjs';

export function useVideoCategories(token,onExpired){
 const [rows,setRows]=useState([]);
 const [loading,setLoading]=useState(true);
 const [error,setError]=useState('');
 const [revision,setRevision]=useState(0);

 useEffect(()=>{
   const ctrl=new AbortController();
   setLoading(true);
   setError('');

   api('merchant/video-categories',{
     token,signal:ctrl.signal
   }).then(result=>{
     if(ctrl.signal.aborted)return;

     if(!Array.isArray(result?.items)){
       throw new Error('INVALID_LIST');
     }

     setRows(result.items.filter(
       row=>Number(row.enabled)===1
     ).map(row=>({
       value:String(row.id),
       label:row.name
     })));

   }).catch(e=>{
     if(ctrl.signal.aborted)return;
     setRows([]);
     setError('视频分类加载失败，请重试');
     if(e.status===401)onExpired?.();

   }).finally(()=>{
     if(!ctrl.signal.aborted)setLoading(false);
   });

   return()=>ctrl.abort();
 },[token,onExpired,revision]);

 return {
   rows,loading,error,
   retry:()=>setRevision(v=>v+1)
 };
}

export function VideoCategorySelect({
 catalog,value,onChange,disabled
}){
 return <div>
   <div style={{marginBottom:8}}>
     <span style={{color:'#ff4d4f'}}>＊</span>
     所属分类
   </div>

   <Select
     aria-label="视频所属分类"
     placeholder="请选择视频分类"
     style={{width:'100%'}}
     showSearch
     optionFilterProp="label"
     options={catalog.rows}
     value={value||undefined}
     onChange={onChange}
     loading={catalog.loading}
     disabled={disabled||catalog.loading}
     notFoundContent="暂无可用视频分类"
   />

   {catalog.error&&<Alert
     style={{marginTop:8}}
     type="error"
     showIcon
     message={<Space>
       {catalog.error}
       <Button type="link" size="small"
         onClick={catalog.retry}>重试</Button>
     </Space>}
   />}

   {!catalog.loading&&!catalog.error&&
     !catalog.rows.length&&
     <Alert
       style={{marginTop:8}}
       type="warning"
       showIcon
       message="暂无启用的视频分类，请联系平台管理员。"
     />
   }

   <div style={{
     color:'#8c8c8c',
     fontSize:12,
     marginTop:6
   }}>
     分类由平台统一管理，推荐状态由平台设置。
   </div>
 </div>;
}
