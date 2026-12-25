import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Input,Space,Spin,Tag} from 'antd';
import {api} from './api.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入：让利比例须为 0 到 50，最多两位小数':e.status===503?'让利配置暂不可用':'服务暂不可用，请稍后重试';

export function ConcessionWorkspace({token,onExpired,onDirty}){
 const editing=String(location.hash||'').startsWith('#/concession');
 const [data,setData]=useState(null),[rate,setRate]=useState(''),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[refresh,setRefresh]=useState(0);
 const dirty=editing&&!!data&&rate!==(data.rate_percent??'');
 useEffect(()=>{onDirty?.(dirty);const unload=e=>{if(dirty){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);return()=>{window.removeEventListener('beforeunload',unload);onDirty?.(false);};},[dirty,onDirty]);
 useEffect(()=>{const ctrl=new AbortController();api('merchant/concession-rate',{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted){setData(d);setRate(d.rate_percent??'');}}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[token,refresh,onExpired]);
 useEffect(()=>{const sync=()=>setRefresh(x=>x+1);window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[]);
 function goEdit(){history.pushState(null,'','#/concession');setRefresh(x=>x+1);}
 function goBack(){history.pushState(null,'',location.pathname+location.search);setRefresh(x=>x+1);}
 async function save(){setBusy(true);setError('');setSaved('');try{const d=await api('merchant/concession-rate/save',{token,body:{rate_percent:rate}});setData(d);setRate(d.rate_percent);setSaved('已保存让利比例 '+d.rate_percent+'%，尚未入账');}catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}finally{setBusy(false);}}
 if(editing)return <Card title="编辑让利比例" extra={<Button aria-label="返回让利比例" onClick={goBack}>返回</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="比例最高 50%。保存只记录本店参数，不结算订单，也不发放消费值。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <label htmlFor="merchant-concession-rate">让利比例（%）</label>
   <Input id="merchant-concession-rate" aria-label="让利比例" value={rate} onChange={e=>setRate(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Space><Button type="primary" aria-label="保存让利比例" loading={busy} onClick={save}>保存</Button><Button aria-label="取消编辑让利比例" onClick={goBack}>取消</Button></Space>
  </>}
 </Card>;
 return <Card title="让利比例" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新让利比例" onClick={()=>setRefresh(x=>x+1)}>刷新</Button><Button type="primary" aria-label="编辑让利比例" onClick={goEdit}>编辑</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="本店让利比例最高 50%。当前只保存配置，入账仍关闭。"/>
  {error&&<Alert type="error" showIcon message={error}/>}
  {!data?<Spin/>:<Descriptions bordered size="small" column={1} items={[
   {key:'name',label:'商家',children:data.merchant_name},
   {key:'rate',label:'让利比例',children:data.configured?data.rate_percent+'%':'未配置'},
   {key:'max',label:'上限',children:data.max_rate_percent+'%'},
   {key:'time',label:'更新时间',children:formatUtcTime(data.updated_at)}
  ]}/>}
 </Card>;
}
