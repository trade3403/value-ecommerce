import {businessDialog} from './business-dialog.mjs';
import React,{useEffect,useState} from 'react';
import {
 Alert,Button,Card,Form,Input,Radio,
 Space,Spin,Tag,Typography,Popconfirm,Modal,Table
} from 'antd';
import {api} from './api.mjs';

const empty={
 access_id:'',secret:'',app_id:'',
 sign_name:'',template_id:''
};

export function SmsConfigWorkspace({
 token,onExpired,onDirty
}){
 const [form]=Form.useForm();
 const [data,setData]=useState(null);
 const [provider,setProvider]=useState('aliyun');
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [notice,setNotice]=useState('');
 const [dirty,setDirty]=useState(false);
 const [testOpen,setTestOpen]=useState(false);
 const [phone,setPhone]=useState('');
 const [logs,setLogs]=useState([]);
 const [logsBusy,setLogsBusy]=useState(false);
 const [logsError,setLogsError]=useState('');
 const [logsLoaded,setLogsLoaded]=useState(false);

 async function loadLogs(){
  if(logsBusy)return;
  setLogsBusy(true);
  setLogsError('');
  try{
   const d=await api('admin/sms-config/logs',{token});
   setLogs(d.items||[]);
   setLogsLoaded(true);
  }catch(e){
   setLogsError('发送记录加载失败，请重试');
   if(e.status===401)onExpired?.();
  }finally{setLogsBusy(false);}
 }

 function fill(d,p){
  form.resetFields();
  form.setFieldsValue({
   ...empty,...(d.providers?.[p]||{})
  });
  setDirty(false);
 }

 function fail(e){
  setError(
   e.status===403?'没有短信配置权限':
   e.status===422?'请核对必填参数':
   e.status===401?'登录会话已失效':
   '短信服务配置暂不可用，请重试'
  );
  if(e.status===401)onExpired?.();
 }

 useEffect(()=>{
  onDirty?.(dirty);
 },[dirty,onDirty]);

 async function load(){
  setBusy(true);
  setError('');
  try{
   const d=await api('admin/sms-config',{token});
   const p=d.active_provider||'aliyun';
   setData(d);
   setProvider(p);
   fill(d,p);
  }catch(e){fail(e);}
  finally{setBusy(false);}
 }

 useEffect(()=>{load();},[token]);

 async function changeProvider(p){
  if(dirty&&!(await businessDialog.leave('放弃尚未保存的修改？'))){
   return;
  }
  setProvider(p);
  setNotice('');
  fill(data,p);
 }

 async function save(values){
  if(busy)return;
  setBusy(true);
  setError('');
  setNotice('');

  try{
   const body={
    provider,
    access_id:values.access_id,
    secret:values.secret,
    sign_name:values.sign_name,
    template_id:values.template_id
   };

   if(provider==='tencent'){
    body.app_id=values.app_id;
   }

   const d=await api('admin/sms-config/save',{
    token,method:'POST',body
   });

   setData(d);
   fill(d,provider);
   setNotice('配置已保存');
  }catch(e){fail(e);}
  finally{setBusy(false);}
 }

 async function testSend(){
  if(busy||dirty)return;

  if(!/^1[3-9][0-9]{9}$/.test(phone)){
   setError('请输入正确的手机号');
   return;
  }

  setBusy(true);
  setError('');
  setNotice('');

  try{
   const d=await api('admin/sms-config/test',{
    token,method:'POST',body:{provider,phone}
   });

   if(d.config){
    setData(d.config);
    fill(d.config,provider);
   }

   setTestOpen(false);
   setPhone('');

   if(d.accepted&&d.verified){
    setNotice('服务商已受理，请检查手机是否收到短信');
   }else{
    setError('测试未通过：'+
     (d.error_code||'请重新测试当前配置'));
   }
  }catch(e){
   if(e.status===429){
    setError('发送过于频繁，请稍后重试');
   }else{fail(e);}
  }finally{setBusy(false);}
 }

 async function activate(enabled){
  if(busy||dirty)return;
  setBusy(true);
  setError('');
  setNotice('');

  try{
   const d=await api('admin/sms-config/activate',{
    token,method:'POST',body:{provider,enabled}
   });

   setData(d);
   fill(d,provider);
   setNotice(enabled?'短信服务已启用':'短信服务已停用');
  }catch(e){fail(e);}
  finally{setBusy(false);}
 }

 const configured=!!data?.providers?.[provider];
 const verified=!!data?.providers?.[provider]?.verified;
 const active=data?.enabled&&data?.active_provider===provider;

 if(!data)return <Card>
  {error
   ? <Space direction="vertical">
      <Alert type="error" message={error}/>
      <Button onClick={load}>重新加载</Button>
     </Space>
   : <Spin/>}
 </Card>;

 return <Space direction="vertical"
  size={16} style={{width:'100%'}}>

  <Card title="短信服务配置"
   extra={<Tag color={data.enabled?'green':'default'}>
    {data.enabled?'已启用':'未启用'}
   </Tag>}>

   <Space direction="vertical" size={16}
    style={{width:'100%',maxWidth:680}}>

    {error&&<Alert showIcon type="error"
     message={error}/>}

    {notice&&<Alert showIcon type="success"
     message={notice}/>}

    <Typography.Text type="secondary">
     当前服务商：
     {data.active_provider==='aliyun'?'阿里云':
      data.active_provider==='tencent'?'腾讯云':'未选择'}
    </Typography.Text>

    <Radio.Group value={provider} disabled={busy}
     onChange={e=>changeProvider(e.target.value)}>
     <Radio.Button value="aliyun">阿里云</Radio.Button>
     <Radio.Button value="tencent">腾讯云</Radio.Button>
    </Radio.Group>

    <Form form={form} layout="vertical"
     disabled={busy} onFinish={save}
     onValuesChange={()=>setDirty(true)}
     style={{width:'100%'}}>

     <Form.Item name="access_id"
      label={provider==='aliyun'?'AccessKey ID':'SecretId'}
      rules={[{required:true,message:'请输入访问ID'}]}>
      <Input autoComplete="off"/>
     </Form.Item>

     <Form.Item name="secret"
      label={provider==='aliyun'?'AccessKey Secret':'SecretKey'}
      rules={[{required:true,message:'请输入访问密钥'}]}>
      <Input.Password autoComplete="new-password"/>
     </Form.Item>

     {provider==='tencent'&&
      <Form.Item name="app_id" label="短信应用ID"
       rules={[{required:true,message:'请输入短信应用ID'}]}>
       <Input autoComplete="off"/>
      </Form.Item>}

     <Form.Item name="sign_name" label="短信签名"
      rules={[{required:true,message:'请输入短信签名'}]}>
      <Input placeholder="填写审核通过的短信签名"/>
     </Form.Item>

     <Form.Item name="template_id" label="短信模板ID"
      rules={[{required:true,message:'请输入模板ID'}]}>
      <Input placeholder={provider==='aliyun'
       ?'例如 SMS_123456789':'例如 1234567'}/>
     </Form.Item>

     <Space wrap>
      <Button type="primary" htmlType="submit"
       loading={busy}>保存配置</Button>

      <Button disabled={!dirty||busy}
       onClick={()=>fill(data,provider)}>取消修改</Button>

      <Button disabled={!configured||dirty||busy}
       onClick={()=>{
        setPhone('');
        setError('');
        setTestOpen(true);
       }}>测试发送</Button>

      <Popconfirm
       title={active?'确认停用短信服务？':'确认启用当前服务商？'}
       onConfirm={()=>activate(!active)}>
       <Button disabled={dirty||busy||(!active&&!verified)}
        danger={active}>
        {active?'停用服务':'启用服务'}
       </Button>
      </Popconfirm>
     </Space>

    </Form>

    <Alert type="info" showIcon message={
     verified
      ?'当前配置已通过服务商受理验证。'
      :configured
      ?'配置已保存，完成测试发送验证后方可启用。'
      :'请先申请短信服务并填写必要参数。'
    }/>

   </Space>
  </Card>
  <Card title="短信发送记录"
   extra={<Button loading={logsBusy}
    onClick={loadLogs}>刷新记录</Button>}>

   {logsError&&<Alert type="error"
    showIcon message={logsError}/>}

   <Typography.Paragraph type="secondary">
    最近50条发送记录，服务商受理不代表手机已收到。
   </Typography.Paragraph>

   <Table rowKey="id" size="middle"
    loading={logsBusy} dataSource={logs}
    scroll={{x:900}}
    pagination={{pageSize:10}}
    locale={{emptyText:logsLoaded?'暂无发送记录':'请点击刷新记录'}}
    columns={[
     {title:'发送时间',dataIndex:'created_at',
      render:v=>v?new Date(v.replace(' ','T')+'Z')
       .toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}):'—'},
     {title:'服务商',dataIndex:'provider',
      render:v=>v==='aliyun'?'阿里云':'腾讯云'},
     {title:'手机号',dataIndex:'phone_masked'},
     {title:'业务类型',dataIndex:'purpose',
      render:v=>({
       test:'测试发送',register:'注册验证',
       login:'登录验证',bind_phone:'绑定手机号',
       change_phone:'更换手机号',
       reset_password:'找回密码',
       delete_account:'账号注销'
      }[v]||v)},
     {title:'发送状态',dataIndex:'send_status',
      render:v=><Tag color={
       v==='accepted'?'green':
       v==='rejected'?'red':'orange'}>
       {({
        accepted:'服务商已受理',
        rejected:'发送失败',
        unknown:'结果待确认',
        pending:'处理中'
       })[v]||v}
      </Tag>},
     {title:'异常代码',dataIndex:'error_code',
      render:v=>v||'—'}
    ]}/>
  </Card>

  <Modal title="测试发送短信"
   open={testOpen}
   onCancel={()=>{if(!busy)setTestOpen(false);}}
   onOk={testSend}
   confirmLoading={busy}
   okText="发送测试短信"
   cancelText="取消"
   closable={!busy}
   maskClosable={!busy}
   cancelButtonProps={{disabled:busy}} centered={true}>
   <Space direction="vertical" style={{width:'100%'}}>
    <Typography.Text type="secondary">
     测试发送可能产生短信费用。
    </Typography.Text>
    {error&&<Alert type="error" message={error}/>}
    <label htmlFor="sms-test-phone">测试手机号</label>
    <Input id="sms-test-phone" value={phone}
     disabled={busy}
     maxLength={11}
     inputMode="numeric"
     placeholder="请输入测试手机号"
     onChange={e=>setPhone(e.target.value)}/>
   </Space>
  </Modal>
 </Space>;
}
