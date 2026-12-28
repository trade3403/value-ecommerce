import RewardCampaignReviewEditor from './reward-campaign-review.jsx';
import RewardCampaignPolicyEditor from './reward-campaign-policy.jsx';
import RewardCampaignFundingWorkspace from './reward-campaign-funding.jsx';
import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Descriptions,Divider,Input,List,Select,Space,Spin,Table,Tag,Typography,Pagination,Upload} from 'antd';
import {PlusOutlined} from '@ant-design/icons';
import {api,apiUpload,ApiError} from './api.mjs';
import {parseRulesRoute,rulesRoute} from './rules-route.mjs';
import {parseGiftsRoute,giftsRoute} from './gifts-route.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?(e.message==='GIFT_PUBLISH_BLOCKED'?'礼包奖励规则尚未确认，当前不能发布或入账': '请核对输入：标题、奖励数量和说明须符合要求；封面须为已上传图片'):e.status===404?'记录不存在':e.status===409?'礼包封面数量已达上限':e.status===503?'规则配置暂不可用':'服务暂不可用，请稍后重试';
const uploadedGiftKey=key=>typeof key==='string'&&/^catalog-images\/[0-9a-f]{32}\.(?:jpg|png)$/.test(key);
const giftImageMime=file=>{
 if(['image/jpeg','image/png','image/webp'].includes(file?.type))return file.type;
 const name=String(file?.name||'').toLowerCase();
 if(name.endsWith('.png'))return 'image/png';
 if(name.endsWith('.webp'))return 'image/webp';
 if(name.endsWith('.jpg')||name.endsWith('.jpeg'))return 'image/jpeg';
 return '';
};
const giftImageError=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有礼包封面权限':e.status===404?'礼包封面不存在':e.status===409?'礼包封面数量已达上限':e.status===422?'请上传 2MB 以内的 JPG、PNG 或 WebP 图片':e.status===503?'图片服务暂不可用':'上传失败，请重试';
async function readGiftImage({token,id,objectKey,signal}){
 const params=new URLSearchParams();
 if(id)params.set('id',id);
 else if(objectKey)params.set('object_key',objectKey);
 const response=await fetch('/api/v1/admin/gift-packages/images/content?'+params,{headers:{Authorization:'Bearer '+token,Accept:'image/png, image/jpeg'},credentials:'same-origin',cache:'no-store',signal});
 if(!response.ok)throw new ApiError(response.status,'IMAGE_REQUEST_FAILED');
 const mime=response.headers.get('Content-Type');
 if(!['image/png','image/jpeg'].includes(mime))throw Error('INVALID_IMAGE_RESPONSE');
 const blob=await response.blob();
 if(!blob.size||blob.size>2097152)throw Error('INVALID_IMAGE_RESPONSE');
 return blob;
}

function currentGiftOrRulesRoute(){
 return parseGiftsRoute(location.hash)||parseRulesRoute(location.hash)||{kind:'home',page:1,size:10};
}
export function RulesWorkspace({token,onExpired,onDirty}){
 const giftZone=Boolean(parseGiftsRoute(location.hash));
 const [route,setRoute]=useState(()=>currentGiftOrRulesRoute());
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(currentGiftOrRulesRoute());},[]);
 useEffect(()=>{
  if(!parseGiftsRoute(location.hash)&&!parseRulesRoute(location.hash))go(giftZone?giftsRoute():rulesRoute(),true);
  const sync=()=>setRoute(currentGiftOrRulesRoute());
  window.addEventListener('hashchange',sync);
  window.addEventListener('popstate',sync);
  return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};
 },[go,giftZone]);
 const backHome=()=>giftZone||parseGiftsRoute(location.hash)?giftsRoute('home',null,route.page,route.size):rulesRoute('home',null,route.page,route.size);
 if(route.kind==='invalid')return <Card title={giftZone?'礼包专区':'规则配置'}><Alert type="error" showIcon message={giftZone?'礼包地址无效':'规则地址无效'}/><Button aria-label={giftZone?'返回礼包专区':'返回规则配置'} onClick={()=>go(giftZone?giftsRoute():rulesRoute())}>{giftZone?'返回礼包专区':'返回规则配置'}</Button></Card>;
 if(route.kind==='concession')return <ConcessionEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='task')return <TaskEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='reward-video')return <RewardVideoEditor page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(rulesRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='gift')return <GiftEditor id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} giftZone={Boolean(parseGiftsRoute(location.hash))} onBack={()=>go(backHome())} onSaved={id=>go((parseGiftsRoute(location.hash)?giftsRoute:rulesRoute)('gift',id,route.page,route.size),true)}/>;
 if(parseGiftsRoute(location.hash)||route.kind==='gift-home')return <GiftZoneHome route={route} token={token} onExpired={onExpired} onOpen={(id)=>go(giftsRoute('gift',id,route.page,route.size))} onPage={(page,size)=>go(giftsRoute('home',null,page,size),true)}/>;
 return <RulesHome route={route} token={token} onExpired={onExpired} onOpen={(kind,id)=>go(rulesRoute(kind,id,route.page,route.size))} onPage={(page,size)=>go(rulesRoute('home',null,page,size),true)}/>;
}

