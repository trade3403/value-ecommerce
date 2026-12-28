import React,{
 useCallback,useEffect,useRef,useState
} from 'react';

import {
 Alert,Button,Card,Form,Input,InputNumber,
 Modal,Space,Switch,Table,Tag
} from 'antd';

import {api} from './api.mjs';
import {businessDialog} from './business-dialog.mjs';

const errorText=e=>({
 CATEGORY_NAME_CONFLICT:'分类名称已经存在',
 CATEGORY_IN_USE:'该分类已关联视频，不能删除',
 INVALID_REQUEST:'请检查分类名称和排序',
 NOT_FOUND:'该分类不存在，请刷新列表',
 FORBIDDEN:'没有操作权限'
}[e.message]||'操作失败，请稍后重试');

export function VideoCategoryWorkspace({
 token,onExpired,onDirty
}){
 const [rows,setRows]=useState([]);
 const [loading,setLoading]=useState(true);
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [formError,setFormError]=useState('');
 const [keyword,setKeyword]=useState('');
 const [applied,setApplied]=useState('');
 const [page,setPage]=useState(1);
 const [size,setSize]=useState(10);
 const [editing,setEditing]=useState(null);
 const [open,setOpen]=useState(false);
 const [form]=Form.useForm();
 const lock=useRef(false);

 const load=useCallback(async(signal)=>{
   setLoading(true);
   setError('');
   try{
     const data=await api(
       'admin/video-categories',{token,signal}
     );
     if(signal?.aborted)return;
     if(!Array.isArray(data.items)){
       throw new Error('INVALID_LIST');
     }
     setRows(data.items);
   }catch(e){
     if(signal?.aborted)return;
     if(e.status===401)onExpired?.();
     else setError(errorText(e));
   }finally{
     if(!signal?.aborted)setLoading(false);
   }
 },[token,onExpired]);

 useEffect(()=>{
   const ctrl=new AbortController();
   load(ctrl.signal);
   return()=>ctrl.abort();
 },[load]);

 useEffect(()=>{
   return()=>onDirty?.(false);
 },[onDirty]);

 const filtered=rows.filter(row=>
   String(row.name||'').toLowerCase()
   .includes(applied.toLowerCase())
 );

 const visiblePage=Math.min(
   page,Math.max(1,Math.ceil(filtered.length/size))
 );

 function show(row=null){
   if(lock.current)return;
   setEditing(row);
   setFormError('');
   form.setFieldsValue({
     name:row?.name||'',
     sort_order:Number(row?.sort_order||0),
     enabled:row?Number(row.enabled)===1:true
   });
   setOpen(true);
   onDirty?.(false);
 }

 async function close(){
   if(lock.current)return;
   if(form.isFieldsTouched()){
     if(!(await businessDialog.leave(
       '分类信息尚未保存，确定放弃修改吗？'
     )))return;
   }
   setOpen(false);
   form.resetFields();
   onDirty?.(false);
 }

 async function save(values){
   if(lock.current)return;
   lock.current=true;
   setBusy(true);
   setFormError('');

   try{
     const body={
       name:values.name.trim(),
       sort_order:Number(values.sort_order),
       enabled:values.enabled?1:0
     };

     if(editing)body.id=String(editing.id);

     const result=await api(
       'admin/video-categories/save',
       {token,body}
     );

     if(!result?.id){
       throw new Error('SAVE_NOT_CONFIRMED');
     }

     setOpen(false);
     form.resetFields();
     onDirty?.(false);
     await load();

   }catch(e){
     if(e.status===401)onExpired?.();
     else setFormError(errorText(e));
   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 async function remove(row){
   if(lock.current)return;

   lock.current=true;
   try{
     const confirmed=await businessDialog.danger(
       '确定删除视频分类“'+row.name+'”吗？'
     );

     if(!confirmed)return;

     setBusy(true);
     setError('');

     const result=await api(
       'admin/video-categories/delete',
       {token,body:{id:String(row.id)}}
     );

     if(result?.deleted!==true){
       throw new Error('DELETE_NOT_CONFIRMED');
     }

     await load();

   }catch(e){
     if(e.status===401)onExpired?.();
     else setError(errorText(e));
   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 const columns=[
   {
     title:'分类名称',
     dataIndex:'name',
     width:240
   },
   {
     title:'排序',
     dataIndex:'sort_order',
     width:100
   },
   {
     title:'关联视频',
     dataIndex:'video_count',
     width:120
   },
   {
     title:'状态',
     dataIndex:'enabled',
     width:100,
     render:value=>Number(value)===1
       ?<Tag color="success">启用</Tag>
       :<Tag>禁用</Tag>
   },
   {
     title:'操作',
     width:150,
     render:(_,row)=><Space size={4}>
       <Button type="link" size="small"
         disabled={busy}
         onClick={()=>show(row)}>
         编辑
       </Button>
       <Button type="link" danger size="small"
         disabled={busy||Number(row.video_count)>0}
         title={Number(row.video_count)>0
           ?'已关联视频，不能删除':undefined}
         onClick={()=>remove(row)}>
         删除
       </Button>
     </Space>
   }
 ];

 return <>
   <Card size="small" style={{marginBottom:12}}>
     <Space wrap>
       <span>分类名称</span>
       <Input
         allowClear
         placeholder="请输入分类名称"
         value={keyword}
         style={{width:240}}
         onChange={e=>setKeyword(e.target.value)}
         onPressEnter={()=>{
           setApplied(keyword.trim());
           setPage(1);
         }}
       />
       <Button type="primary" onClick={()=>{
         setApplied(keyword.trim());
         setPage(1);
       }}>查询</Button>
       <Button onClick={()=>{
         setKeyword('');
         setApplied('');
         setPage(1);
       }}>重置</Button>
     </Space>
   </Card>

   <Card size="small">
     <Space style={{marginBottom:16}}>
       <Button type="primary"
         disabled={busy}
         onClick={()=>show()}>
         ＋ 新增分类
       </Button>
       <Button loading={loading}
         onClick={()=>load()}>
         刷新
       </Button>
     </Space>

     {error&&<Alert
       type="error" showIcon
       message={error}
       style={{marginBottom:12}}
     />}

     <Table
       size="middle"
       rowKey="id"
       loading={loading}
       columns={columns}
       dataSource={filtered}
       scroll={{x:710}}
       locale={{emptyText:'暂无视频分类'}}
       pagination={{
         current:visiblePage,
         pageSize:size,
         total:filtered.length,
         showSizeChanger:true,
         pageSizeOptions:[10,20,50,100],
         showTotal:total=>'共 '+total+' 条',
         onChange:(p,n)=>{
           setPage(n===size?p:1);
           setSize(n);
         }
       }}
     />
   </Card>

   <Modal
     title={editing?'编辑视频分类':'新增视频分类'}
     open={open}
     centered
     width={560}
     maskClosable={false}
     keyboard={!busy}
     closable={!busy}
     confirmLoading={busy}
     okText="保存"
     cancelText="取消"
     cancelButtonProps={{disabled:busy}}
     onCancel={close}
     onOk={()=>form.submit()}
   >
     {formError&&<Alert
       type="error" showIcon
       message={formError}
       style={{marginBottom:16}}
     />}

     <Form
       form={form}
       layout="vertical"
       disabled={busy}
       onValuesChange={()=>onDirty?.(true)}
       onFinish={save}
     >
       <Form.Item
         name="name"
         label="分类名称"
         rules={[
           {required:true,whitespace:true,
            message:'请输入分类名称'},
           {max:60,message:'最多60个字符'},
           {validator:(_,value)=>
             value?.trim()==='推荐'
               ?Promise.reject(
                  new Error('推荐为系统独立入口')
                )
               :Promise.resolve()}
         ]}
       >
         <Input maxLength={60} showCount
           placeholder="请输入分类名称"/>
       </Form.Item>

       <Form.Item
         name="sort_order"
         label="排序"
         extra="数字越小越靠前。"
         rules={[{required:true}]}
       >
         <InputNumber min={0} max={999999}
           precision={0} style={{width:'100%'}}/>
       </Form.Item>

       <Form.Item
         name="enabled"
         label="分类状态"
         valuePropName="checked"
         extra="禁用后不再显示在消费者分类导航中。"
       >
         <Switch checkedChildren="启用"
           unCheckedChildren="禁用"/>
       </Form.Item>
     </Form>
   </Modal>
 </>;
}
