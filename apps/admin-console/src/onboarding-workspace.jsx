import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Descriptions,Input,Space,Spin,Table,Tag,Pagination,Tabs} from 'antd';
import {api} from './api.mjs';
import {parseOnboardingRoute,onboardingRoute} from './onboarding-route.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对输入信息':e.status===503?'入驻资料暂不可用':'服务暂不可用，请稍后重试';
const statusLabels={draft:'草稿',submitted:'待审核',approved:'已通过',rejected:'已拒绝'};
const label=v=>statusLabels[v]??mappedLabel(v,'其他状态');
const STATUS_OPTS=['','submitted','approved','rejected','draft'];

export function OnboardingWorkspace({token,onExpired}){
 const [route,setRoute]=useState(()=>parseOnboardingRoute(location.hash)||{id:null,page:1,size:10,status:''});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseOnboardingRoute(location.hash)||{id:null,page:1,size:10,status:''});},[]);
 useEffect(()=>{if(!parseOnboardingRoute(location.hash))go(onboardingRoute(null,1,10,''),true);const sync=()=>setRoute(parseOnboardingRoute(location.hash)||{id:null,page:1,size:10,status:''});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card className="v3-onboarding-list" title="入驻审核"><Alert type="error" showIcon message="申请编号无效"/><Button aria-label="返回入驻列表" onClick={()=>go(onboardingRoute(null,route.page,route.size,route.status))}>返回列表</Button></Card>;
 if(route.id)return <OnboardingDetail id={route.id} page={route.page} size={route.size} status={route.status} token={token} onExpired={onExpired} onBack={()=>go(onboardingRoute(null,route.page,route.size,route.status))} onReviewed={()=>go(onboardingRoute(route.id,route.page,route.size,route.status),true)}/>;
 return <OnboardingList route={route} token={token} onExpired={onExpired} onOpen={(id,page,size,status)=>go(onboardingRoute(id,page,size,status))} onPage={(page,size,status)=>go(onboardingRoute(null,page,size,status),true)}/>;
}

function OnboardingList({route,token,onExpired,onOpen,onPage}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,status=route?.status||'';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  const q='admin/merchant-onboarding-requests?page='+page+'&page_size='+size+(status?'&review_status='+encodeURIComponent(status):'');
  api(q,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,status,refresh,onExpired]);
 const columns=[{title:'申请编号',dataIndex:'id'},{title:'商家编号',dataIndex:'merchant_public_id'},{title:'商家名称',dataIndex:'merchant_name'},{title:'登记主体',dataIndex:'legal_name'},{title:'类型',dataIndex:'merchant_kind',render:v=>mappedLabel(v,'其他类型')},{title:'审核状态',dataIndex:'review_status',render:label},{title:'材料数',dataIndex:'document_count'},{title:'提交时间',dataIndex:'submitted_at',render:formatUtcTime},{title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'查看入驻详情 '+r.id} onClick={()=>onOpen(r.id,page,size,status)}>查看详情</Button>}];
 return <Card className="v3-onboarding-list" title="入驻审核" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="正式入驻审核：通过后启用商家主体、商家登录、默认门店和分类；不开放结算打款、资金账户或私有材料原文下载。"/>
  
<Tabs
  aria-label="入驻审核状态筛选"
  activeKey={status||'all'}
  items={STATUS_OPTS.map(s=>({
    key:s||'all',
    label:s?label(s):'全部申请'
  }))}
  onChange={key=>onPage(
    1,size,key==='all'?'':key
  )}
/>

  {error&&<Alert type="error" showIcon message={error}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} columns={columns} dataSource={rows} pagination={false}/>
  
<div className="v3-user-pagination">
  <span data-testid="page-summary">
    {error?'总数未读取':'共 '+total+' 条入驻申请'}
  </span>
  <Pagination
    aria-label="商家入驻审核分页"
    current={page}
    pageSize={size}
    total={error?0:Math.min(total,10000*size)}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(s===size?p:1,s,status)}
  />
</div>

 </Card>;
}