function GiftThumb({token,id,hasCover,title,onExpired}){
 const [url,setUrl]=useState(''),[failed,setFailed]=useState(false);
 useEffect(()=>{
  if(!hasCover||!id){setUrl('');setFailed(false);return;}
  const ctrl=new AbortController();let local='';setUrl('');setFailed(false);
  readGiftImage({token,id,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403)onExpired();else setFailed(true);});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[token,id,hasCover,onExpired]);
 if(!hasCover)return <span className="v3-gift-thumb is-empty">未上传</span>;
 if(failed)return <span className="v3-gift-thumb is-empty">封面不可用</span>;
 if(!url)return <span className="v3-gift-thumb is-empty">加载中</span>;
 return <img className="v3-gift-thumb" src={url} alt={title?title+'封面':'礼包封面'}/>;
}

function GiftZoneHome({route,token,onExpired,onOpen,onPage}){
 const [gifts,setGifts]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route.page||1,size=route.size||10;
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  api('admin/gift-packages?page='+page+'&page_size='+size,{token,signal:ctrl.signal})
   .then(g=>{if(ctrl.signal.aborted)return;setGifts(g.items||[]);setTotal(g.total||0);})
   .catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}})
   .finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,refresh,onExpired]);
 return <Card title="礼包专区" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新礼包专区" disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button><Button type="primary" aria-label="新建礼包" onClick={()=>onOpen(null)}>新建礼包</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="免费数字礼包规则已废弃。奖励内容、数量和发放条件确认前，只能保存草稿或下架，不能向消费者发放。"/>
  {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error} action={<Button aria-label="重试礼包列表" onClick={()=>setRefresh(x=>x+1)}>重试</Button>}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} pagination={false} dataSource={gifts} locale={{emptyText:'暂无礼包'}} columns={[
   {title:'封面',key:'cover',width:88,render:(_,r)=><GiftThumb token={token} id={r.id} hasCover={Boolean(r.cover_object_key)} title={r.title} onExpired={onExpired}/>},
   {title:'标题',dataIndex:'title'},
   {title:'说明',dataIndex:'description',render:v=>v||'—'},
   {title:'类型',dataIndex:'reward_kind_label'},
   {title:'数量',dataIndex:'reward_units'},
   {title:'状态',dataIndex:'state',render:v=>v==='published'?<Tag color="green">已发布</Tag>:v==='draft'?<Tag>草稿</Tag>:v==='archived'?<Tag>已下架</Tag>:<Tag>{mappedLabel(v,'其他状态')}</Tag>},
   {title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},
   {title:'操作',key:'edit',render:(_,r)=><Button type="link" aria-label={'编辑礼包 '+r.title} onClick={()=>onOpen(r.id)}>编辑</Button>}
  ]}/>
  <div className="v3-rules-pagination">
   <span>礼包 {total} 条</span>
   <Pagination aria-label="礼包专区分页" current={page} pageSize={size} total={error?0:Math.min(total,10000*size)} pageSizeOptions={[10,20,50,100]} showSizeChanger showQuickJumper showLessItems disabled={busy||Boolean(error)} onChange={(p,s)=>onPage(s===size?p:1,s)}/>
  </div>
 </Card>;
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
   <Alert type="info" showIcon message="这里保存让利、任务、激励视频与礼包参数。保存配置不会结算订单。免费数字礼包规则已废弃，确认前不能发布或入账。"/>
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
    {title:'完成次数',dataIndex:'target_count',render:(v,r)=>['browse','video','follow'].includes(r.kind)?(v||'1'):'—'},
    {title:'操作',key:'edit',render:(_,r)=><Button type="link" aria-label={'编辑任务奖励 '+r.title} onClick={()=>onOpen('task',r.id)}>编辑</Button>}
   ]}/>
  </Card>
  <Card className="v3-rules-section" id="v3-rule-gift" title="礼包专区" extra={<Button type="primary" aria-label="新建礼包" onClick={()=>onOpen('gift',null)}>新建礼包</Button>}>
   <Alert type="info" showIcon style={{marginBottom:12}} message="免费数字礼包规则已废弃。奖励规则确认前不能发布或入账。"/>
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} pagination={false} dataSource={gifts} locale={{emptyText:'暂无礼包'}} columns={[
    {title:'标题',dataIndex:'title'},
    {title:'标识',dataIndex:'gift_key'},
    {title:'类型',dataIndex:'reward_kind_label'},
    {title:'数量',dataIndex:'reward_units'},
    {title:'状态',dataIndex:'state',render:v=>v==='published'?<Tag color="green">已发布</Tag>:v==='draft'?<Tag>草稿</Tag>:v==='archived'?<Tag>已下架</Tag>:<Tag>{mappedLabel(v,'其他状态')}</Tag>},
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

 const [data,setData]=useState(null),[reward,setReward]=useState(''),[target,setTarget]=useState('1'),[videoId,setVideoId]=useState(''),[state,setState]=useState('draft'),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const actionKind=!!data&&['browse','video','follow'].includes(data.kind);
 const dirty=!!data&&(reward!==(data.reward_units??'')||state!==(data.state||'draft')||(actionKind&&target!==(data.target_count??'1'))||(data.kind==='video'&&videoId!==(data.specified_video_id??'')));
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{const ctrl=new AbortController();api('admin/task-rewards?task_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted){setData(d);setReward(d.reward_units??'');setTarget(d.target_count??'1');setVideoId(d.specified_video_id??'');setState(d.state||'draft');}}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired]);
 async function save(){if(saveLock.current||busy||!data)return;
saveLock.current=true;setBusy(true);setError('');setSaved('');try{const body={task_id:id,reward_units:reward,state};if(actionKind)body.target_count=target;if(data.kind==='video')body.specified_video_id=videoId.trim();const d=await api('admin/task-rewards/save',{token,body});setData(d);setReward(d.reward_units??'');setTarget(d.target_count??'1');setVideoId(d.specified_video_id??'');setState(d.state||'draft');setSaved('已保存任务配置。用户完成并经服务端核验后，按该数量发放消费值。');}catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}finally{saveLock.current=false;setBusy(false);}}
 return <Card className="v3-rules-editor" title="编辑任务配置" extra={<Button aria-label="返回规则配置" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回规则配置</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="保存奖励数量、完成次数和发布状态。签到、浏览、观看、关注均由服务端核验后入账。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {!data?<Spin/>:<>
   <Descriptions bordered size="small" column={1} style={{marginBottom:16}} items={[{key:'title',label:'任务',children:data.title},{key:'kind',label:'类型',children:mappedLabel(data.kind,'其他类型')}]}/>
   <label htmlFor="task-state">发布状态</label>
   <Select disabled={busy} id="task-state" aria-label="任务发布状态" value={state} onChange={setState} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}} options={[{value:'draft',label:'草稿'},{value:'published',label:'已发布'}]}/>
   <label htmlFor="task-reward">奖励消费值</label>
   <Input disabled={busy} id="task-reward" aria-label="任务奖励消费值" value={reward} onChange={e=>setReward(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   {actionKind&&<><label htmlFor="task-target">完成次数</label>
   <Input disabled={busy} id="task-target" aria-label="任务完成次数" value={target} onChange={e=>setTarget(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/></>}
   {data.kind==='video'&&<><label htmlFor="task-video">指定视频编号</label>
   <Input disabled={busy} id="task-video" aria-label="指定视频编号" value={videoId} onChange={e=>setVideoId(e.target.value)} placeholder="留空则观看任意已发布短视频" style={{maxWidth:320,display:'block',margin:'8px 0 16px'}}/></>}
   <Space><Button type="primary" aria-label="保存任务配置" loading={busy} onClick={save}>保存</Button><Button aria-label="取消编辑任务奖励" onClick={
async ()=>{
  if(saveLock.current||busy)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>取消</Button></Space>
  </>}
 </Card>;
}

function GiftEditor({id,token,onExpired,onDirty,onBack,onSaved,giftZone=false}){
const saveLock=useRef(false);
const uploadCtrl=useRef(null);

 const isNew=!id;
 const [key,setKey]=useState(''),[title,setTitle]=useState(''),[description,setDescription]=useState(''),[kind,setKind]=useState('contribution'),[units,setUnits]=useState(''),[state,setState]=useState('draft'),[coverKey,setCoverKey]=useState('');
 const [baseline,setBaseline]=useState(null),[error,setError]=useState(''),[uploadError,setUploadError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[uploading,setUploading]=useState(false),[loading,setLoading]=useState(!isNew),[preview,setPreview]=useState('');
 const dirty=isNew
  ? !!(title||description||units||coverKey||kind!=='contribution'||state!=='draft')
  : !!baseline&&(title!==baseline.title||description!==(baseline.description||'')||kind!==baseline.reward_kind||units!==baseline.reward_units||state!==baseline.state||coverKey!==(baseline.cover_object_key||''));
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{
  if(isNew){setLoading(false);return;}
  const ctrl=new AbortController();
  setLoading(true);
  api('admin/gift-packages?gift_id='+encodeURIComponent(id),{token,signal:ctrl.signal})
   .then(d=>{if(ctrl.signal.aborted)return;setBaseline(d);setKey(d.gift_key||'');setTitle(d.title||'');setDescription(d.description||'');setKind(d.reward_kind||'contribution');setUnits(d.reward_units||'');setState(d.state||'draft');setCoverKey(d.cover_object_key||'');})
   .catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}})
   .finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[id,isNew,token,onExpired]);
 useEffect(()=>{
  if(!uploadedGiftKey(coverKey)){setPreview('');return;}
  const ctrl=new AbortController();let local='';
  const query=!isNew&&baseline?.id&&coverKey===(baseline.cover_object_key||'')?{id:baseline.id}:{objectKey:coverKey};
  readGiftImage({token,...query,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;local=URL.createObjectURL(blob);setPreview(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403)onExpired();else setUploadError(giftImageError(e));});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[isNew,baseline,coverKey,token,onExpired]);
 async function uploadCover(file){
  if(busy||uploading||uploadCtrl.current)return false;
  const mime=giftImageMime(file);
  if(!mime||file.size<1||file.size>2097152){setUploadError('请上传 2MB 以内的 JPG、PNG 或 WebP 图片');return false;}
  const ctrl=new AbortController();uploadCtrl.current=ctrl;setUploading(true);setUploadError('');
  try{
   const response=await fetch('/api/v1/admin/gift-packages/images/upload',{method:'POST',headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':mime},body:file,credentials:'same-origin',cache:'no-store',signal:ctrl.signal});
   const data=await response.json().catch(()=>null);
   if(!response.ok)throw new ApiError(response.status,data?.code||'IMAGE_REQUEST_FAILED');
   if(!uploadedGiftKey(data?.data?.object_key))throw Error('INVALID_UPLOAD_RESPONSE');
   setCoverKey(data.data.object_key);
   setPreview(URL.createObjectURL(file));
  }catch(e){
   if(ctrl.signal.aborted)return false;
   if(e.status===401||e.status===403)onExpired();
   else setUploadError(e.message==='INVALID_UPLOAD_RESPONSE'?'上传失败，服务器没有返回有效图片':giftImageError(e));
  }finally{if(uploadCtrl.current===ctrl)uploadCtrl.current=null;setUploading(false);}
  return false;
 }
 async function leave(){
  if(saveLock.current||busy||uploading)return;
  if(dirty&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
 }
 async function save(nextState){
  if(saveLock.current||busy||uploading||loading||(!isNew&&!baseline))return;
  const targetState=nextState||state;
  if(!title.trim()){setError('请填写礼包标题');return;}
  if(!/^[1-9][0-9]*$/.test(String(units).trim())){setError('奖励数量须为正整数');return;}
  if(description.trim().length>1000){setError('礼包说明最多 1000 字');return;}
  if(targetState==='published'){setError('礼包奖励规则尚未确认，当前不能发布或入账');return;}
  saveLock.current=true;setBusy(true);setError('');setSaved('');
  try{
   const body={title:title.trim(),description:description.trim()||null,reward_kind:kind,reward_units:String(units).trim(),state:targetState,cover_object_key:coverKey||null};
   if(!isNew){body.gift_id=id;body.gift_key=key;}
   const d=await api('admin/gift-packages/save',{token,body});
   setBaseline(d);setKey(d.gift_key);setTitle(d.title);setDescription(d.description||'');setKind(d.reward_kind);setUnits(d.reward_units);setState(d.state);setCoverKey(d.cover_object_key||'');
   setSaved(d.state==='archived'?'已下架礼包。历史领取记录仍保留。':'已保存礼包草稿，尚未对消费者发布。');
   if(isNew&&d.id)onSaved?.(d.id);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{saveLock.current=false;setBusy(false);}
 }
 return <Card className="v3-rules-editor v3-gift-editor" title={isNew?'新建礼包':'编辑礼包'} extra={<Button aria-label={giftZone?'返回礼包专区':'返回规则配置'} onClick={leave}>{giftZone?'返回礼包专区':'返回规则配置'}</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="免费数字礼包规则已废弃。奖励规则确认前只能保存草稿或下架，不能发布入账。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {uploadError&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={uploadError}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {loading?<Spin/>:<form className="v3-gift-form" onSubmit={e=>{e.preventDefault();save();}}>
   <section className="v3-gift-section" aria-labelledby="gift-section-cover">
    <h2 id="gift-section-cover">礼包封面</h2>
    <p className="v3-gift-help">建议上传正方形或接近商品主图比例的清晰图片。支持 JPG、PNG、WebP，不超过 2MB。未上传时消费者端仍显示示意封面。</p>
    <Upload accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" showUploadList={false} disabled={busy||uploading} beforeUpload={uploadCover}>
     <button type="button" className="v3-gift-cover-button" aria-label="上传礼包封面" disabled={busy||uploading}>
      {preview?<img src={preview} alt="礼包封面预览"/>:<span><PlusOutlined/><div>{uploading?'正在上传':'上传封面'}</div></span>}
     </button>
    </Upload>
    {coverKey&&<Button type="link" aria-label="移除礼包封面" disabled={busy||uploading} onClick={()=>{setCoverKey('');setPreview('');setUploadError('');}}>移除封面</Button>}
   </section>
   <section className="v3-gift-section" aria-labelledby="gift-section-basic">
    <h2 id="gift-section-basic">基础信息</h2>
    <label htmlFor="gift-title">标题</label>
    <Input disabled={busy||uploading} id="gift-title" aria-label="礼包标题" maxLength={160} value={title} onChange={e=>setTitle(e.target.value)} placeholder="礼包标题"/>
    <label htmlFor="gift-desc">礼包说明</label>
    <Input.TextArea disabled={busy||uploading} id="gift-desc" aria-label="礼包说明" maxLength={1000} rows={5} value={description} onChange={e=>setDescription(e.target.value)} placeholder="写给消费者看的礼包介绍、领取说明"/>
    <p className="v3-gift-help">{description.trim().length} / 1000</p>
   </section>
   <section className="v3-gift-section" aria-labelledby="gift-section-reward">
    <h2 id="gift-section-reward">奖励内容</h2>
    <label htmlFor="gift-kind">奖励类型</label>
    <Select disabled={busy||uploading} id="gift-kind" aria-label="奖励类型" value={kind} onChange={setKind} options={[{value:'contribution',label:'消费值'},{value:'voucher',label:'消费券'}]}/>
    <label htmlFor="gift-units">奖励数量</label>
    <Input disabled={busy||uploading} id="gift-units" aria-label="奖励数量" value={units} onChange={e=>setUnits(e.target.value)} placeholder="正整数"/>
    <p className="v3-gift-help">奖励类型和数量须等客户确认后再开放，当前保存不会向消费者发放。</p>
   </section>
   <section className="v3-gift-section" aria-labelledby="gift-section-publish">
    <h2 id="gift-section-publish">发布设置</h2>
    <label htmlFor="gift-state">状态</label>
    <Select disabled={busy||uploading} id="gift-state" aria-label="礼包状态" value={state} onChange={setState} options={[{value:'draft',label:'草稿，仅后台可见'},{value:'archived',label:'已下架，消费者不可见'}]}/>
    <p className="v3-gift-help">草稿可反复修改。奖励规则确认前不能发布。</p>
   </section>
   <Space wrap>
    <Button type="primary" htmlType="submit" aria-label="保存礼包" loading={busy} disabled={uploading}>保存</Button>
    <Button aria-label="保存并下架礼包" loading={busy} disabled={uploading} onClick={()=>save('archived')}>保存并下架</Button>
    <Button aria-label="取消编辑礼包" disabled={uploading} onClick={leave}>取消</Button>
   </Space>
  </form>}
 </Card>;
}

function RewardVideoStatistics({statistics,onRefresh}){
 const s=statistics;

 if(!s)return <Alert
   type="info"
   showIcon
   message="观看奖励统计尚未加载"
 />;

 const metrics=[
   ['观看用户',s.sessions.viewers,'人'],
   ['观看会话',s.sessions.sessions,'次'],
   ['达到有效时长',s.sessions.qualified_sessions,'次'],
   ['取消会话',s.sessions.cancelled_sessions,'次'],
   ['累计奖励领取',s.claims.claims,'次'],
   ['累计领取消费值',s.claims.reward_units,''],
   ['新版账本核验',s.verified.reward_units,'消费值'],
   ['今日领取消费值',s.today.reward_units,'']
 ];

 const status={
   legacy:'历史领取记录',
   verified:'新版账本已核验',
   unverified:'账本关联待核查'
 };

 return <div style={{margin:'20px 0'}}>
   <Space style={{marginBottom:12}}>
     <Typography.Title level={5} style={{margin:0}}>
       观看及奖励统计
     </Typography.Title>
     <Button onClick={onRefresh}>刷新统计</Button>
   </Space>

   <Alert
     type="info"
     showIcon
     style={{marginBottom:16}}
     message="观看统计从新版会话启用后开始记录；历史领取与新版账本核验分别统计。今日按北京时间自然日计算。"
   />

   <div style={{
     display:'grid',
     gridTemplateColumns:'repeat(auto-fit,minmax(180px,1fr))',
     gap:12,
     marginBottom:20
   }}>
     {metrics.map(([label,value,unit])=>
       <Card key={label} size="small">
         <div style={{color:'#595959',fontSize:13}}>
           {label}
         </div>
         <div style={{
           fontSize:24,
           fontWeight:600,
           marginTop:8,
           overflowWrap:'anywhere'
         }}>
           {value??'—'}
           <span style={{fontSize:12,marginLeft:6}}>
             {unit}
           </span>
         </div>
       </Card>
     )}
   </div>

   <Typography.Title level={5}>
     片源观看统计
   </Typography.Title>

   <List
     bordered
     dataSource={s.clip_statistics||[]}
     locale={{emptyText:'暂无片源统计'}}
     renderItem={item=>
       <List.Item>
         <List.Item.Meta
           title={item.title}
           description={
             `观看用户 ${item.viewers} 人 · `+
             `观看会话 ${item.sessions} 次 · `+
             `达标 ${item.qualified_sessions} 次 · `+
             `新版核验消费值 ${item.verified_reward_units}`
           }
         />
       </List.Item>
     }
   />


 </div>;
}

function RewardVideoRecords({token,onExpired}){
 const empty={
   user_id:'',
   video_key:'',
   date_from:'',
   date_to:''
 };

 const [filters,setFilters]=useState(empty);
 const [applied,setApplied]=useState(empty);
 const [page,setPage]=useState(1);
 const [size,setSize]=useState(20);
 const [result,setResult]=useState(null);
 const [loading,setLoading]=useState(false);
 const [error,setError]=useState('');
 const [revision,setRevision]=useState(0);

 useEffect(()=>{
   const ctrl=new AbortController();

   const query=new URLSearchParams({
     page:String(page),
     page_size:String(size)
   });

   Object.entries(applied).forEach(([key,value])=>{
     if(value)query.set(key,value);
   });

   setLoading(true);
   setError('');
   setResult(null);

   api('admin/reward-video-clips?'+query.toString(),{
     token,signal:ctrl.signal
   }).then(data=>{
     if(ctrl.signal.aborted)return;

     if(!data.records_page||
        !Array.isArray(data.records_page.items)){
       throw new Error('INVALID_RECORDS_RESPONSE');
     }

     setResult(data.records_page);

   }).catch(e=>{
     if(ctrl.signal.aborted)return;
     setError(messageFor(e));
     if(e.status===401)onExpired();
   }).finally(()=>{
     if(!ctrl.signal.aborted)setLoading(false);
   });

   return()=>ctrl.abort();

 },[token,onExpired,page,size,applied,revision]);

 function search(){
   if(filters.date_from&&filters.date_to&&
      filters.date_from>filters.date_to){
     setError('开始日期不能晚于结束日期');
     return;
   }

   setPage(1);
   setApplied({
     ...filters,
     user_id:filters.user_id.trim(),
     video_key:filters.video_key.trim()
   });
 }

 const status={
   legacy:'历史领取',
   verified:'新版账本已核验',
   unverified:'待核查'
 };

 return <Card
   size="small"
   title="奖励领取记录"
   style={{margin:'16px 0'}}
   extra={<Button
     disabled={loading}
     onClick={()=>setRevision(x=>x+1)}
   >刷新</Button>}
 >
   <div style={{
     display:'grid',
     gridTemplateColumns:'repeat(auto-fit,minmax(180px,1fr))',
     gap:12,
     marginBottom:16
   }}>
     {[
       ['user_id','会员编号','text'],
       ['video_key','视频标识','text'],
       ['date_from','开始日期（北京时间）','date'],
       ['date_to','结束日期（北京时间）','date']
     ].map(([key,label,type])=>
       <label key={key}>
         {label}
         <Input
           aria-label={label}
           type={type}
           value={filters[key]}
           disabled={loading}
           style={{marginTop:6}}
           onChange={e=>setFilters(x=>({
             ...x,[key]:e.target.value
           }))}
         />
       </label>
     )}
   </div>

   <Space wrap style={{marginBottom:16}}>
     <Button type="primary"
       loading={loading}
       onClick={search}
     >查询</Button>
     <Button disabled={loading} onClick={()=>{
       setFilters({...empty});
       setApplied({...empty});
       setPage(1);
     }}>重置</Button>
   </Space>

   {error&&<Alert
     type="error"
     showIcon
     message={error}
     style={{marginBottom:12}}
   />}

   {loading&&<Spin/>}

   {result&&<>
     <Typography.Text>
       查询结果：{result.total} 条，
       合计 {result.reward_units} 消费值
     </Typography.Text>

     <div style={{overflowX:'auto',marginTop:12}}>
       <table style={{
         width:'100%',
         minWidth:1100,
         borderCollapse:'collapse'
       }}>
         <thead>
           <tr style={{background:'#fafafa'}}>
             {[
               '记录编号','会员编号','视频标识',
               '观看秒数','消费值','流水编号',
               '核验状态','领取时间'
             ].map(x=><th key={x} scope="col"
               style={{padding:12,textAlign:'left'}}
             >{x}</th>)}
           </tr>
         </thead>
         <tbody>
           {result.items.map(item=>
             <tr key={item.id} style={{
               borderBottom:'1px solid #f0f0f0'
             }}>
               {[
                 item.id,item.user_id,item.video_key,
                 item.watch_seconds,item.reward_units,
                 item.contribution_entry_id,
                 status[item.verification]||'未知',
                 formatUtcTime(item.created_at)
               ].map((value,index)=>
                 <td key={index} style={{padding:12}}>
                   {value??'—'}
                 </td>
               )}
             </tr>
           )}
           {!result.items.length&&
             <tr><td colSpan={8} style={{
               padding:24,textAlign:'center'
             }}>暂无符合条件的奖励记录</td></tr>
           }
         </tbody>
       </table>
     </div>

     <Space wrap style={{marginTop:16}}>
       <Button disabled={page<=1||loading}
         onClick={()=>setPage(x=>x-1)}
       >上一页</Button>

       <span>
         第 {page} / {Math.max(1,Math.ceil(
           Number(result.total)/size
         ))} 页
       </span>

       <Button disabled={
         loading||page>=10000||
         page*size>=Number(result.total)
       } onClick={()=>setPage(x=>x+1)}
       >下一页</Button>

       <label>
         每页{' '}
         <select
           aria-label="每页记录数"
           value={size}
           disabled={loading}
           onChange={e=>{
             setSize(Number(e.target.value));
             setPage(1);
           }}
         >
           {[10,20,50,100].map(n=>
             <option key={n} value={n}>{n} 条</option>
           )}
         </select>
       </label>
     </Space>
   </>}
 </Card>;
}


export function RewardVideoEditor({token,onExpired,onDirty,onBack}){
const saveLock=useRef(false);
 const [statistics,setStatistics]=useState(null);

 const [data,setData]=useState(null),[seconds,setSeconds]=useState(''),[reward,setReward]=useState(''),[cap,setCap]=useState(''),[error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false);
 const [clips,setClips]=useState([]),[clipKey,setClipKey]=useState('home_reward_slot'),[clipTitle,setClipTitle]=useState('平台激励片源'),[clipDuration,setClipDuration]=useState('20'),[file,setFile]=useState(null),[clipBusy,setClipBusy]=useState(false);
 const [fundingOpen,setFundingOpen]=useState(false);
 const dirty=!!data&&(seconds!==String(data.min_watch_seconds??'')||reward!==(data.reward_units??'')||cap!==(data.daily_cap_units??''));
 useDirtyGuard(dirty,onDirty);
 async function loadClips(signal){
  try{const d=await api('admin/reward-video-clips',{token,signal});if(!signal?.aborted){
      setClips(d.items||[]);
      setStatistics(d.statistics||null);
    }}catch(e){if(!signal?.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}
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
 if(fundingOpen)return <RewardCampaignFundingWorkspace
      token={token}
      onExpired={onExpired}
      request={api}
      confirmAction={message=>businessDialog.confirm(message)}
      onBack={()=>setFundingOpen(false)}
    />;
 return <Card className="v3-rules-editor" title="激励视频管理" extra={<Button aria-label="返回短视频管理" onClick={
async ()=>{
  if(saveLock.current||busy||clipBusy)return;
  if((dirty||file)&&!(await businessDialog.leave('当前资料尚未保存，确定返回？')))return;
  onBack();
}
}>返回</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="后台上传平台片源 + 配置有效观看秒数；消费者端自有播放器观看后领取。不接入第三方广告 SDK。"/>

  <div style={{marginBottom:16}}>
    <RewardCampaignReviewEditor
      token={token}
      onExpired={onExpired}
      request={api}
      confirmAction={message=>businessDialog.confirm(message)}
    />
    <span style={{display:'inline-block',width:8}} />
    <RewardCampaignPolicyEditor
      token={token}
      onExpired={onExpired}
      request={api}
      confirmAction={message=>businessDialog.confirm(message)}
    />
    <span style={{display:'inline-block',width:8}} />
    <Button aria-label="打开广告资金管理" onClick={()=>setFundingOpen(true)}>
      广告资金管理
    </Button>
  </div>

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
   <RewardVideoStatistics
     statistics={statistics}
     onRefresh={()=>loadClips()}
   />
   <RewardVideoRecords
     token={token}
     onExpired={onExpired}
   />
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
