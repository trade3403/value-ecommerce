import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Descriptions,Divider,Input,List,Select,Space,Spin,Table,Tag,Typography,Pagination} from 'antd';
import {api,apiUpload} from './api.mjs';
import {parseRulesRoute,rulesRoute} from './rules-route.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入：让利比例须为 0 到 50，奖励须为正整数，礼包标识唯一，每日上限不能小于每次奖励':e.status===404?'记录不存在':e.status===503?'规则配置暂不可用':'服务暂不可用，请稍后重试';

export function RulesWorkspace({token,onExpired,onDirty}){
 const [route,setRoute]=useState(()=>parseRulesRoute(location.hash)||{kind:'home',page:1,size:10});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseRulesRoute(location.hash)||{kind:'home',page:1,size:10});},[]);
 useEffect(()=>{if(!parseRulesRoute(location.hash))go(rulesRoute(),true);const sync=()=>setRoute(parseRulesRoute(location.hash)||{kind:'home',page:1,size:10});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.kind==='invalid')return <Card title="规则配置"><Alert type="error" showIcon message="规则地址无效"/><Button aria-label="返回规则配置" onClick={()=>go(rulesRoute())}>返回规则配置</Button></Card>;
 if(route.kind==='concession')return <ConcessionEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='task')return <TaskEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='reward-video')return <RewardVideoEditor page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='gift')return <GiftEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))} onSaved={id=>go(rulesRoute('gift',id,route.page,route.size),true)}/>;
 return <RulesHome route={route} token={token} onExpired={onExpired} onOpen={(kind,id)=>go(rulesRoute(kind,id,route.page,route.size))} onPage={(page,size)=>go(rulesRoute('home',null,page,size),true)}/>;
}

function RulesHome({route,token,onExpired,onOpen,onPage}){
 const [merchants,setMerchants]=useState([]),[tasks,setTasks]=useState([]),[gifts,setGifts]=useState([]),[video,setVideo]=useState(null);
 const [busy,setBusy]=useState(true),[error,setError]=useState(''),[totalMerchants,setTotalMerchants]=useState(0),[totalTasks,setTotalTasks]=useState(0),[totalGifts,setTotalGifts]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route.page||1,size=route.size||10;
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  Promise.all([
   api('admin/concession-rates?page='+page+'&page_size='+size,{token,signal:ctrl.signal}),
   api('admin/task-rewards?page='+page+'&page_size='+size,{token,signal:ctrl.signal}),
   api('admin/reward-video-rule',{token,signal:ctrl.signal}),
   api('admin/gift-packages?page='+page+'&page_size='+size,{token,signal:ctrl.signal})
  ]).then(([m,t,v,g])=>{if(ctrl.signal.aborted)return;setMerchants(m.items||[]);setTotalMerchants(m.total||0);setTasks(t.items||[]);setTotalTasks(t.total||0);setVideo(v);setGifts(g.items||[]);setTotalGifts(g.total||0);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,refresh,onExpired]);
 return <Space direction="vertical" size={16} style={{width:'100%'}}>
  <Card title="规则配置" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新规则配置" disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
   <Alert type="info" showIcon message="这里保存让利、任务、激励视频与礼包发布参数。保存配置不会结算订单；用户领取礼包后才会按发布内容入账。"/>
   {error&&<Alert type="error" showIcon style={{marginTop:12}} message={error}/>}
  </Card>
<nav className="v3-rules-nav"
     aria-label="规则配置分区">
 {[
   ['concession','商家让利'],
   ['task','任务奖励'],
   ['gift','礼包管理'],
   ['video','激励视频']
 ].map(([key,label])=>
   <button
     key={key}
     type="button"
     onClick={()=>document.getElementById(
       'v3-rule-'+key
     )?.scrollIntoView({
       block:'start',
       behavior:window.matchMedia(
         '(prefers-reduced-motion: reduce)'
       ).matches?'auto':'smooth'
     })}
   >{label}</button>
 )}
</nav>

  <Card className="v3-rules-section" id="v3-rule-concession" title="商家让利比例" extra={<Tag>最高 50%</Tag>}>
   <Table size="small" scroll={{x:'max-content'}} rowKey="merchant_public_id" loading={busy} pagination={false} dataSource={merchants} columns={[
    {title:'商家',dataIndex:'merchant_name'},
    {title:'商家编号',dataIndex:'merchant_public_id'},
    {title:'让利比例',dataIndex:'rate_percent',render:v=>v==null?'未配置':v+'%'},
    {title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},
    {title:'操作',key:'edit',render:(_,r)=><Button type="link" aria-label={'编辑让利比例 '+r.merchant_name} onClick={()=>onOpen('concession',r.merchant_public_id)}>编辑</Button>}
   ]}/>
   
<div className="v3-rules-pagination">
  <span>
    商家 {totalMerchants} 条 ·
    任务 {totalTasks} 条 ·
    礼包 {totalGifts} 条
  </span>
  <Pagination
    aria-label="规则配置统一分页"
    current={page}
    pageSize={size}
    total={error?0:Math.min(
      Math.max(totalMerchants,totalTasks,totalGifts),
      10000*size
    )}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(s===size?p:1,s)}
  />
  <small>三个规则列表使用统一页码</small>
