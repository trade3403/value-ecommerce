import React,{
 useCallback,useEffect,useRef,useState
} from 'react';

import {
 Alert,Button,Card,Form,InputNumber,
 Modal,Space,Switch,Table,Tag
} from 'antd';

import {api} from './api.mjs';
import {businessDialog} from './business-dialog.mjs';

export function VideoRecommendationWorkspace({
 token,onExpired,onDirty
}){
 const [rows,setRows]=useState([]);
 const [total,setTotal]=useState(0);
 const [page,setPage]=useState(1);
 const [size,setSize]=useState(10);
 const [loading,setLoading]=useState(true);
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [formError,setFormError]=useState('');
 const [editing,setEditing]=useState(null);
 const [revision,setRevision]=useState(0);
 const [form]=Form.useForm();
 const lock=useRef(false);
 const changed=useRef(false);

 useEffect(()=>{
   const ctrl=new AbortController();

   setLoading(true);
   setError('');

   api(
     'admin/video-recommendation?page='+page+
     '&page_size='+size,
     {token,signal:ctrl.signal}
   ).then(result=>{
     if(ctrl.signal.aborted)return;

     if(!Array.isArray(result.items)){
       throw new Error('INVALID_LIST');
     }

     setRows(result.items);
     setTotal(Number(result.total)||0);

   }).catch(e=>{
     if(ctrl.signal.aborted)return;
     setRows([]);
     setTotal(0);

     if(e.status===401)onExpired?.();
     else setError(
       e.status===403?'没有视频推荐管理权限':
       '视频列表加载失败，请重试'
     );

   }).finally(()=>{
     if(!ctrl.signal.aborted)setLoading(false);
   });

   return()=>ctrl.abort();

 },[token,onExpired,page,size,revision]);

 useEffect(()=>()=>onDirty?.(false),[onDirty]);

 function open(row){
   if(lock.current)return;

   form.resetFields();

   form.setFieldsValue({
     is_recommended:Number(row.is_recommended)===1,
     recommend_sort:Number(row.recommend_sort||0)
   });

   changed.current=false;
   setFormError('');
   setEditing(row);
 }

 async function close(){
   if(lock.current)return;

   if(changed.current&&!(await businessDialog.leave(
     '推荐设置尚未保存，确定放弃修改吗？'
   )))return;

   setEditing(null);
   changed.current=false;
   onDirty?.(false);
 }

 async function save(values){
   if(lock.current||!editing)return;

   if(values.is_recommended
      &&Number(editing.can_recommend)!==1){
     setFormError('该视频当前不能设置推荐');
     return;
   }

   lock.current=true;
   setBusy(true);
   setFormError('');

   try{
     const body={
       video_id:String(editing.video_id),
       is_recommended:values.is_recommended?1:0,
       recommend_sort:Number(values.recommend_sort)
     };

     const result=await api(
       'admin/video-recommendation/save',
       {token,body}
     );

     if(String(result.video_id)!==body.video_id
       ||Number(result.is_recommended)!==
         body.is_recommended
       ||Number(result.recommend_sort)!==
         body.recommend_sort){
       throw new Error('SAVE_NOT_CONFIRMED');
     }

     setEditing(null);
     changed.current=false;
     onDirty?.(false);
     setRevision(v=>v+1);

   }catch(e){
     if(e.status===401)onExpired?.();
     else setFormError(
       e.status===403?'当前账号没有推荐操作权限':
       e.message==='VIDEO_NOT_PUBLISHED'
         ?'视频已下架或不再满足发布条件':
       '保存失败，请刷新后重试'
     );

   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 const columns=[
   {title:'视频标题',dataIndex:'title',width:240},
   {title:'所属商家',dataIndex:'merchant_name',width:160},
   {title:'所属分类',dataIndex:'category_name',
    render:v=>v||'未分类',width:120},
   {title:'发布状态',dataIndex:'can_recommend',
    render:v=>Number(v)===1
      ?<Tag color="success">已发布</Tag>
      :<Tag>不可展示</Tag>},
   {title:'推荐状态',dataIndex:'is_recommended',
    render:v=>Number(v)===1
      ?<Tag color="blue">已推荐</Tag>
      :<Tag>未推荐</Tag>},
   {title:'推荐排序',dataIndex:'recommend_sort'},
   {title:'操作',width:110,
    render:(_,row)=><Button
      type="link"
      disabled={busy}
      onClick={()=>open(row)}
    >设置推荐</Button>}
 ];

 return <>
   <Card size="small" style={{marginBottom:12}}>
     <Alert
       type="info"
       showIcon
       message="只有已审核并正式发布的视频才能在消费者推荐栏展示。"
     />
   </Card>

   <Card size="small">
     <Button
       loading={loading}
       onClick={()=>setRevision(v=>v+1)}
       style={{marginBottom:16}}
     >刷新列表</Button>

     {error&&<Alert
       type="error" showIcon
       message={error}
       style={{marginBottom:12}}
     />}

     <Table
       rowKey="video_id"
       columns={columns}
       dataSource={rows}
       loading={loading}
       scroll={{x:1050}}
       locale={{emptyText:'暂无可管理的视频'}}
       pagination={{
         current:page,
         pageSize:size,
         total,
         showSizeChanger:true,
         pageSizeOptions:[10,20,50,100],
         showTotal:n=>'共 '+n+' 条',
         onChange:(p,n)=>{
           setPage(n===size?p:1);
           setSize(n);
         }
       }}
     />
   </Card>

   <Modal
     title="视频推荐设置"
     open={!!editing}
     centered
     width={520}
     maskClosable={false}
     closable={!busy}
     keyboard={!busy}
     confirmLoading={busy}
     cancelButtonProps={{disabled:busy}}
     okText="保存"
     cancelText="取消"
     onCancel={close}
     onOk={()=>form.submit()}
   >
     <div style={{marginBottom:20}}>
       <b>{editing?.title}</b>
     </div>

     {formError&&<Alert
       type="error" showIcon
       message={formError}
       style={{marginBottom:12}}
     />}

     <Form
       form={form}
       layout="vertical"
       disabled={busy}
       onValuesChange={()=>{
         changed.current=true;
         onDirty?.(true);
       }}
       onFinish={save}
     >
       <Form.Item
         label="是否推荐"
         name="is_recommended"
         valuePropName="checked"
       >
         <Switch
           checkedChildren="推荐"
           unCheckedChildren="不推荐"
         />
       </Form.Item>

       <Form.Item
         label="推荐排序"
         name="recommend_sort"
         extra="数字越大，推荐优先级越高。"
         rules={[{required:true}]}
       >
         <InputNumber
           min={0}
           max={999999}
           precision={0}
           style={{width:'100%'}}
         />
       </Form.Item>
     </Form>
   </Modal>
 </>;
}
