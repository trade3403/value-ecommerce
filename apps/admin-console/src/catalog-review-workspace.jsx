import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Empty,Space,Table,Tag} from 'antd';
import {api,ApiError} from './api.mjs';
import {uploadedKey} from './product-media.mjs';
import {detailRowsFromHtml} from './product-detail-html.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===409?(e.message==='CATALOG_ALREADY_CREATED'?'这个商品已经生成过了，请刷新后继续上架':e.message==='SALE_NOT_READY'?'还不能上架，请检查库存、分类和商家状态':e.message==='REVIEW_DECISION_CONFLICT'?'这条提审已经处理过，请刷新后再看':'当前记录已变化，请刷新后重试'):e.status===422&&e.message==='SALE_NOT_READY'?'还不能上架，请检查库存、分类和商家状态':e.status===503?'商品审核暂不可用':'请求失败，请稍后重试';
const stageLabel={pending:'待审核',accepted:'已通过，待生成商品',created:'已通过，待上架',published:'已上架',rejected:'已拒绝'};
const hex32=()=>[...crypto.getRandomValues(new Uint8Array(16))].map(b=>b.toString(16).padStart(2,'0')).join('');
const text=v=>v===null||v===undefined||v===''?'未填写':String(v);
const money=v=>typeof v==='string'&&/^(0|[1-9][0-9]{0,11})\.[0-9]{2}$/.test(v)?v:text(v);
const shippingLabel=v=>v==='express'?'快递配送':v==='pickup'?'到店自提':text(v);
const freeShippingLabel=v=>v===1||v==='1'?'包邮':v===0||v==='0'?'不包邮':text(v);

