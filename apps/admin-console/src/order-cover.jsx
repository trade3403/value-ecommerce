
import React,{useState} from 'react';
import {PictureOutlined} from '@ant-design/icons';

export function OrderCover({url,name}){
 const [failed,setFailed]=useState(false);

 return <div className="order-cover">
  {url&&!failed?
   <img
    src={url}
    alt={name||'商品图片'}
    loading="lazy"
    onError={()=>setFailed(true)}
   />:
   <span role="img" aria-label="暂无商品图片">
    <PictureOutlined/>
   </span>
  }
 </div>;
}
