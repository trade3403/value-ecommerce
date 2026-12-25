import {businessDialog} from "./business-dialog.mjs";
import React,{useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Input,Select,Space,Spin,Switch,Typography} from 'antd';
import {api} from './api.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对商户号、回调 HTTPS 地址与密钥格式':e.status===503?'支付配置暂不可用':'服务暂不可用，请稍后重试';

export function PaymentChannelWorkspace({token,onExpired,onDirty}){
 const saveLock=useRef(false);
 const [editPem,setEditPem]=useState(false);
 const [data,setData]=useState(null),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const [checkout,setCheckout]=useState(true),[scan,setScan]=useState(true),[channel,setChannel]=useState('local_test');
 const [mch,setMch]=useState(''),[appId,setAppId]=useState(''),[serial,setSerial]=useState(''),[notify,setNotify]=useState('');
 const [apiKey,setApiKey]=useState(''),[pem,setPem]=useState('');
 const dirty=!!data&&(
  checkout!==!!data.checkout_enabled||scan!==!!data.scan_enabled||channel!==data.active_channel
  ||mch!==(data.wechat_mch_id||'')||appId!==(data.wechat_app_id||'')||serial!==(data.wechat_serial_no||'')
  ||notify!==(data.wechat_notify_url||'')||(apiKey!==''&&apiKey!=='********')||(pem!==''&&pem!=='********')
 );
 useEffect(()=>{onDirty?.(dirty);},[dirty,onDirty]);
 useEffect(()=>{
  const ctrl=new AbortController();
  api('admin/payment-channel',{token,signal:ctrl.signal}).then(d=>{
   if(ctrl.signal.aborted)return;
   setData(d);setCheckout(!!d.checkout_enabled);setScan(!!d.scan_enabled);setChannel(d.active_channel||'local_test');
   setMch(d.wechat_mch_id||'');setAppId(d.wechat_app_id||'');setSerial(d.wechat_serial_no||'');setNotify(d.wechat_notify_url||'');
   setApiKey(d.wechat_api_v3_key||'');setPem(d.wechat_private_key_pem||'');
  }).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});
  return()=>ctrl.abort();
 },[token,onExpired]);
 async function save(){
  if(saveLock.current||busy||!data)return;

  if(notify.trim()){
    try{
      const url=new URL(notify.trim());
      if(url.protocol!=='https:'||url.username||url.password){
        throw Error('INVALID_CALLBACK');
      }
    }catch{
      setError('支付回调地址必须为有效 HTTPS URL');
      return;
    }
  }

  if(!(await businessDialog.confirm(channel!==data.active_channel
      ?'确认变更活跃支付通道？该配置会影响消费者支付。'
      :'确认保存支付通道配置？')))return;

  saveLock.current=true;
  setBusy(true);setError('');setSaved('');
  try{
   const body={
    checkout_enabled:checkout,scan_enabled:scan,active_channel:channel,
    wechat_mch_id:mch||null,wechat_app_id:appId||null,wechat_serial_no:serial||null,wechat_notify_url:notify||null,
   };
   if(apiKey&&apiKey!=='********')body.wechat_api_v3_key=apiKey;
   if(pem&&pem!=='********')body.wechat_private_key_pem=pem;
   const d=await api('admin/payment-channel/save',{token,body});
   setData(d);setCheckout(!!d.checkout_enabled);setScan(!!d.scan_enabled);setChannel(d.active_channel||'local_test');
   setMch(d.wechat_mch_id||'');setAppId(d.wechat_app_id||'');setSerial(d.wechat_serial_no||'');setNotify(d.wechat_notify_url||'');
   setApiKey(d.wechat_api_v3_key||'');setPem(d.wechat_private_key_pem||'');
   setEditPem(false);setSaved(d.wechat_ready?'已保存；微信参数已齐备，可切换正式通道。':'已保存；未齐备前仍走本地测试支付。');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{saveLock.current=false;setBusy(false);}
 }
 return <Card className="v3-payment-workspace" title="支付通道配置">
  <Alert type="info" showIcon style={{marginBottom:12}} message="商户号、证书与回调地址由后台配置。未配齐前消费者继续本地核验；配齐后可把活跃通道切到微信。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <Space style={{marginBottom:16}} wrap>
    <span>开放下单支付</span><Switch disabled={busy} checked={checkout} onChange={setCheckout} aria-label="开放下单支付"/>
    <span>开放扫码支付</span><Switch disabled={busy} checked={scan} onChange={setScan} aria-label="开放扫码支付"/>
    <span>活跃通道</span>
    <Select disabled={busy} aria-label="活跃支付通道" style={{width:180}} value={channel} onChange={setChannel}
      options={[{value:'local_test',label:'本地测试支付'},{value:'wechat',label:'微信支付'}]}/>
   </Space>
   <Typography.Title level={5}>微信商户参数（稍后填写即可）</Typography.Title>
   <label htmlFor="pay-mch">商户号 mch_id</label>
   <Input disabled={busy} id="pay-mch" aria-label="微信商户号" value={mch} onChange={e=>setMch(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="pay-app">AppID</label>
   <Input disabled={busy} id="pay-app" aria-label="微信 AppID" value={appId} onChange={e=>setAppId(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="pay-serial">证书序列号</label>
   <Input disabled={busy} id="pay-serial" aria-label="微信证书序列号" value={serial} onChange={e=>setSerial(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="pay-notify">支付回调 URL（https）</label>
   <Input disabled={busy} id="pay-notify" aria-label="微信支付回调地址" value={notify} onChange={e=>setNotify(e.target.value)} style={{maxWidth:480,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="pay-key">APIv3 Key（已保存显示为掩码）</label>
   <Input.Password disabled={busy} visibilityToggle={false} autoComplete="new-password" id="pay-key" aria-label="微信 APIv3 Key" value={apiKey} onChange={e=>setApiKey(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="pay-pem">商户私钥 PEM（已保存显示为掩码）</label>
   <div className="v3-payment-secret-tools">
      <Button disabled={busy} onClick={()=>{
        if(editPem){
          setEditPem(false);
        }else{
          setPem('');
          setEditPem(true);
        }
      }}>{editPem?'隐藏私钥输入':'编辑商户私钥'}</Button>
      <span>留空表示不替换已保存私钥。</span>
    </div>
    <Input.TextArea disabled={busy} readOnly={!editPem} autoComplete="off" id="pay-pem" aria-label="微信商户私钥 PEM" value={editPem?pem:(pem?'********':'')} onChange={e=>setPem(e.target.value)} rows={6} style={{maxWidth:640,display:'block',margin:'8px 0 16px'}}/>
   <Alert type={data.wechat_ready?'success':'warning'} showIcon style={{marginBottom:12}}
    message={data.wechat_ready?'微信参数齐备':'微信参数未齐备，本地测试支付仍可用'}/>
   <Button type="primary" aria-label="保存支付通道配置" loading={busy} onClick={save}>保存</Button>
  </>}
 </Card>;
}
