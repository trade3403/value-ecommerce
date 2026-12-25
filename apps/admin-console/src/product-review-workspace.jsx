import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Descriptions,Empty,Input,Segmented,Space,Spin,Table,Tag,Pagination} from 'antd';
import {api} from './api.mjs';
import {parseProductReviewRoute,productReviewRoute} from './product-review-route.mjs';

const labels={pending:'待审核',approved:'已通过',rejected:'未通过'};
const label=v=>labels[v]||'其他状态';
const messageFor=e=>{
 if(e.status===401)return '登录凭据错误或会话已失效';
 if(e.status===403)return '没有访问权限';
 if(e.status===404)return '评价不存在或不可见';
 if(e.status===409)return '当前状态不允许该操作';
 if(e.status===422)return '请核对输入信息';
 return '服务暂不可用，请稍后重试';
};

export function ProductReviewWorkspace({token,onExpired,onDirty}){
 const [route,setRoute]=useState(()=>parseProductReviewRoute(location.hash)||{id:null,page:1,size:10,state:'pending'});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseProductReviewRoute(location.hash)||{id:null,page:1,size:10,state:'pending'});},[]);
 useEffect(()=>{if(!parseProductReviewRoute(location.hash))go(productReviewRoute(null,1,10,'pending'),true);const sync=()=>setRoute(parseProductReviewRoute(location.hash)||{id:null,page:1,size:10,state:'pending'});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card className="v3-review-list" title="商品评价审核"><Alert type="error" showIcon message="评价编号无效"/><Button aria-label="返回评价审核列表" onClick={()=>go(productReviewRoute(null,route.page,route.size,route.state))}>返回列表</Button></Card>;
 if(route.id)return <ProductReviewDetail id={route.id} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(productReviewRoute(null,route.page,route.size,route.state))}/>;
 return <ProductReviewList route={route} token={token} onExpired={onExpired} onOpen={(id,page,size)=>go(productReviewRoute(id,page,size,route.state))} onPage={(page,size)=>go(productReviewRoute(null,page,size,route.state),true)} onState={state=>go(productReviewRoute(null,1,route.size,state),true)}/>;
}

function ProductReviewList({route,token,onExpired,onOpen,onPage,onState}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10,state=route?.state||'pending';
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  api('admin/product-reviews?page='+page+'&page_size='+size+(state==='all'?'':'&state='+encodeURIComponent(state)),{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,state,refresh,onExpired]);
 const columns=[
  {title:'评价编号',dataIndex:'id'},
  {title:'商家',dataIndex:'merchant_name'},
  {title:'商品',dataIndex:'product_name'},
  {title:'评分',dataIndex:'product_rating'},
  {title:'评价内容',dataIndex:'review_text',render:v=>v||'—'},
  {title:'审核状态',dataIndex:'moderation_status',render:label},
  {title:'提交时间',dataIndex:'created_at',render:formatUtcTime},
  {title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'审核评价 '+r.id} onClick={()=>onOpen(r.id,page,size)}>{r.moderation_status==='pending'?'审核':'查看'}</Button>}
 ];
 return <Card className="v3-review-list" title="商品评价审核" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="顾客提交后先待审核。通过后才会出现在对应商品的评价列表，拒绝后不公开。默认只看待审核。"/>
  <div style={{marginBottom:12}}><Segmented aria-label="评价审核状态" value={state} onChange={onState} options={[{label:'待审核',value:'pending'},{label:'已通过',value:'approved'},{label:'未通过',value:'rejected'},{label:'全部',value:'all'}]}/></div>
  {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error} action={<Button size="small" aria-label="重试加载评价审核列表" onClick={()=>setRefresh(x=>x+1)}>重试</Button>}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} columns={columns} dataSource={rows} pagination={false} locale={{emptyText:busy?'加载中':error?'评价审核列表加载失败':<Empty description={state==='pending'?'暂无待审核评价':'暂无商品评价'}/>}}/>
  