async function optionPages(kind,merchant,token,signal){
 const items=[];
 for(let page=1;page<=20;page++){
  const q=new URLSearchParams({kind,page:String(page),page_size:'100',...(merchant?{merchant_public_id:merchant}:{})});
  const d=await api('admin/products/v2/drafts/options?'+q.toString(),{token,signal});
  if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total))throw Error('INVALID_OPTIONS');
  items.push(...d.items);
  if(items.length>=d.total||!d.items.length)return items;
 }
 return items;
}
function labelOf(items,id){
 if(id===null||id===undefined||id==='')return '未填写';
 const hit=items.find(i=>String(i.value)===String(id));
 return hit?.label||('编号 '+id);
}
function ReviewImage({merchant,objectKey,token,onExpired,alt}){
 const [url,setUrl]=useState(''),[error,setError]=useState('');
 useEffect(()=>{
  const c=new AbortController();let local='';setUrl('');setError('');
  if(!uploadedKey(objectKey)){setError('图片关联无法预览');return()=>c.abort();}
  const q=new URLSearchParams({merchant_public_id:merchant,object_key:objectKey});
  fetch('/api/v1/admin/products/v2/images/content?'+q.toString(),{headers:{Authorization:'Bearer '+token,Accept:'image/png, image/jpeg'},credentials:'same-origin',cache:'no-store',signal:c.signal}).then(async r=>{
   if(!r.ok)throw new ApiError(r.status,'IMAGE_REQUEST_FAILED');
   const mime=r.headers.get('Content-Type');
   if(!['image/png','image/jpeg'].includes(mime))throw Error('INVALID_IMAGE_RESPONSE');
   const blob=await r.blob();
   if(!blob.size||blob.size>2097152)throw Error('INVALID_IMAGE_RESPONSE');
   if(c.signal.aborted)return;
   local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{
   if(c.signal.aborted)return;
   if(e.status===401)onExpired();
   else setError(e.status===404?'图片不存在或不属于该商家':'图片读取失败');
  });
  return()=>{c.abort();if(local)URL.revokeObjectURL(local);};
 },[merchant,objectKey,token,onExpired]);
 return <figure className="catalog-review-image">{error?<figcaption role="alert">{error}</figcaption>:url?<img src={url} alt={alt||'提交的商品图片'} data-testid="catalog-review-image"/>:<figcaption>正在读取图片</figcaption>}</figure>;
}
function ReviewDetail({html,merchant,token,onExpired}){
 const parts=String(html).split(/(<img data-object-key="catalog-images\/[0-9a-f]{32}\.(?:jpg|png)" alt="[^"]*">)/g);
 return <div className="catalog-review-detail">{parts.map((part,i)=>{
  const hit=part.match(/^<img data-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))" alt="([^"]*)">$/);
  if(hit)return <ReviewImage key={hit[1]+i} merchant={merchant} objectKey={hit[1]} token={token} onExpired={onExpired} alt={hit[2]||'详情图片'}/>;
  const text=part.replace(/<br\s*\/?>/gi,'\n').replace(/<\/(p|h2|h3|li)>/gi,'\n').replace(/<[^>]+>/g,'').replace(/&quot;/g,'"').replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&amp;/g,'&').trim();
  return text?<p key={i} style={{whiteSpace:'pre-wrap'}}>{text}</p>:null;
 })}</div>;
}

export function CatalogReviewWorkspace({token,onExpired,onBack,onOpenProduct}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[notice,setNotice]=useState(''),[detail,setDetail]=useState(null),[createdId,setCreatedId]=useState('');
 const [labels,setLabels]=useState({merchant:[],platform:[],brand:[]});
 const load=useCallback(()=>{
  const ctrl=new AbortController();setBusy(true);setError('');
  api('admin/products/v2/review-candidates?page=1&page_size=50',{token,signal:ctrl.signal})
   .then(d=>{if(!ctrl.signal.aborted){if(!Array.isArray(d.items))throw Error('INVALID_LIST');setRows(d.items);}})
   .catch(e=>{if(ctrl.signal.aborted)return;setError(messageFor(e));if(e.status===401||e.status===403)onExpired();})
   .finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[token,onExpired]);
 useEffect(()=>load(),[load]);
 async function open(id,keepNotice=false){
  setError('');if(!keepNotice)setNotice('');setCreatedId('');setLabels({merchant:[],platform:[],brand:[]});
  try{
   const d=await api('admin/products/v2/review-candidates/detail?candidate_id='+encodeURIComponent(id),{token});
   if(!d?.payload||typeof d.payload!=='object')throw Error('INVALID_DETAIL');
   setDetail(d);
   const merchant=d.merchant_public_id||d.payload.merchant_public_id;
   const [merchants,platform,brands]=await Promise.all([
    optionPages('merchant',null,token),
    optionPages('platform_category',null,token),
    merchant?optionPages('brand',merchant,token):Promise.resolve([])
   ]);
   setLabels({merchant:merchants,platform,brand:brands});
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
 }
 async function reject(){
  if(!detail?.merchant_id)return;
  if(!(await businessDialog.danger('确认拒绝这次商品提交？拒绝后不会生成商品，也不会上架。')))return;
  setBusy(true);setError('');
  try{
   await api('admin/products/v2/review-candidates/decide',{token,body:{merchant_id:String(detail.merchant_id),candidate_id:detail.candidate_id,revision:detail.revision,decision:'reject_candidate',idempotency_key:hex32()}});
   setNotice('已拒绝这次提交。');
   await open(detail.candidate_id,true);load();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function pass(){
  if(!detail?.merchant_id)return;
  if(!(await businessDialog.confirm('确认通过？通过后会生成正式商品，但还不会上架，顾客暂时买不到。')))return;
  setBusy(true);setError('');
  try{
   if(detail.decision!=='accept_candidate'){
    await api('admin/products/v2/review-candidates/decide',{token,body:{merchant_id:String(detail.merchant_id),candidate_id:detail.candidate_id,revision:detail.revision,decision:'accept_candidate',idempotency_key:hex32()}});
   }
   const transferred=await api('admin/products/v2/review-candidates/transfer',{token,body:{merchant_id:String(detail.merchant_id),candidate_id:detail.candidate_id,revision:detail.revision}});
   try{
    const created=await api('admin/products/v2/publication/create-reviewed',{token,body:{merchant_public_id:detail.merchant_public_id,draft_id:transferred.draft_id,revision:transferred.revision}});
    setCreatedId(String(created.product_id||''));
   }catch(e){
    if(e.status!==409||e.message!=='CATALOG_ALREADY_CREATED')throw e;
   }
   setNotice('已通过。商品已生成，前台还不能购买。确认无误后再点「上架到前台」。');
   await open(detail.candidate_id,true);load();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function publish(){
  const productId=detail?.product_id||createdId;
  if(!productId)return;
  if(!(await businessDialog.confirm('确认上架到前台？上架后顾客可以购买。')))return;
  setBusy(true);setError('');
  try{
   let state=await api('admin/products/status?product_id='+encodeURIComponent(productId),{token});
   if(state.allowed_actions?.includes('approve')){
    await api('admin/products/status',{token,body:{product_id:productId,action:'approve',expected_fingerprint:state.fingerprint,request_key:hex32()}});
    state=await api('admin/products/status?product_id='+encodeURIComponent(productId),{token});
   }
   if(!state.allowed_actions?.includes('publish')&&state.status!==1)throw Object.assign(new Error('SALE_NOT_READY'),{status:422,message:'SALE_NOT_READY'});
   if(state.status!==1){
    await api('admin/products/status',{token,body:{product_id:productId,action:'publish',expected_fingerprint:state.fingerprint,request_key:hex32()}});
   }
   setNotice('已上架到前台。');
   await open(detail.candidate_id,true);load();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 if(detail){
  const p=detail.payload||{};
  const merchant=detail.merchant_public_id||p.merchant_public_id||'';
  const skus=Array.isArray(p.skus)?p.skus:[];
  const media=p.media&&typeof p.media==='object'?p.media:null;
  const gallery=Array.isArray(media?.gallery)?media.gallery:[];
  const details=Array.isArray(media?.detail)?media.detail:[];
  const skuImages=Array.isArray(media?.sku_images)?media.sku_images:[];
  const attributes=p.attributes&&typeof p.attributes==='object'?p.attributes:null;
  const specs=p.specifications&&typeof p.specifications==='object'?p.specifications:null;
  return <section className="product-detail-page" data-testid="catalog-review-detail">
   <div className="head"><div><h1>商品审核</h1><p>先核对商家提交的资料。通过后商品还不会出现在前台，需要再上架。</p></div><Button onClick={()=>setDetail(null)}>返回审核列表</Button></div>
   {error&&<Alert type="error" showIcon message={error}/>}
   {notice&&<Alert type="success" showIcon message={notice}/>}
   <Card title="审核操作">
    <p>当前状态：{stageLabel[detail.stage]||'待审核'}</p>
    <Space wrap>
     {(detail.stage==='pending'||!detail.stage)&&<>
      <Button type="primary" disabled={busy} onClick={pass}>通过</Button>
      <Button danger disabled={busy} onClick={reject}>拒绝</Button>
     </>}
     {detail.stage==='accepted'&&<Button type="primary" disabled={busy} onClick={pass}>通过</Button>}
     {detail.stage==='created'&&<Button type="primary" disabled={busy} onClick={publish}>上架到前台</Button>}
     {(detail.product_id||createdId)&&<Button onClick={()=>onOpenProduct?.(detail.product_id||createdId)}>查看商品</Button>}
    </Space>
   </Card>
   <Card title={p.name||detail.name||'未命名商品'}>
    <Descriptions bordered size="small" column={{xs:1,sm:1,md:2}} items={[
     {key:'name',label:'商品名称',children:text(p.name||detail.name)},
     {key:'merchant',label:'所属商家',children:labelOf(labels.merchant,merchant)},
     {key:'merchant_id',label:'商家编号',children:text(merchant)},
     {key:'platform',label:'商品分类',children:labelOf(labels.platform,p.platform_category_id)},
     {key:'brand',label:'品牌',children:labelOf(labels.brand,p.brand_id)},
     {key:'subtitle',label:'副标题',children:text(p.subtitle)},
     {key:'unit',label:'商品单位',children:text(p.unit_name)},
     {key:'summary',label:'商品摘要',children:text(p.summary)},
     {key:'shipping',label:'配送方式',children:shippingLabel(p.shipping_mode)},
     {key:'free_shipping',label:'是否包邮',children:freeShippingLabel(p.free_shipping)},
     {key:'candidate',label:'候选编号',children:text(detail.candidate_id)},
     {key:'draft',label:'草稿编号',children:text(detail.draft_id)},
     {key:'revision',label:'提交版本',children:text(detail.revision)},
     {key:'created',label:'提交时间',children:formatUtcTime(detail.created_at)},
     {key:'current',label:'是否当前版本',children:detail.is_current?'是':'否，草稿已更新'}
    ]}/>
   </Card>
   <Card title="规格与售价">
    <Table size="small" pagination={false} scroll={{x:'max-content'}} rowKey={(r,i)=>r.sku_code||String(i)} dataSource={skus} locale={{emptyText:'没有提交规格'}} columns={[
     {title:'货号',dataIndex:'sku_code',render:text},
     {title:'规格名称',dataIndex:'spec_label',render:text},
     {title:'售价',dataIndex:'price',render:money},
     {title:'划线价',dataIndex:'list_price',render:money}
    ]}/>
   </Card>
   {attributes&&<Card title="扩展资料">
    <Descriptions bordered size="small" column={{xs:1,sm:1,md:2}} items={[
     ['商品货号','spu_code'],['条码','barcode'],['搜索词','search_keywords'],['生产商','manufacturer_name'],['产地','origin_country_code'],['保障说明','warranty_summary']
    ].map(([label,key])=>({key,label,children:text(attributes[key])}))}/>
    <Table style={{marginTop:12}} size="small" pagination={false} rowKey={(_,i)=>String(i)} dataSource={Array.isArray(attributes.parameters)?attributes.parameters:[]} locale={{emptyText:'没有提交参数'}} columns={[{title:'参数名称',dataIndex:'parameter_name',render:text},{title:'参数值',dataIndex:'parameter_value',render:text}]}/>
   </Card>}
   {specs&&<Card title="规格组合">
    <Table size="small" pagination={false} rowKey={(_,i)=>String(i)} dataSource={Array.isArray(specs.options)?specs.options:[]} locale={{emptyText:'没有提交规格组'}} columns={[{title:'规格组',dataIndex:'option_name',render:text},{title:'规格值',render:(_,row)=>Array.isArray(row.values)?row.values.join(' / '):text(row.values)}]}/>
   </Card>}
   <Card title="提交图片">
    {!media?<Empty description="这次提交没有图片"/>:<div className="catalog-review-media">
     <div><strong>主图</strong>{media.cover_key?<ReviewImage merchant={merchant} objectKey={media.cover_key} token={token} onExpired={onExpired} alt="提交主图"/>:<p>未关联主图</p>}</div>
     <div><strong>轮播图</strong>{gallery.length?<div className="catalog-review-gallery">{gallery.map((row,i)=><ReviewImage key={row.object_key+i} merchant={merchant} objectKey={row.object_key} token={token} onExpired={onExpired} alt={row.alt_text||('轮播图 '+(i+1))}/>)}</div>:<p>未提交轮播图</p>}</div>
     <div><strong>商品详情</strong>{typeof p.detail_html==='string'&&p.detail_html?<ReviewDetail html={p.detail_html} merchant={merchant} token={token} onExpired={onExpired}/>:details.length?<div className="catalog-review-gallery">{details.map((row,i)=><ReviewImage key={row.object_key+i} merchant={merchant} objectKey={row.object_key} token={token} onExpired={onExpired} alt={row.alt_text||('详情图 '+(i+1))}/>)}</div>:<p>未提交商品详情</p>}</div>
     <div><strong>规格图片</strong>{skuImages.length?<div className="catalog-review-gallery">{skuImages.map((row,i)=><div key={row.sku_code+i}><p>货号 {text(row.sku_code)}</p><ReviewImage merchant={merchant} objectKey={row.object_key} token={token} onExpired={onExpired} alt={'货号 '+row.sku_code+' 图片'}/></div>)}</div>:<p>未提交规格图片</p>}</div>
    </div>}
   </Card>
  </section>;
 }
 return <section className="catalog-workspace" data-testid="catalog-review-list">
  <div className="head"><h1>商品审核</h1><Space><Tag>真实 API</Tag><Button onClick={onBack}>返回商品列表</Button><Button onClick={load} disabled={busy}>刷新</Button></Space></div>
  {error&&<Alert type="error" showIcon message={error}/>}
  {notice&&<Alert type="success" showIcon message={notice}/>}
  <Card>
   <Table rowKey="candidate_id" loading={busy} pagination={false} dataSource={rows} columns={[
    {title:'商品名称',dataIndex:'name'},
    {title:'状态',dataIndex:'stage',render:v=>stageLabel[v]||'待审核'},
    {title:'提交时间',dataIndex:'created_at',render:formatUtcTime},
    {title:'操作',render:(_,r)=><Button type="link" onClick={()=>open(r.candidate_id)}>去审核</Button>}
   ]}/>
  </Card>
 </section>;
}