</div>

  </Card>
  <Card className="v3-rules-section" id="v3-rule-task" title="任务奖励消费值">
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} pagination={false} dataSource={tasks} locale={{emptyText:'暂无任务，无法配置奖励'}} columns={[
    {title:'任务',dataIndex:'title'},
    {title:'类型',dataIndex:'kind',render:v=>mappedLabel(v,'其他类型')},
    {title:'状态',dataIndex:'state',render:v=>mappedLabel(v,'其他状态')},
    {title:'奖励消费值',dataIndex:'reward_units',render:v=>v==null?'未配置':v},
    {title:'操作',key:'edit',render:(_,r)=><Button type="link" aria-label={'编辑任务奖励 '+r.title} onClick={()=>onOpen('task',r.id)}>编辑</Button>}
   ]}/>
  </Card>
  <Card className="v3-rules-section" id="v3-rule-gift" title="礼包专区（数字权益）" extra={<Button type="primary" aria-label="新建礼包" onClick={()=>onOpen('gift',null)}>新建礼包</Button>}>
   <Alert type="info" showIcon style={{marginBottom:12}} message="临时定论：礼包只发消费值或消费券，不做实物。发布后用户可领取入账。"/>
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} pagination={false} dataSource={gifts} locale={{emptyText:'暂无礼包，请新建并发布'}} columns={[
    {title:'标题',dataIndex:'title'},
    {title:'标识',dataIndex:'gift_key'},
    {title:'类型',dataIndex:'reward_kind_label'},
    {title:'数量',dataIndex:'reward_units'},
    {title:'状态',dataIndex:'state',render:v=>v==='published'?<Tag color="green">已发布</Tag>:v==='draft'?<Tag>草稿</Tag>:<Tag>{mappedLabel(v,'其他状态')}</Tag>},
    {title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},
    {title:'操作',key:'edit',render:(_,r)=><Button type="link" aria-label={'编辑礼包 '+r.title} onClick={()=>onOpen('gift',r.id)}>编辑</Button>}
   ]}/>
  </Card>
  <Card className="v3-rules-section" id="v3-rule-video" title="激励视频规则" extra={<Button aria-label="编辑激励视频规则" onClick={()=>onOpen('reward-video')}>编辑</Button>}>
   {!video?<Spin/>:<Descriptions bordered size="small" column={2} items={[
    {key:'cfg',label:'状态',children:video.configured?'已配置':'未配置'},
    {key:'sec',label:'有效观看秒数',children:video.min_watch_seconds??'—'},
    {key:'reward',label:'每次奖励消费值',children:video.reward_units??'—'},
    {key:'cap',label:'每日上限消费值',children:video.daily_cap_units??'—'}
   ]}/>}
  </Card>
 </Space>;
}

