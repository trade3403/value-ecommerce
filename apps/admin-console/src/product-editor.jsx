import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import {BrandSelect} from './brand-select.jsx';
import {CategoryCascader} from './category-cascader.jsx';
import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Space,Spin,Table,Tag,Pagination} from 'antd';
import {
  ArrowLeftOutlined,
  ArrowRightOutlined,
  SaveOutlined
} from '@ant-design/icons';
import {api} from './api.mjs';
import {hydrateExtensions,serializeExtensions} from './product-extensions.mjs';
import {ProductOptions} from './product-extension-fields.jsx';
import {blankSku} from './sku-matrix.mjs';
import {normalizeMoney,fillMissingCodes} from './sku-input.mjs';
import {SkuMatrix} from './sku-matrix.jsx';
import {emptyMedia,hydrateMedia,serializeMedia} from './product-media.mjs';
import {ProductMedia} from './product-media-fields.jsx';
import {ProductDetailEditor} from './product-detail-editor.jsx';
import {detailHtmlFromRows} from './product-detail-html.mjs';
import {ProductPublication} from './product-publication.jsx';

const root='admin/products/v2/drafts';
const blank=()=>({merchant_public_id:'',category_id:'',platform_category_id:'',brand_id:'',name:'',subtitle:'',summary:'',unit_name:'',detailHtml:'',attributes:null,mediaForm:emptyMedia(),specEnabled:false,options:[],skus:[blankSku()],shipping_mode:'',free_shipping:''});
const shippingBody=form=>({shipping_mode:form.shipping_mode==='express'||form.shipping_mode==='pickup'?form.shipping_mode:null,free_shipping:form.free_shipping===0||form.free_shipping===1||form.free_shipping==='0'||form.free_shipping==='1'?Number(form.free_shipping):null});
const freeShippingValue=v=>v===0||v==='0'?'0':v===1||v==='1'?'1':'';
const errorText=e=>e.status===503?'商品草稿服务暂不可用（数据库或接口未就绪）':e.status===404?'记录不存在或不可访问':e.status===403?'没有商品草稿权限':e.status===409?({VERSION_CONFLICT:'草稿版本已变化，请保留输入并重新打开最新草稿',DRAFT_EXISTS:'已有草稿，请从草稿列表重新打开',SKU_CODE_CONFLICT:'SKU编码已存在',SPU_CODE_CONFLICT:'SPU编码已存在',ATTRIBUTES_REQUIRED:'已有扩展属性，请重新打开最新草稿',SPECIFICATIONS_REQUIRED:'已有规格配置，请重新打开最新草稿',MEDIA_REQUIRED:'已有图片关联，请重新打开最新草稿',SHIPPING_REQUIRED:'已有配送信息，请重新打开最新草稿',MEDIA_NOT_AVAILABLE:'图片资源不存在或不属于当前商家，请重新选择',PREFILL_INCOMPLETE:'正式商品资料超出编辑上限或规格、图片关联不完整，已阻止保存，请先核对原商品资料',IDEMPOTENCY_CONFLICT:'请求编号冲突，请核对草稿列表'}[e.message]||'保存冲突，请核对最新草稿'):e.status===422?'请核对必填字段、分类、规格和金额格式':'请求失败，请重试';
const money=/^(0|[1-9][0-9]{0,11})\.[0-9]{2}$/;
function query(values){return '?'+new URLSearchParams(values).toString();}
const editorTabs=[['basic','基础信息'],['spec','规格库存'],['detail','商品详情'],['logistics','物流配送']];
function Option({label,value,onChange,items,disabled,required,extra}){
 return <div className="editor-field"><span className="editor-label">{required&&<i aria-hidden="true">*</i>}{label}</span><span className="editor-control"><select aria-label={label} value={value||''} onChange={e=>onChange(e.target.value)} disabled={disabled} required={required}><option value="">请选择</option>{value&&!items.some(i=>i.value===value)&&<option value={value} disabled>当前值 {value}（未在可选范围）</option>}{items.map(i=><option key={i.value} value={i.value}>{i.label}</option>)}</select>{extra}</span></div>;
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
 return <section className="product-detail-page v3-draft-list" data-testid="catalog-draft-list"><div className="head"><div><h1>商品草稿列表</h1><p>仅草稿，不代表正式商品已新增或上架。</p></div><Button onClick={onBack}>返回商品列表</Button></div>{error?<Alert type="error" message={error} action={<Button aria-label="重试" autoInsertSpace={false} onClick={()=>setRetry(n=>n+1)}>重试</Button>}/>:!data?<Card><Spin/> 正在读取草稿</Card>:<Card><Table rowKey="draft_id" pagination={false} scroll={{x:'max-content'}} dataSource={data.items} columns={[{title:'草稿编号',dataIndex:'draft_id'},{title:'商品名称',dataIndex:'name'},{title:'所属商家',dataIndex:'merchant_name'},{title:'版本',dataIndex:'revision'},{title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},{title:'操作',render:(_,r)=><Button type="link" aria-label={'继续编辑草稿 '+r.draft_id} onClick={()=>onOpen(r.draft_id,r.merchant_public_id)}>继续编辑</Button>}]}/>
<div className="v3-user-pagination">
  <span>共 {data.total} 条草稿</span>
  <Pagination
    aria-label="商品草稿分页"
    current={page}
    pageSize={20}
    total={data.total}
    showSizeChanger={false}
    showQuickJumper
    showLessItems
    onChange={setPage}
  />
</div>
</Card>}</section>;
}
export function ProductEditor({route,token,onExpired,onBack,onSaved,onDirty,savedNotice,giftContext=false,giftDirect=false,onGiftCreated}){
 const [form,setForm]=useState(null),[revision,setRevision]=useState(null),[draft,setDraft]=useState(null),[error,setError]=useState(''),[success,setSuccess]=useState(''),[retry,setRetry]=useState(0);
 const [all,setAll]=useState({merchant:[],platform_category:[]}),[tenant,setTenant]=useState({brand:[]}),[tenantFor,setTenantFor]=useState(null),[tenantRetry,setTenantRetry]=useState(0);
 const [busy,setBusy]=useState(false),[blocked,setBlocked]=useState(false),[uncertain,setUncertain]=useState(false);
 const [changed,setChanged]=useState(false),[consumed,setConsumed]=useState(false),[publicationBusy,setPublicationBusy]=useState(false),[step,setStep]=useState('basic');
 const giftRequest=useRef(null);
 const [giftStores,setGiftStores]=useState([]);
 const [giftStore,setGiftStore]=useState('');
 const pending=useRef(null),heading=useRef(null),mounted=useRef(true),saving=useRef(false);
 useEffect(()=>{mounted.current=true;heading.current?.focus();return()=>{mounted.current=false;};},[]);
 useEffect(()=>{
  const ctrl=new AbortController();setError('');setForm(null);setBlocked(false);setChanged(false);setConsumed(false);setStep('basic');
  (async()=>{
   const [merchants,cats]=await Promise.all([options('merchant',null,token,ctrl.signal),options('platform_category',null,token,ctrl.signal)]);
   let data=null;
   if(route.mode!=='new')data=await api(root+(route.mode==='edit'?'/prepare':'/detail')+query({merchant_public_id:route.merchant,[route.mode==='edit'?'product_id':'draft_id']:route.id}),{token,signal:ctrl.signal});
   if(ctrl.signal.aborted)return;
   setAll({merchant:merchants,platform_category:cats});
   if(data){
    if(!data.payload||!Array.isArray(data.payload.skus))throw Error('INVALID_DRAFT');
    setRevision(data.revision);setDraft(data.draft_id);
    setBlocked(data.truncated===true);
    const extensions=hydrateExtensions(data.payload,data.payload.skus.length?data.payload.skus:[blankSku()]);
    setForm({...blank(),...data.payload,...extensions,...hydrateMedia(data.payload,extensions.skus),detailHtml:typeof data.payload.detail_html==='string'?data.payload.detail_html:detailHtmlFromRows(data.payload.media?.detail)});
   }else setForm(blank());
  })().catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});
  return()=>ctrl.abort();
 },[route.mode,route.id,route.merchant,token,onExpired,retry]);
 const merchant=form?.merchant_public_id,tenantReady=!!merchant&&tenantFor===merchant;
 useEffect(()=>{
  const ctrl=new AbortController();setTenant({brand:[]});setTenantFor(null);
  if(merchant)options('brand',merchant,token,ctrl.signal).then(brand=>{if(!ctrl.signal.aborted){setTenant({brand});setTenantFor(merchant);}}).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});
  return()=>ctrl.abort();
 },[merchant,token,onExpired,tenantRetry]);
 useEffect(()=>{
  const ctrl=new AbortController();
  setGiftStores([]);setGiftStore('');
  if(giftDirect&&merchant){
   api('admin/gift-zone/create-options?'+
    new URLSearchParams({merchant_public_id:merchant}),
    {token,signal:ctrl.signal}
   ).then(data=>{
    if(ctrl.signal.aborted)return;
    const rows=Array.isArray(data.items)?data.items:[];
    setGiftStores(rows);
    if(rows.length===1)setGiftStore(rows[0].store_id);
   }).catch(e=>{
    if(ctrl.signal.aborted)return;
    if(e.status===401)onExpired();
    else setError('读取库存门店失败，请重新选择商家');
   });
  }
  return()=>ctrl.abort();
 },[giftDirect,merchant,token,onExpired]);

 function change(next){if(saving.current||uncertain||consumed||publicationBusy)return;setForm(next);setChanged(true);setSuccess('');setError('');onDirty(true);}
 function field(key,value){change({...form,[key]:value});}
 async function save(e,publishGift=false){
  e.preventDefault();if(saving.current||blocked||consumed||publicationBusy||!form||!tenantReady)return;
  if(giftDirect&&giftRequest.current){
   saving.current=true;setBusy(true);setError('');
   try{
    const result=await api(
     'admin/gift-zone/products/create',
     {token,body:giftRequest.current}
    );
    if(!result?.product_id)throw Error('INVALID_CREATE');
    giftRequest.current=null;
    setUncertain(false);onDirty(false);
    onGiftCreated(String(result.product_id));
   }catch(err){
    if(err.status===401){onExpired();return;}
    if(err.status&&err.status<500){
     giftRequest.current=null;setUncertain(false);
    }else setUncertain(true);
    setError('礼包创建失败：'+err.message);
   }finally{
    saving.current=false;
    if(mounted.current)setBusy(false);
   }
   return;
  }
  const selected=(items,v)=>items.some(x=>x.value===v);
  if(!String(form.name||'').trim()){setStep('basic');setError('请填写商品名称');return;}
  if(!selected(all.merchant,form.merchant_public_id)||!selected(all.platform_category,form.platform_category_id)||(form.brand_id&&!selected(tenant.brand,form.brand_id))){setStep('basic');setError('请选择当前有效的商家、商品分类和品牌');return;}
  const prepared={...form,skus:fillMissingCodes(form.skus).map(s=>({
   ...s,price:normalizeMoney(s.price),
   list_price:normalizeMoney(s.list_price)
  }))};
  setForm(prepared);
  if(prepared.skus.some(s=>!money.test(s.price)||(s.list_price&&!money.test(s.list_price)))){setStep('spec');setError('请输入有效商品价格，例如 12 或 12.5');return;}
  const selectedStore=giftStores.find(
   row=>row.store_id===giftStore
  );
  if(giftDirect&&publishGift){
   if(!selectedStore){
    setStep('basic');setError('请选择实际库存门店');return;
   }
   if(!prepared.skus.every(s=>
    /^(0|[1-9][0-9]{0,6})$/.test(String(s.giftStock??''))
   )||!prepared.skus.some(s=>Number(s.giftStock)>0)){
    setStep('spec');
    setError('请填写每个规格的实际库存，至少一个规格库存大于0');
    return;
   }
  }
  let extensions;try{extensions={...serializeExtensions(prepared),...serializeMedia(prepared)};}catch(err){setError(err.message);return;}
  const body={...extensions,...shippingBody(form),merchant_public_id:form.merchant_public_id,platform_category_id:form.platform_category_id,brand_id:form.brand_id||null,name:form.name,subtitle:form.subtitle||null,summary:form.summary||null,unit_name:form.unit_name||null,detail_html:form.detailHtml||'',skus:prepared.skus.map(s=>({...(s.id?{id:s.id}:{}),sku_code:s.sku_code,spec_label:s.spec_label||null,price:s.price,list_price:s.list_price||null})),...(form.product_id?{product_id:form.product_id}:{}),...(draft?{draft_id:draft,expected_version:revision}:{})};
  const fingerprint=JSON.stringify(body);
  try{if(pending.current?.fingerprint!==fingerprint){const bytes=globalThis.crypto.getRandomValues(new Uint8Array(16));pending.current={fingerprint,key:Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')};}}catch(err){setError('浏览器安全随机数不可用，无法安全保存草稿');return;}
  saving.current=true;setBusy(true);onDirty(true);setError('');setSuccess('');
  try{
   const r=await api(root+'/save',{token,body:{...body,idempotency_key:pending.current.key}});
   if(!mounted.current)return;
   if(typeof r.draft_id!=='string'||typeof r.revision!=='string')throw Error('INVALID_SAVE_RESPONSE');
   pending.current=null;setChanged(false);setUncertain(false);setDraft(r.draft_id);setRevision(r.revision);setSuccess('草稿保存成功 · 版本 '+r.revision+'，未发布商品');onDirty(false);
   if(giftDirect&&publishGift){
    const bytes=globalThis.crypto.getRandomValues(
     new Uint8Array(16)
    );
    giftRequest.current={
     merchant_id:String(selectedStore.merchant_id),
     store_id:String(selectedStore.store_id),
     draft_id:r.draft_id,
     revision:r.revision,
     request_key:Array.from(bytes,b=>
      b.toString(16).padStart(2,'0')).join(''),
     stock:Object.fromEntries(
      prepared.skus.map(s=>[
       s.sku_code,Number(s.giftStock)
      ])
     ),
     listed:1,sort_order:0,items:[]
    };
    const result=await api(
     'admin/gift-zone/products/create',
     {token,body:giftRequest.current}
    );
    if(!result?.product_id)throw Error('INVALID_CREATE');
    giftRequest.current=null;
    setUncertain(false);onDirty(false);
    onGiftCreated(String(result.product_id));
   }else{
    onSaved(r.draft_id,form.merchant_public_id,r.revision);
   }
  }catch(err){
   if(!mounted.current)return;
   if(err.status===401){onExpired();return;}
   if(!err.status||err.status>=500){setUncertain(true);setError('保存结果尚未确认，请使用原请求重试，不要重复新建。');}
   else {
     if(giftDirect&&giftRequest.current){
      giftRequest.current=null;
      setUncertain(false);
      setError('礼包创建失败：'+err.message);
     }else{
      setUncertain(false);setError(errorText(err));
     }
    }
  }finally{saving.current=false;if(mounted.current)setBusy(false);}
 }
 const title=giftContext
 ?(route.mode==='new'?'新增礼包商品':
   route.mode==='edit'?'编辑礼包商品资料':'编辑礼包商品草稿')
 :(route.mode==='new'?'新增商品':
   route.mode==='edit'?'编辑商品':'编辑商品草稿');
 const disabled=busy||blocked||uncertain||consumed||publicationBusy;
 const stepIndex=editorTabs.findIndex(([id])=>id===step);
function goStep(next){
    if(busy||publicationBusy)return;
    setStep(next);
    requestAnimationFrame(()=>{
        document.querySelector(
            '.v3-product-editor .editor-v7-tabs'
        )?.scrollIntoView({
            block:'start',
            behavior:'auto'
        });
    });
}
 return <section className="product-detail-page catalog-editor editor-v7 v3-product-editor" data-testid="catalog-editor" aria-labelledby="catalog-editor-title">
  <div className="editor-page-head">
   <Button type="text" icon={<ArrowLeftOutlined/>} className="editor-back" disabled={busy} onClick={onBack}>返回</Button>
   <h1 id="catalog-editor-title" ref={heading} tabIndex={-1}>{title}</h1>
   <div className="v3-editor-head-status">
      {!giftDirect&&<Tag color="blue">仅保存草稿</Tag>}
      <Tag color={changed?'orange':'default'}>
        {uncertain?'保存结果待确认':changed?'有未保存修改':draft?'草稿已建立':'尚未保存'}
      </Tag>
    </div>
  </div>
  <div className="editor-sheet">
  {!giftContext&&<Alert type="info" showIcon message="先保存草稿。草稿不会改现有商品、库存、订单或上架状态。"/>}
  {error&&<Alert type="error" showIcon message={error} action={!form?<Button aria-label="重试" autoInsertSpace={false} onClick={()=>setRetry(n=>n+1)}>重试</Button>:merchant&&!tenantReady?<Button onClick={()=>setTenantRetry(n=>n+1)}>重试选项</Button>:null}/>}
  {(success||savedNotice)&&<Alert type="success" message={success||savedNotice} showIcon/>}
  {!form?!error&&<Card><Spin/> 正在读取商品资料</Card>:<form onSubmit={e=>save(e,false)} noValidate>
   {blocked&&<Alert type="warning" message="SKU记录超过100条，禁止截断保存。"/>}
   {!giftContext&&route.mode==='edit'&&!draft&&<Alert type="warning" message="已读取正式商品当前支持的基础资料、扩展属性、规格及图片关联。历史图片需通过授权接口读取，缺失资源会提示错误；保存仅生成草稿，不会发布。"/>}
   <div className="editor-tabs editor-v7-tabs" role="tablist" aria-label="商品编辑分区">{editorTabs.map(([id,label],index)=><button key={id} type="button" role="tab" id={'catalog-tab-'+id} aria-selected={step===id} aria-controls={'catalog-panel-'+id} className={step===id?'is-active':''} onClick={()=>goStep(id)}
      disabled={busy||publicationBusy}>
      <span className="v3-editor-step-number">{index+1}</span>
      <span>{label}</span>
    </button>)}</div>
   <div id="catalog-panel-basic" role="tabpanel" aria-label="基础信息内容" hidden={step!=='basic'} className="editor-section">
    <div className="v3-editor-section-title">商品基础资料</div><p className="editor-draft-meta">{draft?'草稿 '+draft+' · 版本 '+revision:'尚未保存'}</p>
    <fieldset disabled={disabled} className="editor-basic">
     <Option label="所属商家" value={merchant} onChange={async v=>{if(v===merchant)return;const used=!!(form.detailHtml||(form.mediaForm&&(form.mediaForm.cover_key||form.mediaForm.gallery.length||form.mediaForm.detail.length||form.skus.some(s=>s.imageKey))));if(used&&!(await businessDialog.confirm('切换商家将清除当前草稿图片关联，已上传文件仍保留在原商家。确认？')))return;change({...form,merchant_public_id:v,category_id:'',brand_id:'',mediaForm:emptyMedia(),detailHtml:'',skus:form.skus.map(s=>({...s,imageKey:''}))});}} items={all.merchant} disabled={route.mode!=='new'||!!draft} required/>
     {giftDirect&&
      <label className="editor-field">
       <span className="editor-label">
        <i aria-hidden="true">*</i>库存门店
       </span>
       <span className="editor-control">
        <select
         aria-label="库存门店"
         value={giftStore}
         onChange={e=>{
          setGiftStore(e.target.value);onDirty(true);
         }}
        >
         <option value="">请选择库存门店</option>
         {giftStores.map(row=>
          <option key={row.store_id} value={row.store_id}>
           {row.store_name}
          </option>
         )}
        </select>
       </span>
      </label>}
     {[['商品名称','name',200,true],['商品单位','unit_name',32,false]].map(([label,key,max,required])=><label className="editor-field" key={key}><span className="editor-label">{required&&<i aria-hidden="true">*</i>}{label}</span><span className="editor-control"><input aria-label={label} value={form[key]||''} onChange={e=>field(key,e.target.value)} maxLength={max} required={required}/>{key==='name'&&<small>{(form.name||'').length}/{max}</small>}</span></label>)}
    </fieldset>
   
    <fieldset disabled={disabled} className="editor-basic">
     <CategoryCascader disabled={disabled} label="商品分类" value={form.platform_category_id} onChange={v=>field('platform_category_id',v)} items={all.platform_category} required extra={<Button type="link" htmlType="button" disabled={busy} onClick={()=>{location.hash='#/categories';}}>新增分类</Button>}/>
     <BrandSelect label="品牌" value={form.brand_id} onChange={v=>field('brand_id',v)} items={tenantReady?tenant.brand:[]} disabled={disabled||!tenantReady}/>
     <label className="editor-field"><span className="editor-label">副标题</span><span className="editor-control"><input aria-label="副标题" value={form.subtitle||''} onChange={e=>field('subtitle',e.target.value)} maxLength={200}/></span></label>
     <label className="editor-field"><span className="editor-label">商品摘要</span><span className="editor-control"><textarea aria-label="商品摘要" value={form.summary||''} onChange={e=>field('summary',e.target.value)} rows={3} maxLength={500}/></span></label>
    </fieldset>
   <div className="v3-editor-section-title">商品图片</div>
<ProductMedia key={(merchant||'none')+'-basic'} form={form} change={change} token={token} onExpired={onExpired} disabled={disabled||!tenantReady} canEnable={!form.product_id} parts="basic"/>
</div>
   <div id="catalog-panel-spec" role="tabpanel" aria-label="规格库存内容" hidden={step!=='spec'} className="editor-section">
   <div className="v3-editor-section-title">商品规格及 SKU</div><ProductOptions form={form} change={change} disabled={disabled}/>
   <SkuMatrix form={form} change={change}
      disabled={disabled} giftDirect={giftDirect}/>
   <ProductMedia key={(merchant||'none')+'-sku'} form={form} change={change} token={token} onExpired={onExpired} disabled={disabled||!tenantReady} canEnable={!form.product_id} parts="sku"/>
   </div>
   <div id="catalog-panel-detail" role="tabpanel" aria-label="商品详情内容" hidden={step!=='detail'} className="editor-section">
   <div className="v3-editor-section-title">商品详情编辑</div><ProductDetailEditor key={merchant||'none'} form={form} change={change} token={token} onExpired={onExpired} disabled={disabled||!tenantReady}/>
   </div>
   <div id="catalog-panel-logistics" role="tabpanel" aria-label="物流内容" hidden={step!=='logistics'} className="editor-section">
    <div className="v3-editor-section-title">配送设置</div><p className="editor-draft-meta">保存后，审核页和前台商品详情会显示同样的配送信息。运费模板和运费计算尚未启用，这里不填写运费金额。</p>
    <fieldset disabled={disabled} className="editor-basic">
     <div className="editor-field"><span className="editor-label">配送方式</span><span className="editor-control"><select id="catalog-shipping" aria-label="配送方式" value={form.shipping_mode||''} onChange={e=>field('shipping_mode',e.target.value)}><option value="">请选择</option><option value="express">快递配送</option><option value="pickup">到店自提</option></select></span></div>
     <div className="editor-field"><span className="editor-label">是否包邮</span><span className="editor-control"><select id="catalog-free-shipping" aria-label="是否包邮" value={freeShippingValue(form.free_shipping)} onChange={e=>field('free_shipping',e.target.value)}><option value="">请选择</option><option value="1">包邮</option><option value="0">不包邮</option></select></span></div>
    </fieldset>
   </div>
   <div className="editor-actions v3-editor-actions">
      <div className="v3-editor-action-status" role="status">
        {busy?'正在保存…':uncertain?'保存结果待确认':changed?'存在未保存修改':draft?'草稿版本 '+revision:'尚未保存草稿'}
      </div>
    <Space wrap>
     {stepIndex>0&&<Button htmlType="button" disabled={busy} icon={<ArrowLeftOutlined/>} onClick={()=>goStep(editorTabs[stepIndex-1][0])}>上一步</Button>}
     {stepIndex<editorTabs.length-1&&<Button type="primary" htmlType="button" disabled={busy} onClick={()=>goStep(editorTabs[stepIndex+1][0])}>下一步 <ArrowRightOutlined/></Button>}
     <Button type="primary" icon={<SaveOutlined/>} htmlType="submit" loading={busy} disabled={blocked||consumed||publicationBusy||!tenantReady}>{uncertain?'重试原保存请求':'保存草稿'}</Button>
     {giftDirect&&
     <Button
      type="primary"
      htmlType="button"
      loading={busy}
      disabled={blocked||consumed||publicationBusy||!tenantReady}
      onClick={e=>save(e,true)}
     >
      {uncertain?'重试原请求':'保存并上架'}
     </Button>}
     <Button aria-label="取消"  autoInsertSpace={false} htmlType="button" disabled={busy} onClick={onBack}>取消</Button>
     <Button htmlType="button" disabled={busy} onClick={onBack}>{giftContext?'返回礼包配置':'返回商品列表'}</Button>
    </Space>
   </div>
  </form>}
  </div>
  {!giftDirect&&form&&draft&&revision&&<ProductPublication key={draft+':'+revision+':'+String(changed)} token={token} merchant={merchant} draft={draft} revision={revision} disabled={changed||busy||uncertain||blocked} onExpired={onExpired} onBusy={setPublicationBusy} onConsumed={()=>{setConsumed(true);onDirty(false);}}/>}
 </section>;
}
