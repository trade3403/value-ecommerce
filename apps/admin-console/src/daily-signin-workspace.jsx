import React,{
 useEffect,useRef,useState
} from 'react';

import {
 Alert,Button,Card,Col,DatePicker,Form,
 InputNumber,Row,Space,Statistic,
 Switch,Table,Tag
} from 'antd';

import {api} from './api.mjs';
import {formatUtcTime} from './datetime.mjs';
import {businessDialog} from './business-dialog.mjs';

export function DailySigninWorkspace({
 token,onExpired,onDirty
}){
 const [config,setConfig]=useState(null);
 const [records,setRecords]=useState(null);
 const [error,setError]=useState('');
 const [recordError,setRecordError]=useState('');
 const [loading,setLoading]=useState(true);
 const [recordLoading,setRecordLoading]=useState(true);
 const [busy,setBusy]=useState(false);
 const [page,setPage]=useState(1);
 const [size,setSize]=useState(20);
 const [date,setDate]=useState('');
 const [revision,setRevision]=useState(0);
 const [dirty,setDirty]=useState(false);
 const [form]=Form.useForm();
 const lock=useRef(false);

 function message(e){
   return e.status===403?'没有签到管理权限':
     e.status===422?'请检查签到奖励配置':
     e.status===404?'未找到每日签到任务':
     '签到服务暂不可用，请稍后重试';
 }

 useEffect(()=>{
   const ctrl=new AbortController();

   setLoading(true);
   setError('');

   api('admin/daily-signin',{
     token,signal:ctrl.signal
   }).then(data=>{
     if(ctrl.signal.aborted)return;

     setConfig(data);

     form.setFieldsValue({
       enabled:data.enabled===true,
       reward_units:data.reward_units==null
         ?null:Number(data.reward_units)
     });

     setDirty(false);

   }).catch(e=>{
     if(ctrl.signal.aborted)return;

     setError(message(e));

     if(e.status===401)onExpired?.();

   }).finally(()=>{
     if(!ctrl.signal.aborted)setLoading(false);
   });

   return()=>ctrl.abort();
 },[token,onExpired,revision,form]);

 useEffect(()=>{
   const ctrl=new AbortController();

   setRecordLoading(true);
   setRecordError('');

   const path='admin/daily-signin/records?page='+
     page+'&page_size='+size+
     (date?'&date='+encodeURIComponent(date):'');

   api(path,{token,signal:ctrl.signal})
     .then(data=>{
       if(!ctrl.signal.aborted)setRecords(data);
     })
     .catch(e=>{
       if(ctrl.signal.aborted)return;

       setRecordError(message(e));

       if(e.status===401)onExpired?.();
     })
     .finally(()=>{
       if(!ctrl.signal.aborted)setRecordLoading(false);
     });

   return()=>ctrl.abort();
 },[token,onExpired,page,size,date,revision]);

 useEffect(()=>{
   onDirty?.(dirty);
 },[dirty,onDirty]);

 useEffect(()=>()=>onDirty?.(false),[onDirty]);

 async function save(values){
   if(lock.current||!config)return;

   if(values.enabled&&Number(values.reward_units)<1){
     setError('启用签到时，奖励必须大于0');
     return;
   }

   lock.current=true;
   setBusy(true);
   setError('');

   try{
     if(!(await businessDialog.confirm(
       '确认保存签到规则？新规则仅影响后续签到。'
     )))return;

     const data=await api(
       'admin/daily-signin/save',
       {
         token,
         body:{
           enabled:values.enabled===true,
           reward_units:String(values.reward_units)
         }
       }
     );

     if(data.enabled!==(values.enabled===true)
        ||String(data.reward_units)!==
          String(values.reward_units)){
       throw new Error('SAVE_NOT_CONFIRMED');
     }

     setConfig(data);
     setDirty(false);
     setRevision(v=>v+1);

   }catch(e){
     setError(message(e));

     if(e.status===401)onExpired?.();

   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 async function refresh(){
   if(busy)return;

   if(dirty&&!(await businessDialog.leave(
     '尚有未保存的签到规则，确定刷新？'
   )))return;

   setRevision(v=>v+1);
 }

 return <Space
   direction="vertical"
   size={16}
   style={{width:'100%'}}
 >
   <Row gutter={[16,16]}>
     <Col xs={24} md={8}>
       <Card size="small">
         <Statistic
           title="今日签到人数"
           value={records?.today_users??'—'}
         />
       </Card>
     </Col>

     <Col xs={24} md={8}>
       <Card size="small">
         <Statistic
           title="今日发放消费值"
           value={records?.today_reward_units??'—'}
         />
       </Card>
     </Col>

     <Col xs={24} md={8}>
       <Card size="small">
         <Statistic
           title="业务日期（北京时间）"
           value={records?.business_date??'—'}
         />
       </Card>
     </Col>
   </Row>

   <Card
     title="每日签到规则"
     loading={loading}
     extra={<Button
       disabled={busy}
       onClick={refresh}
     >刷新</Button>}
   >
     {error&&<Alert
       type="error"
       showIcon
       message={error}
       style={{marginBottom:16}}
     />}

     {config&&<>
       <Alert
         type="info"
         showIcon
         message="每位用户每天可签到一次，签到奖励直接计入消费值账户，不直接发放消费券。"
         style={{marginBottom:16}}
       />

       {(!config.credit_executable||
          !config.consumer_available)&&
         <Alert
           type="warning"
           showIcon
           message="当前环境的任务或奖励服务尚未开放。"
           style={{marginBottom:16}}
         />
       }

       <Form
         form={form}
         layout="vertical"
         disabled={busy}
         onValuesChange={()=>setDirty(true)}
         onFinish={save}
         style={{maxWidth:420}}
       >
         <Form.Item
           label="签到功能"
           name="enabled"
           valuePropName="checked"
         >
           <Switch
             checkedChildren="启用"
             unCheckedChildren="关闭"
           />
         </Form.Item>

         <Form.Item
           label="每日签到奖励（消费值）"
           name="reward_units"
           rules={[{
             required:true,
             message:'请输入签到奖励'
           }]}
           extra="保存后对后续签到生效，不修改历史奖励。"
         >
           <InputNumber
             min={0}
             max={1000000000}
             precision={0}
             style={{width:'100%'}}
           />
         </Form.Item>

         <Form.Item>
           <Space>
             <Button
               type="primary"
               htmlType="submit"
               loading={busy}
               disabled={!dirty}
             >保存规则</Button>

             <Button
               disabled={busy||!dirty}
               onClick={refresh}
             >取消修改</Button>
           </Space>
         </Form.Item>
       </Form>
     </>}
   </Card>

   <Card title="签到记录">
     <Space wrap style={{marginBottom:16}}>
       <DatePicker
         placeholder="选择签到日期"
         allowClear
         onChange={(_,value)=>{
           setDate(value||'');
           setPage(1);
         }}
       />

       <Button
         loading={recordLoading}
         disabled={busy}
         onClick={refresh}
       >刷新</Button>
     </Space>

     {recordError&&<Alert
       type="error"
       showIcon
       message={recordError}
       style={{marginBottom:12}}
     />}

     <Table
       rowKey="id"
       loading={recordLoading}
       dataSource={records?.items||[]}
       scroll={{x:1000}}
       columns={[
         {title:'会员编号',
          dataIndex:'user_public_id'},
         {title:'签到日期',
          dataIndex:'signin_date'},
         {title:'签到奖励',
          dataIndex:'reward_units',
          render:v=>v+' 消费值'},
         {title:'签到时间',
          dataIndex:'created_at',
          render:formatUtcTime},
         {title:'奖励流水编号',
          dataIndex:'contribution_entry_id'},
         {title:'发放状态',
          render:(_,row)=>row.contribution_entry_id
            ?<Tag color="success">已到账</Tag>
            :<Tag>待核查</Tag>}
       ]}
       locale={{emptyText:'暂无签到记录'}}
       pagination={{
         current:page,
         pageSize:size,
         total:records?.total||0,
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
 </Space>;
}
