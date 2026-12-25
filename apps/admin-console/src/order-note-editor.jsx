import {businessDialog} from "./business-dialog.mjs";

import React,{useState,useRef} from 'react';
import {Alert,Button,Input,Modal} from 'antd';
import {api} from './api.mjs';

export function OrderNoteEditor({
 id,token,current,onSaved,onExpired
}){
 const [open,setOpen]=useState(false);
 const [value,setValue]=useState('');
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const pending=useRef(false);

 async function save(){
  if(pending.current)return;

  pending.current=true;
  setBusy(true);
  setError('');

  try{
   await api('admin/orders/note',{
    token,
    body:{
     order_public_id:id,
     note:value.trim()
    }
   });

   setOpen(false);
   onSaved();

  }catch(e){
   if(e.status===401){
    onExpired();
   }else{
    setError(
     e.status===403?'没有备注编辑权限':
     e.status===404?'订单不存在或不可访问':
     e.status===422?'请检查备注内容':
     '保存失败，请重试'
    );
   }
  }finally{
   pending.current=false;
   setBusy(false);
  }
 }

 return <>
  <Button type="link" onClick={()=>{
   setValue(current||'');
   setError('');
   setOpen(true);
  }}>编辑备注</Button>

  <Modal className="v3-order-note-modal"
   title="添加 / 编辑订单备注"
   open={open}
   width={520}
   okText="保存"
   cancelText="取消"
   confirmLoading={busy}
   closable={!busy}
   maskClosable={false}
   keyboard={!busy}
   cancelButtonProps={{disabled:busy}}
   onCancel={
async ()=>{
    if(pending.current)return;

    if(value!==(current||'')&&
       !(await businessDialog.leave('备注尚未保存，确定关闭？'))){
        return;
    }

    setOpen(false);
}
}
   onOk={save}
   centered={true}>
   {error&&<Alert
    type="error"
    showIcon
    message={error}
    style={{marginBottom:12}}
   />}

   <label htmlFor="order-note-text">
    平台内部备注
   </label>

   <Input.TextArea
    id="order-note-text"
    value={value}
    disabled={busy}
    maxLength={200}
    showCount
    rows={5}
    placeholder="请输入订单备注"
    onChange={e=>setValue(e.target.value)}
    style={{marginTop:8}}
   />

   <p style={{color:'#595959',marginTop:12}}>
    备注仅在对应管理端可见，保存后记录操作人及时间。
   </p>
  </Modal>
 </>;
}