function OnboardingDetail({id,page,size,status,token,onExpired,onBack,onReviewed}){
const reviewLock=useRef(false);
const [detailRevision,setDetailRevision]=useState(0);

 const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[reason,setReason]=useState(''),[actionError,setActionError]=useState('');
 const load=useCallback(()=>{const ctrl=new AbortController();setData(null);setError("");api('admin/merchant-onboarding-requests/detail?request_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired,detailRevision]);
 useEffect(()=>load(),[load]);
 async function decide(decision){
  if(reviewLock.current||busy||
   data?.request?.review_status!=='submitted')return;
if(!['approved','rejected'].includes(decision))return;

if(!(await businessDialog.danger(decision==='approved'
      ?'确认通过入驻申请？将按现有规则启用商家主体及商家登录。'
      :'确认拒绝该入驻申请？')))return;

reviewLock.current=true;
setBusy(true);setActionError('');
  try{
   await api('admin/merchant-onboarding-requests/review',{token,body:{request_id:id,decision,reason_code:decision==='approved'?'platform_approve':'platform_reject',review_reason:reason.trim()||undefined}});
   setData(null);setReason("");onReviewed();setDetailRevision(n=>n+1);
  }catch(e){setActionError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{reviewLock.current=false;setBusy(false);}
 }
 return <Card className="v3-onboarding-detail" title="入驻申请详情" extra={
<Space wrap>
  <Button
    disabled={busy}
    onClick={async ()=>{
      if(reason.trim()&&!(await businessDialog.confirm('审核说明尚未提交，确定刷新？')))return;
      setReason('');
      setDetailRevision(n=>n+1);
    }}
  >刷新详情</Button>
  <Button
    disabled={busy}
    aria-label="返回入驻列表"
    onClick={async ()=>{
      if(reason.trim()&&!(await businessDialog.confirm('审核说明尚未提交，确定返回？')))return;
      onBack();
    }}
  >返回列表</Button>
</Space>
} data-testid="onboarding-detail">
  <Alert type="info" showIcon style={{marginBottom:12}} message="审核通过后启用商家，并授予申请人商家登录、默认门店和分类。结算就绪、资金操作与私有材料下载保持关闭。"/>
  {error?<Alert type="error" message={error}/>:!data?<Spin/>:<>
   <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'申请编号',children:data.request.id},{key:'merchant',label:'商家编号',children:data.request.merchant_public_id},
    {key:'name',label:'商家名称',children:data.request.merchant_name},{key:'legal',label:'登记主体',children:data.request.legal_name},
    {key:'kind',label:'类型',children:data.request.merchant_kind||'—'},{key:'status',label:'申请状态',children:label(data.request.review_status)},
    {key:'mstatus',label:'商家状态',children:String(data.request.merchant_status)},{key:'mreview',label:'商家审核状态',children:label(data.request.merchant_review_status)},
    {key:'contact',label:'联系人',children:data.request.contact_name||'—'},{key:'phone',label:'电话（脱敏）',children:data.request.contact_phone_masked||'—'},
    {key:'addr',label:'经营地址',children:data.request.business_address||'—'},{key:'applicant',label:'申请人',children:data.request.applicant_public_id},
    {key:'reviewer',label:'审核人',children:data.request.reviewer_public_id||'—'},{key:'submitted',label:'提交时间',children:formatUtcTime(data.request.submitted_at)},
    {key:'reviewed',label:'审核时间',children:formatUtcTime(data.request.reviewed_at)},{key:'reason',label:'审核说明',children:data.request.review_reason||'—'}
   ]}/>
   {data.truncated&&<Alert type="warning" style={{marginTop:12}} message="部分材料未显示（最多100条）"/>}
   <h3>资质材料元数据</h3>
   <Table scroll={{x:'max-content'}} size="small" rowKey="id" pagination={false} dataSource={data.documents} columns={[{title:'类型',dataIndex:'document_kind',render:v=>mappedLabel(v,'其他材料')},{title:'材料状态',dataIndex:'review_status',render:label},{title:'有效期',dataIndex:'valid_until'},{title:'已登记对象',dataIndex:'has_object',render:v=>v?'是':'否'},{title:'登记时间',dataIndex:'created_at',render:formatUtcTime}]} locale={{emptyText:'暂无材料登记'}}/>
   {data.request.review_status==='submitted'&&<Card size="small" style={{marginTop:16}} title="平台审核">
    <Space direction="vertical" style={{width:'100%'}}>
     <label>审核说明（可选）<Input.TextArea disabled={busy} aria-label="入驻审核说明" rows={3} maxLength={500} value={reason} onChange={e=>setReason(e.target.value)}/></label>
     {actionError&&<Alert type="error" showIcon message={actionError}/>}
     <Space wrap>
      <Button type="primary" disabled={busy} aria-label="通过入驻申请" onClick={()=>decide('approved')}>通过</Button>
      <Button danger disabled={busy} aria-label="拒绝入驻申请" onClick={()=>decide('rejected')}>拒绝</Button>
     </Space>
    </Space>
   </Card>}
  </>}
 </Card>;
}