function useDirtyGuard(dirty,onDirty){
 useEffect(()=>{onDirty?.(dirty);const unload=e=>{if(dirty){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);return()=>{window.removeEventListener('beforeunload',unload);onDirty?.(false);};},[dirty,onDirty]);
}

function ConcessionEditor({id,token,onExpired,onDirty,onBack}){
const saveLock=useRef(false);

 const [data,setData]=useState(null),[rate,setRate]=useState(''),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const dirty=!!data&&rate!==(data.rate_percent??'');
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{const ctrl=new AbortController();api('admin/concession-rates?merchant_public_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted){setData(d);setRate(d.rate_percent??'');}}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired]);
 async function save(){if(saveLock.current||busy||!data)return;
saveLock.current=true;setBusy(true);setError('');setSaved('');try{const d=await api('admin/concession-rates/save',{token,body:{merchant_public_id:id,rate_percent:rate}});setData(d);setRate(d.rate_percent);setSaved('已保存让利比例 '+d.rate_percent+'%，尚未入账');}catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}finally{saveLock.current=false;setBusy(false);}}
 return <Card className="v3-rules-editor" title="编辑商家让利比例" extra={<Button aria-label="返回规则配置" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回规则配置</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="比例最高 50%。保存只记录参数，不计算、不发放消费值。"/>
  {error&&<Alert id="concession-error" type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <Descriptions bordered size="small" column={1} style={{marginBottom:16}} items={[{key:'name',label:'商家',children:data.merchant_name},{key:'id',label:'商家编号',children:data.merchant_public_id}]}/>
   <label htmlFor="concession-rate">让利比例（%）</label>
   <Input disabled={busy} id="concession-rate" aria-label="让利比例" value={rate} onChange={e=>setRate(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Space><Button type="primary" aria-label="保存让利比例" loading={busy} onClick={save}>保存</Button><Button aria-label="取消编辑让利比例" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>取消</Button></Space>
  </>}
 </Card>;
}

function TaskEditor({id,token,onExpired,onDirty,onBack}){
const saveLock=useRef(false);

 const [data,setData]=useState(null),[reward,setReward]=useState(''),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const dirty=!!data&&reward!==(data.reward_units??'');
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{const ctrl=new AbortController();api('admin/task-rewards?task_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted){setData(d);setReward(d.reward_units??'');}}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired]);
 async function save(){if(saveLock.current||busy||!data)return;
saveLock.current=true;setBusy(true);setError('');setSaved('');try{const d=await api('admin/task-rewards/save',{token,body:{task_id:id,reward_units:reward}});setData(d);setReward(d.reward_units);setSaved('已保存任务奖励 '+d.reward_units+' 消费值，尚未入账');}catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}finally{saveLock.current=false;setBusy(false);}}
 return <Card className="v3-rules-editor" title="编辑任务奖励" extra={<Button aria-label="返回规则配置" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回规则配置</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="这里只保存完成后可发放的消费值数量。任务核验和入账仍未开放。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <Descriptions bordered size="small" column={1} style={{marginBottom:16}} items={[{key:'title',label:'任务',children:data.title},{key:'kind',label:'类型',children:data.kind},{key:'state',label:'状态',children:data.state}]}/>
   <label htmlFor="task-reward">奖励消费值</label>
   <Input disabled={busy} id="task-reward" aria-label="任务奖励消费值" value={reward} onChange={e=>setReward(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Space><Button type="primary" aria-label="保存任务奖励" loading={busy} onClick={save}>保存</Button><Button aria-label="取消编辑任务奖励" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>取消</Button></Space>
  </>}
 </Card>;
}

function GiftEditor({id,token,onExpired,onDirty,onBack,onSaved}){
const saveLock=useRef(false);

 const isNew=!id;
 const [key,setKey]=useState(''),[title,setTitle]=useState(''),[description,setDescription]=useState(''),[kind,setKind]=useState('contribution'),[units,setUnits]=useState(''),[state,setState]=useState('draft');
 const [baseline,setBaseline]=useState(null),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(!isNew);
 const dirty=isNew
  ? !!(key||title||description||units||kind!=='contribution'||state!=='draft')
  : !!baseline&&(key!==baseline.gift_key||title!==baseline.title||description!==(baseline.description||'')||kind!==baseline.reward_kind||units!==baseline.reward_units||state!==baseline.state);
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{
  if(isNew){setLoading(false);return;}
  const ctrl=new AbortController();
  setLoading(true);
  api('admin/gift-packages?gift_id='+encodeURIComponent(id),{token,signal:ctrl.signal})
   .then(d=>{if(ctrl.signal.aborted)return;setBaseline(d);setKey(d.gift_key||'');setTitle(d.title||'');setDescription(d.description||'');setKind(d.reward_kind||'contribution');setUnits(d.reward_units||'');setState(d.state||'draft');})
   .catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}})
   .finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[id,isNew,token,onExpired]);
 async function save(nextState){
  if(saveLock.current||busy||loading||(!isNew&&!baseline))return;

if((nextState||state)==='published'&&
   !(await businessDialog.confirm('确认发布礼包？消费者可按现有规则领取入账。')))return;
saveLock.current=true;setBusy(true);setError('');setSaved('');
  try{
   const body={gift_key:key,title,description:description||null,reward_kind:kind,reward_units:units,state:nextState||state};
   if(!isNew)body.gift_id=id;
   const d=await api('admin/gift-packages/save',{token,body});
   setBaseline(d);setKey(d.gift_key);setTitle(d.title);setDescription(d.description||'');setKind(d.reward_kind);setUnits(d.reward_units);setState(d.state);
   setSaved(d.state==='published'?'已发布礼包（用户可领取入账）':'已保存礼包配置');
   if(isNew&&d.id)onSaved?.(d.id);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{saveLock.current=false;setBusy(false);}
 }
 return <Card className="v3-rules-editor" title={isNew?'新建礼包':'编辑礼包'} extra={<Button aria-label="返回规则配置" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回规则配置</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="礼包只发消费值或消费券，不做实物。状态设为「已发布」后，消费者端可见并可领取。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {loading?<Spin/>:<>
   <label htmlFor="gift-key">礼包标识 gift_key</label>
   <Input disabled={busy} id="gift-key" aria-label="礼包标识" value={key} onChange={e=>setKey(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}} placeholder="例如 welcome_pack"/>
   <label htmlFor="gift-title">标题</label>
   <Input disabled={busy} id="gift-title" aria-label="礼包标题" value={title} onChange={e=>setTitle(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="gift-desc">说明（可选）</label>
   <Input disabled={busy} id="gift-desc" aria-label="礼包说明" value={description} onChange={e=>setDescription(e.target.value)} style={{maxWidth:480,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="gift-kind">奖励类型</label>
   <Select disabled={busy} id="gift-kind" aria-label="奖励类型" value={kind} onChange={setKind} style={{width:240,display:'block',margin:'8px 0 12px'}} options={[{value:'contribution',label:'消费值'},{value:'voucher',label:'消费券'}]}/>
   <label htmlFor="gift-units">奖励数量</label>
   <Input disabled={busy} id="gift-units" aria-label="奖励数量" value={units} onChange={e=>setUnits(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="gift-state">状态</label>
   <Select disabled={busy} id="gift-state" aria-label="礼包状态" value={state} onChange={setState} style={{width:240,display:'block',margin:'8px 0 16px'}} options={[{value:'draft',label:'草稿'},{value:'published',label:'已发布'},{value:'archived',label:'已下架'}]}/>
   <Space wrap>
    <Button type="primary" aria-label="保存礼包" loading={busy} onClick={()=>save()}>保存</Button>
    <Button aria-label="保存并发布礼包" loading={busy} onClick={()=>save('published')}>保存并发布</Button>
    <Button aria-label="取消编辑礼包" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>取消</Button>
   </Space>
  </>}
 </Card>;
}

function RewardVideoEditor({token,onExpired,onDirty,onBack}){
const saveLock=useRef(false);

 const [data,setData]=useState(null),[seconds,setSeconds]=useState(''),[reward,setReward]=useState(''),[cap,setCap]=useState(''),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const [clips,setClips]=useState([]),[clipKey,setClipKey]=useState('home_reward_slot'),[clipTitle,setClipTitle]=useState('平台激励片源'),[clipDuration,setClipDuration]=useState('20'),[file,setFile]=useState(null),[clipBusy,setClipBusy]=useState(false);
 const dirty=!!data&&(seconds!==String(data.min_watch_seconds??'')||reward!==(data.reward_units??'')||cap!==(data.daily_cap_units??''));
 useDirtyGuard(dirty,onDirty);
 async function loadClips(signal){
  try{const d=await api('admin/reward-video-clips',{token,signal});if(!signal?.aborted)setClips(d.items||[]);}catch(e){if(!signal?.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}
 }
 useEffect(()=>{const ctrl=new AbortController();api('admin/reward-video-rule',{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted){setData(d);setSeconds(d.min_watch_seconds==null?'':String(d.min_watch_seconds));setReward(d.reward_units??'');setCap(d.daily_cap_units??'');}}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});loadClips(ctrl.signal);return()=>ctrl.abort();},[token,onExpired]);
 async function save(){if(saveLock.current||busy||clipBusy||!data)return;
saveLock.current=true;setBusy(true);setError('');setSaved('');try{const d=await api('admin/reward-video-rule/save',{token,body:{min_watch_seconds:seconds,reward_units:reward,daily_cap_units:cap}});setData(d);setSeconds(String(d.min_watch_seconds));setReward(d.reward_units);setCap(d.daily_cap_units);setSaved('已保存激励视频规则');}catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}finally{saveLock.current=false;setBusy(false);}}
 async function uploadClip(){
  if(!file){setError('请选择 mp4/webm 文件');return;}
  if(saveLock.current||busy||clipBusy)return;
if(!(await businessDialog.confirm('确认上传并发布平台激励视频？')))return;
saveLock.current=true;
setClipBusy(true);setError('');setSaved('');
  try{
   const fd=new FormData();
   fd.append('video',file);fd.append('video_key',clipKey);fd.append('title',clipTitle);fd.append('duration_seconds',clipDuration);
   await apiUpload('admin/reward-video-clips/upload',{token,formData:fd});
   await api('admin/reward-video-clips/publish',{token,body:{video_key:clipKey}});
   setSaved('已上传并发布平台激励片源');setFile(null);await loadClips();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{saveLock.current=false;setClipBusy(false);}
 }
 return <Card className="v3-rules-editor" title="编辑激励视频规则" extra={<Button aria-label="返回规则配置" onClick={
async ()=>{
  if(saveLock.current||busy||clipBusy)return;
  if((dirty||file)&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回规则配置</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="后台上传平台片源 + 配置有效观看秒数；消费者端自有播放器观看后领取。不接入第三方广告 SDK。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <label htmlFor="video-seconds">有效观看秒数</label>
   <Input disabled={busy||clipBusy} id="video-seconds" aria-label="有效观看秒数" value={seconds} onChange={e=>setSeconds(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="video-reward">每次奖励消费值</label>
   <Input disabled={busy||clipBusy} id="video-reward" aria-label="每次奖励消费值" value={reward} onChange={e=>setReward(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="video-cap">每日上限消费值</label>
   <Input disabled={busy||clipBusy} id="video-cap" aria-label="每日上限消费值" value={cap} onChange={e=>setCap(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Space><Button type="primary" aria-label="保存激励视频规则" loading={busy} onClick={save}>保存规则</Button><Button aria-label="取消编辑激励视频规则" onClick={
async ()=>{
  if(saveLock.current||busy||clipBusy)return;
  if((dirty||file)&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>取消</Button></Space>
   <Divider/>
   <Typography.Title level={5}>平台片源上传</Typography.Title>
   <label htmlFor="clip-key">视频标识 video_key</label>
   <Input disabled={busy||clipBusy} id="clip-key" aria-label="视频标识" value={clipKey} onChange={e=>setClipKey(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="clip-title">标题</label>
   <Input disabled={busy||clipBusy} id="clip-title" aria-label="视频标题" value={clipTitle} onChange={e=>setClipTitle(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="clip-duration">时长（秒）</label>
   <Input disabled={busy||clipBusy} id="clip-duration" aria-label="视频时长秒数" value={clipDuration} onChange={e=>setClipDuration(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
   <input disabled={busy||clipBusy} id="clip-file" aria-label="选择激励视频文件" type="file" accept="video/mp4,video/webm" onChange={e=>setFile(e.target.files?.[0]||null)} style={{display:'block',marginBottom:12}}/>
   <Button type="primary" aria-label="上传并发布激励视频" loading={clipBusy} onClick={uploadClip}>上传并发布</Button>
   <List style={{marginTop:16}} header="已登记片源" dataSource={clips} locale={{emptyText:'暂无片源'}} renderItem={item=>(
    <List.Item><List.Item.Meta title={`${item.title} (${item.video_key})`} description={`状态 ${item.state} · ${item.duration_seconds}s · ${item.mime_type||''}`}/></List.Item>
   )}/>
  </>}
 </Card>;
}