<div className="v3-user-pagination">
  <span data-testid="page-summary">
    {error?'总数未读取':'共 '+total+' 条评价'}
  </span>
  <Pagination
    aria-label="商品评价审核分页"
    current={page}
    pageSize={size}
    total={Math.min(total,10000*size)}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||Boolean(error)}
    onChange={(p,s)=>onPage(s===size?p:1,s)}
  />
</div>

 </Card>;
}

function ProductReviewDetail({id,token,onExpired,onDirty,onBack}){
const decisionLock=useRef(false);

 const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[notice,setNotice]=useState(''),[reason,setReason]=useState(''),[tick,setTick]=useState(0);
 useEffect(()=>{const ctrl=new AbortController();setData(null);setError('');api('admin/product-reviews/detail?id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d.item);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired,tick]);
 useEffect(()=>{onDirty?.(!!reason.trim());return()=>onDirty?.(false);},[reason,onDirty]);
 async function decide(decision){
  if(decisionLock.current||busy||!data?.id||data.moderation_status!=='pending')return;
  const text=reason.trim();
  if(decision==='rejected'&&!text){setError('请填写拒绝原因');return;}
  if(!(await businessDialog.danger(decision==='approved'?'确认通过该评价？通过后会公开到商品评价。':'确认拒绝该评价？拒绝后不会公开。')))return;
  decisionLock.current=true;setBusy(true);setError('');setNotice('');
  try{
   const result=await api('admin/product-reviews/decide',{token,body:{review_id:data.id,decision,reason:text}});
   setNotice(result.moderation_status==='approved'?'已通过，评价已公开':result.moderation_status==='rejected'?'已拒绝，评价未公开':'审核结果已记录');
   setReason('');onDirty?.(false);setTick(x=>x+1);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{decisionLock.current=false;setBusy(false);}
 }
 const leave=async ()=>{if(reason.trim()&&!(await businessDialog.leave('有未提交的审核原因，确定离开？')))return;onDirty?.(false);onBack();};
 const canDecide=data?.moderation_status==='pending';
 return <Card className="v3-review-detail" title="商品评价审核详情" extra={<Space>
  {canDecide&&<><Button type="primary" aria-label="通过评价审核" loading={busy} onClick={()=>decide('approved')}>通过</Button><Button danger aria-label="拒绝评价审核" loading={busy} onClick={()=>decide('rejected')}>拒绝</Button></>}
  <Button aria-label="返回评价审核列表" onClick={leave}>返回列表</Button>
 </Space>} data-testid="product-review-detail">
  {notice&&<Alert type="success" showIcon style={{marginBottom:12}} message={notice}/>}
  {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error}/>}
  {!data&&!error?<Spin/>:data&&<>
   <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'评价编号',children:data.id},
    {key:'merchant',label:'商家',children:data.merchant_name||data.merchant_public_id},
    {key:'product',label:'商品',children:data.product_name||data.product_id},
    {key:'rating',label:'商品评分',children:data.product_rating||'—'},
    {key:'service',label:'服务评分',children:data.service_rating||'—'},
    {key:'anon',label:'匿名',children:data.anonymous_flag==='1'?'是':'否'},
    {key:'status',label:'审核状态',children:label(data.moderation_status)},
    {key:'created',label:'提交时间',children:formatUtcTime(data.created_at)},
    {key:'published',label:'公开时间',children:formatUtcTime(data.published_at)},
    {key:'text',label:'评价内容',span:2,children:data.review_text||'—'}
   ]}/>
   {canDecide&&<div style={{marginTop:16}}><label>拒绝原因 <Input.TextArea aria-label="拒绝原因" maxLength={64} value={reason} onChange={e=>setReason(e.target.value)} rows={3} placeholder="通过不用填写；拒绝时请写明原因"/></label><div className="muted" style={{marginTop:8}}>通过不用填写原因。拒绝后评价不会公开，需要写明原因。</div></div>}
  </>}
 </Card>;
}
