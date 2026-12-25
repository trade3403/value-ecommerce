import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import {BrandSelect} from './brand-select.jsx';
import {CategoryCascader} from './category-cascader.jsx';
import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Space,Spin,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {blankDetail,hydrateExtensions,serializeExtensions} from './product-extensions.mjs';
import {ProductOptions} from './product-extension-fields.jsx';
import {SkuMatrix} from './sku-matrix.jsx';
import {emptyMedia,hydrateMedia,serializeMedia} from './product-media.mjs';
import {ProductMedia} from './product-media-fields.jsx';
import {ProductDetailEditor} from './product-detail-editor.jsx';
import {detailHtmlFromRows} from './product-detail-html.mjs';
import {collectDraftIssues,issueSummary,prepareDraftForm} from './product-editor-check.mjs';

export const merchantDraftRoot='merchant/products/v2/drafts';
const root=merchantDraftRoot;
const blankSku=(options=[])=>({sku_code:'',spec_label:'',price:'',list_price:'',imageKey:'',detail:{...blankDetail(),selected:options.map(()=>'')}});
const blank=()=>({merchant_public_id:'',category_id:'',platform_category_id:'',brand_id:'',name:'',subtitle:'',summary:'',unit_name:'',detailHtml:'',attributes:null,mediaForm:emptyMedia(),specEnabled:false,options:[],skus:[blankSku()],shipping_mode:'',free_shipping:''});
const shippingBody=form=>({shipping_mode:form.shipping_mode==='express'||form.shipping_mode==='pickup'?form.shipping_mode:null,free_shipping:form.free_shipping===0||form.free_shipping===1||form.free_shipping==='0'||form.free_shipping==='1'?Number(form.free_shipping):null});
const freeShippingValue=v=>v===0||v==='0'?'0':v===1||v==='1'?'1':'';
const errorText=e=>e.status===503?(e.message==='MERCHANT_DRAFTS_DISABLED'?'商家商品草稿功能尚未开放':'商品草稿服务暂不可用（数据库或接口未就绪）'):e.status===404?'记录不存在或不可访问':e.status===403?'没有商品草稿权限':e.status===409?({VERSION_CONFLICT:'草稿版本已变化，请保留输入并重新打开最新草稿',DRAFT_EXISTS:'已有草稿，请从草稿列表重新打开',SKU_CODE_CONFLICT:'这个货号已经用过，请换一个货号',SPU_CODE_CONFLICT:'这个商品货号已经用过，请换一个',ATTRIBUTES_REQUIRED:'已有扩展属性，请重新打开最新草稿',SPECIFICATIONS_REQUIRED:'已有规格配置，请重新打开最新草稿',MEDIA_REQUIRED:'已有图片关联，请重新打开最新草稿',SHIPPING_REQUIRED:'已有配送信息，请重新打开最新草稿',MEDIA_NOT_AVAILABLE:'图片资源不存在或不属于当前商家，请重新选择',PREFILL_INCOMPLETE:'正式商品资料超出编辑上限或规格、图片关联不完整，已阻止保存，请先核对原商品资料',IDEMPOTENCY_CONFLICT:'请求编号冲突，请核对草稿列表'}[e.message]||'保存冲突，请核对最新草稿'):e.status===422?'保存未通过。请检查商品名称、分类、货号和售价；售价直接填数字即可，例如 12 或 12.5。':'请求失败，请重试';
function query(values){return '?'+new URLSearchParams(values).toString();}
const editorTabs=[['basic','基础信息'],['spec','规格库存'],['detail','商品详情'],['logistics','物流']];
function Option({id,label,value,onChange,items,disabled,required}){
 return <div className="editor-field"><span className="editor-label">{required&&<i aria-hidden="true">*</i>}{label}</span><span className="editor-control"><select id={id} aria-label={label} value={value||''} onChange={e=>onChange(e.target.value)} disabled={disabled} aria-required={required||undefined}><option value="">请选择</option>{value&&!items.some(i=>i.value===value)&&<option value={value} disabled>当前值 {value}（未在可选范围）</option>}{items.map(i=><option key={i.value} value={i.value}>{i.label}</option>)}</select></span></div>;
}
function IssueAlert({error,issues}){
 if(!error)return null;
 return <Alert type="error" showIcon message={error} description={issues.length?<ul className="editor-issues">{issues.map(item=><li key={item.id+item.text}>{item.text}</li>)}</ul>:null}/>;
}
async function options(kind,merchant,token,signal){
 const items=[];
 for(let page=1;page<=100;page++){
  const d=await api(root+'/options'+query({kind,page:String(page),page_size:'100',...(merchant?{merchant_public_id:merchant}:{})}),{token,signal});
  if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw Error('INVALID_OPTIONS');
  items.push(...d.items);
  if(items.length>=d.total)return items;
  if(!d.items.length)throw Error('INCOMPLETE_OPTIONS');
 }
 throw Error('TOO_MANY_OPTIONS');
}
export function ProductDraftList({token,onExpired,onBack,onOpen}){
 const [data,setData]=useState(null),[error,setError]=useState(''),[page,setPage]=useState(1),[retry,setRetry]=useState(0);
 useEffect(()=>{const ctrl=new AbortController();setError('');setData(null);api(root+query({page:String(page),page_size:'20'}),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d);}).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});return()=>ctrl.abort();},[token,page,retry,onExpired]);
 return <section className="product-detail-page" data-testid="merchant-catalog-draft-list"><div className="head"><div><h1>商品草稿列表</h1><p>仅草稿，不代表正式商品已新增或上架。</p></div><Button onClick={onBack}>返回商品列表</Button></div>{error?<Alert type="error" message={error} action={<Button aria-label="重试" autoInsertSpace={false} onClick={()=>setRetry(n=>n+1)}>重试</Button>}/>:!data?<Card><Spin/> 正在读取草稿</Card>:<Card><Table rowKey="draft_id" pagination={false} scroll={{x:'max-content'}} dataSource={data.items} columns={[{title:'草稿编号',dataIndex:'draft_id'},{title:'商品名称',dataIndex:'name'},{title:'所属商家',dataIndex:'merchant_name'},{title:'版本',dataIndex:'revision'},{title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},{title:'操作',render:(_,r)=><Button type="link" aria-label={'继续编辑草稿 '+r.draft_id} onClick={()=>onOpen(r.draft_id)}>继续编辑</Button>}]}/><Space wrap><span>共 {data.total} 条 · 第 {page} 页</span><Button disabled={page===1} onClick={()=>setPage(n=>n-1)}>上一页</Button><Button disabled={page>=Math.ceil(data.total/20)} onClick={()=>setPage(n=>n+1)}>下一页</Button></Space></Card>}</section>;
}
export function ProductEditor({route,token,onExpired,onBack,onSaved,onDirty,onBusy,savedNotice}){
 const [form,setForm]=useState(null),[revision,setRevision]=useState(null),[draft,setDraft]=useState(null),[error,setError]=useState(''),[success,setSuccess]=useState(''),[retry,setRetry]=useState(0);
 const [all,setAll]=useState({merchant:[],platform_category:[]}),[tenant,setTenant]=useState({brand:[]}),[tenantFor,setTenantFor]=useState(null),[tenantRetry,setTenantRetry]=useState(0);
 const [busy,setBusy]=useState(false),[blocked,setBlocked]=useState(false),[uncertain,setUncertain]=useState(false);
 const [changed,setChanged]=useState(false),[imageBusy,setImageBusy]=useState(false),[issues,setIssues]=useState([]),[focusId,setFocusId]=useState(''),[step,setStep]=useState('basic');
 const pending=useRef(null),heading=useRef(null),mounted=useRef(true),saving=useRef(false),imageSaving=useRef(false);
 function uploadBusy(value){imageSaving.current=value;setImageBusy(value);onBusy(value);}
 useEffect(()=>{mounted.current=true;heading.current?.focus();return()=>{mounted.current=false;};},[]);
 useEffect(()=>{
  const ctrl=new AbortController();setError('');setForm(null);setBlocked(false);setChanged(false);setStep('basic');
  (async()=>{
   const [merchants,cats]=await Promise.all([options('merchant',null,token,ctrl.signal),options('platform_category',null,token,ctrl.signal)]);
   if(merchants.length!==1||typeof merchants[0].value!=='string')throw Error('INVALID_MERCHANT_SCOPE');
   let data=null;
   if(route.mode!=='new')data=await api(root+(route.mode==='edit'?'/prepare':'/detail')+query({[route.mode==='edit'?'product_id':'draft_id']:route.id}),{token,signal:ctrl.signal});
   if(ctrl.signal.aborted)return;
   setAll({merchant:merchants,platform_category:cats});
   if(data){
    if(!data.payload||data.payload.merchant_public_id!==merchants[0].value||!Array.isArray(data.payload.skus))throw Error('INVALID_DRAFT');
    setRevision(data.revision);setDraft(data.draft_id);
    setBlocked(data.truncated===true);
    const extensions=hydrateExtensions(data.payload,data.payload.skus.length?data.payload.skus:[blankSku()]);
    setForm({...blank(),...data.payload,...extensions,...hydrateMedia(data.payload,extensions.skus),detailHtml:typeof data.payload.detail_html==='string'?data.payload.detail_html:detailHtmlFromRows(data.payload.media?.detail)});
   }else setForm({...blank(),merchant_public_id:merchants[0].value});
  })().catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});
  return()=>ctrl.abort();
 },[route.mode,route.id,token,onExpired,retry]);
 const merchant=form?.merchant_public_id,tenantReady=!!merchant&&tenantFor===merchant;
 useEffect(()=>{
  const ctrl=new AbortController();setTenant({brand:[]});setTenantFor(null);
  if(merchant)options('brand',merchant,token,ctrl.signal).then(brand=>{if(!ctrl.signal.aborted){setTenant({brand});setTenantFor(merchant);}}).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});
  return()=>ctrl.abort();
 },[merchant,token,onExpired,tenantRetry]);
 function change(next){if(saving.current||imageSaving.current||uncertain)return;setForm(next);setChanged(true);setSuccess('');setError('');setIssues([]);setFocusId('');onDirty(true);}
 function field(key,value){change({...form,[key]:value});}
 function skuAt(i,key,value){change({...form,skus:form.skus.map((s,n)=>n===i?{...s,[key]:value}:s)});}
 function showIssues(nextIssues,message){setIssues(nextIssues);setError(message||issueSummary(nextIssues));const id=nextIssues[0]?.id||'';setStep(id.startsWith('spec-')?'spec':'basic');setFocusId(id);}
 useEffect(()=>{
  if(!focusId)return;
  const node=document.getElementById(focusId);
  node?.scrollIntoView({block:'center',behavior:'smooth'});
  node?.focus();
 },[focusId,error,step]);
 async function save(e,thenSubmit=false){
  e?.preventDefault();if(saving.current||imageSaving.current||blocked||!form||!tenantReady)return;
  const prepared=prepareDraftForm(form);
  setForm(prepared);
  const nextIssues=collectDraftIssues(prepared,all,tenant);
  if(nextIssues.length){showIssues(nextIssues);return;}
  let extensions;try{extensions={...serializeExtensions(prepared),...serializeMedia(prepared)};}catch(err){showIssues([{id:'catalog-save-error',text:err.message}],err.message);return;}
  const body={...extensions,...shippingBody(prepared),merchant_public_id:prepared.merchant_public_id,platform_category_id:prepared.platform_category_id,brand_id:prepared.brand_id||null,name:prepared.name,subtitle:prepared.subtitle||null,summary:prepared.summary||null,unit_name:prepared.unit_name||null,detail_html:prepared.detailHtml||'',skus:prepared.skus.map(s=>({...(s.id?{id:s.id}:{}),sku_code:s.sku_code,spec_label:s.spec_label||null,price:s.price,list_price:s.list_price||null})),...(prepared.product_id?{product_id:prepared.product_id}:{}),...(draft?{draft_id:draft,expected_version:revision}:{})};
  const fingerprint=JSON.stringify(body);
  try{if(pending.current?.fingerprint!==fingerprint){const bytes=globalThis.crypto.getRandomValues(new Uint8Array(16));pending.current={fingerprint,key:Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')};}}catch(err){setError('浏览器安全随机数不可用，无法安全保存草稿');return;}
  saving.current=true;onBusy(true);setBusy(true);onDirty(true);setError('');setIssues([]);setFocusId('');setSuccess('');
  try{
   const r=await api(root+'/save',{token,body:{...body,idempotency_key:pending.current.key}});
   if(!mounted.current)return;
   if(typeof r.draft_id!=='string'||typeof r.revision!=='string')throw Error('INVALID_SAVE_RESPONSE');
   pending.current=null;setChanged(false);setUncertain(false);setDraft(r.draft_id);setRevision(r.revision);onDirty(false);
   let notice='草稿保存成功 · 版本 '+r.revision+'，未发布商品';
   if(thenSubmit){
    if(!(await businessDialog.confirm('确认提交当前内容给平台审核？提交后不会自动上架。'))){
     setSuccess(notice);onSaved(r.draft_id,r.revision,notice);return;
    }
    try{
     const bytes=globalThis.crypto.getRandomValues(new Uint8Array(16));
     const key=Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
     const submitted=await api('merchant/products/v2/review-candidates/submit',{token,body:{draft_id:r.draft_id,revision:r.revision,idempotency_key:key}});
     if(!mounted.current)return;
     notice='已提交审核 · 候选编号 '+submitted.candidate_id+'，等待平台处理';
     setSuccess(notice);
    }catch(submitErr){
     if(!mounted.current)return;
     if(submitErr.status===401){onExpired();return;}
     setError(submitErr.status===409?'草稿已保存，但该版本已提交或草稿已变化，请刷新后重试':submitErr.status===503?'草稿已保存，商品审核暂不可用':'草稿已保存，但提交审核失败，请重试');
     return;
    }
   }else setSuccess(notice);
   onSaved(r.draft_id,r.revision,notice);
  }catch(err){
   if(!mounted.current)return;
   if(err.status===401){onExpired();return;}
   if(!err.status||err.status>=500){setUncertain(true);setError('保存结果尚未确认，请使用原请求重试，不要重复新建。');}
   else {setUncertain(false);showIssues([],errorText(err));}
  }finally{saving.current=false;onBusy(false);if(mounted.current)setBusy(false);}
 }
 async function submitReview(){
  if(!draft||!revision||busy||changed)return;
  if(!(await businessDialog.confirm('确认提交当前草稿版本给平台审核？提交后不会自动上架。')))return;
  saving.current=true;onBusy(true);setBusy(true);setError('');
  try{
   const bytes=globalThis.crypto.getRandomValues(new Uint8Array(16));
   const key=Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
   const r=await api('merchant/products/v2/review-candidates/submit',{token,body:{draft_id:draft,revision,idempotency_key:key}});
   if(!mounted.current)return;
   setSuccess('已提交审核 · 候选编号 '+r.candidate_id+'，等待平台处理');
  }catch(err){
   if(!mounted.current)return;
   if(err.status===401){onExpired();return;}
   setError(err.status===409?'该版本已提交或草稿已变化，请刷新后重试':err.status===503?'商品审核暂不可用':'提交审核失败，请重试');
  }finally{saving.current=false;onBusy(false);if(mounted.current)setBusy(false);}
 }
 const title=route.mode==='new'?'新增商品':route.mode==='edit'?'编辑商品':'编辑商品草稿';
 const disabled=busy||blocked||uncertain||imageBusy;
 const stepIndex=editorTabs.findIndex(([id])=>id===step);
 return <section className="product-detail-page catalog-editor editor-v7" data-testid="merchant-catalog-editor" aria-labelledby="catalog-editor-title">
  <div className="editor-page-head">
   <Button type="text" className="editor-back" disabled={busy||imageBusy} onClick={onBack}>返回</Button>
   <h1 id="catalog-editor-title" ref={heading} tabIndex={-1}>{title}</h1>
   <Tag>草稿待审</Tag>
  </div>
  <div className="editor-sheet">
  <Alert type="info" showIcon message="可先保存草稿，也可直接提交平台审核。审核通过并上架前，前台不能购买。"/>
  {error&&!form&&<Alert type="error" showIcon message={error} action={<Button aria-label="重试" autoInsertSpace={false} onClick={()=>setRetry(n=>n+1)}>重试</Button>}/>}
  {error&&form&&!issues.length&&<IssueAlert error={error} issues={issues}/>}
  {form&&merchant&&!tenantReady&&error&&<Button onClick={()=>setTenantRetry(n=>n+1)}>重试选项</Button>}
  {(success||savedNotice)&&<Alert type="success" message={success||savedNotice} showIcon/>}
  {!form?!error&&<Card><Spin/> 正在读取商品资料</Card>:<form onSubmit={save} noValidate>
   {issues.length>0&&<IssueAlert error={error} issues={issues}/>}
   {blocked&&<Alert type="warning" message="规格超过100条，不能截断保存。"/>}
   {route.mode==='edit'&&!draft&&<Alert type="warning" message="已读取正式商品当前支持的基础资料、扩展属性、规格及图片关联。图片仅修改草稿关联，保存不会发布或删除正式商品图片。"/>}
   <div className="editor-tabs editor-v7-tabs" role="tablist" aria-label="商品编辑分区">{editorTabs.map(([id,label])=><button key={id} type="button" role="tab" id={'catalog-tab-'+id} aria-selected={step===id} aria-controls={'catalog-panel-'+id} className={step===id?'is-active':''} onClick={()=>setStep(id)}>{label}</button>)}</div>
   <div id="catalog-panel-basic" role="tabpanel" aria-label="基础信息内容" hidden={step!=='basic'} className="editor-section">
    <p className="editor-draft-meta">{draft?'草稿 '+draft+' · 版本 '+revision:'尚未保存'}</p>
    <fieldset disabled={disabled} className="editor-basic">
     <label className="editor-field"><span className="editor-label"><i aria-hidden="true">*</i>商品名称</span><span className="editor-control"><input id="catalog-name" aria-label="商品名称" value={form.name||''} onChange={e=>field('name',e.target.value)} maxLength={200} aria-required="true"/><small>{(form.name||'').length}/200</small></span></label>
     <label className="editor-field"><span className="editor-label">商品单位</span><span className="editor-control"><input id="catalog-unit" aria-label="商品单位" value={form.unit_name||''} onChange={e=>field('unit_name',e.target.value)} maxLength={32}/></span></label>
    </fieldset>
   <ProductMedia key={(merchant||'none')+'-basic'} form={form} change={change} token={token} onExpired={onExpired} disabled={busy||blocked||uncertain||!tenantReady} canEnable={!form.product_id} onUploadBusy={uploadBusy} parts="basic"/>
    <fieldset disabled={disabled} className="editor-basic">
     <label className="editor-field"><span className="editor-label">所属商家</span><span className="editor-control"><input id="catalog-merchant" aria-label="所属商家" value={all.merchant[0]?.label||merchant||''} readOnly/></span></label>
     <CategoryCascader id="catalog-platform" label="商品分类" value={form.platform_category_id} onChange={v=>field('platform_category_id',v)} items={all.platform_category} required disabled={disabled}/>
     <BrandSelect id="catalog-brand" label="品牌" value={form.brand_id} onChange={v=>field('brand_id',v)} items={tenantReady?tenant.brand:[]} disabled={disabled||!tenantReady}/>
     <label className="editor-field"><span className="editor-label">副标题</span><span className="editor-control"><input id="catalog-subtitle" aria-label="副标题" value={form.subtitle||''} onChange={e=>field('subtitle',e.target.value)} maxLength={200}/></span></label>
     <label className="editor-field"><span className="editor-label">商品摘要</span><span className="editor-control"><textarea aria-label="商品摘要" value={form.summary||''} onChange={e=>field('summary',e.target.value)} rows={3} maxLength={500}/></span></label>
    </fieldset>
   </div>
   <div id="catalog-panel-spec" role="tabpanel" aria-label="规格库存内容" hidden={step!=='spec'} className="editor-section">
   <ProductOptions form={form} change={change} disabled={disabled}/>
   <SkuMatrix form={form} change={change} disabled={disabled}/>
   <ProductMedia key={(merchant||'none')+'-sku'} form={form} change={change} token={token} onExpired={onExpired} disabled={busy||blocked||uncertain||!tenantReady} canEnable={!form.product_id} onUploadBusy={uploadBusy} parts="sku"/>
   </div>
   <div id="catalog-panel-detail" role="tabpanel" aria-label="商品详情内容" hidden={step!=='detail'} className="editor-section">
   <ProductDetailEditor key={merchant||'none'} form={form} change={change} token={token} onExpired={onExpired} disabled={busy||blocked||uncertain||!tenantReady} onUploadBusy={uploadBusy}/>
   </div>
   <div id="catalog-panel-logistics" role="tabpanel" aria-label="物流内容" hidden={step!=='logistics'} className="editor-section">
    <p className="editor-draft-meta">保存后，审核页和前台商品详情会显示同样的配送信息。运费模板和运费计算尚未启用，这里不填写运费金额。</p>
    <fieldset disabled={disabled} className="editor-basic">
     <div className="editor-field"><span className="editor-label">配送方式</span><span className="editor-control"><select id="catalog-shipping" aria-label="配送方式" value={form.shipping_mode||''} onChange={e=>field('shipping_mode',e.target.value)}><option value="">请选择</option><option value="express">快递配送</option><option value="pickup">到店自提</option></select></span></div>
     <div className="editor-field"><span className="editor-label">是否包邮</span><span className="editor-control"><select id="catalog-free-shipping" aria-label="是否包邮" value={freeShippingValue(form.free_shipping)} onChange={e=>field('free_shipping',e.target.value)}><option value="">请选择</option><option value="1">包邮</option><option value="0">不包邮</option></select></span></div>
    </fieldset>
   </div>
   <div className="editor-actions" id="catalog-save-error">
    {error&&<IssueAlert error={error} issues={issues}/>}
    <Space wrap>
     {stepIndex>0&&<Button htmlType="button" disabled={busy||imageBusy} onClick={()=>setStep(editorTabs[stepIndex-1][0])}>上一步</Button>}
     {stepIndex<editorTabs.length-1&&<Button type="primary" htmlType="button" disabled={busy||imageBusy} onClick={()=>setStep(editorTabs[stepIndex+1][0])}>下一步</Button>}
     <Button type={stepIndex===editorTabs.length-1&&uncertain?'primary':'default'} htmlType="submit" loading={busy} disabled={blocked||imageBusy||!tenantReady}>{uncertain?'重试原保存请求':'保存草稿'}</Button>
     {!uncertain&&<Button type={stepIndex===editorTabs.length-1?'primary':'default'} htmlType="button" loading={busy} disabled={blocked||imageBusy||!tenantReady} onClick={()=>save(null,true)}>提交审核</Button>}
     {draft&&revision&&!changed&&<Button htmlType="button" disabled={busy||imageBusy} onClick={submitReview}>提交已保存版本</Button>}
     <Button aria-label="取消" autoInsertSpace={false} htmlType="button" disabled={busy||imageBusy} onClick={onBack}>取消</Button>
     <Button htmlType="button" disabled={busy||imageBusy} onClick={onBack}>返回商品列表</Button>
    </Space>
   </div>
  </form>}
  </div>
 </section>;
}
