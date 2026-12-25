import React,{useEffect,useState} from 'react';
import {Alert,Button,Card,ConfigProvider,Empty,Input,Pagination,Space,Table,Tag} from 'antd';
import {api} from './api.mjs';
import zhCN from 'antd/locale/zh_CN';

function CoverThumb({objectKey,productId,token,onExpired}){
 const [url,setUrl]=useState(''),[failed,setFailed]=useState(false);
 useEffect(()=>{
  setUrl('');setFailed(false);
  if(!objectKey)return;
  const ctrl=new AbortController();let local='';
  fetch('/api/v1/merchant/products/v2/images/content?'+new URLSearchParams({object_key:objectKey,...(objectKey.startsWith('demo-products/')?{product_id:String(productId)}:{})}),{headers:{Accept:'image/jpeg, image/png',Authorization:'Bearer '+token},credentials:'same-origin',cache:'no-store',signal:ctrl.signal}).then(async r=>{
   if(!r.ok){const e=Error('IMAGE');e.status=r.status;throw e;}
   if(!['image/jpeg','image/png'].includes(r.headers.get('Content-Type')))throw Error('IMAGE');
   const blob=await r.blob();
   if(!blob.size||blob.size>2097152)throw Error('IMAGE');
   if(ctrl.signal.aborted)return;
   local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setFailed(true);});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[objectKey,productId,token,onExpired]);
 if(!objectKey)return <span className="catalog-thumb-empty">无图</span>;
 return url?<img className="catalog-thumb" src={url} alt="" onError={()=>{setUrl('');setFailed(true);}}/>:<span className="catalog-thumb-empty">{failed?'加载失败':'读取中'}</span>;
}

export function ProductList({token,onExpired,initialPage=1,initialSize=10,draftEnabled,onOpenProduct,onOpenEditor}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[refresh,setRefresh]=useState(0);
 const [pageNumber,setPageNumber]=useState(initialPage),[pageSize,setPageSize]=useState(initialSize),[total,setTotal]=useState(0);
 const [legacy,setLegacy]=useState(false),[keyword,setKeyword]=useState(''),[applied,setApplied]=useState(''),[status,setStatus]=useState('all');
 useEffect(()=>{
  const ctrl=new AbortController();setRows([]);setTotal(null);setBusy(true);setError('');
  const q='?'+new URLSearchParams({page:String(pageNumber),page_size:String(pageSize),keyword:applied,status});
  (async()=>{
   try{const d=await api('merchant/products/v2'+q,{token,signal:ctrl.signal});if(!ctrl.signal.aborted)setLegacy(false);return d;}
   catch(e){if(e.status!==503||ctrl.signal.aborted||applied||status!=='all')throw e;const d=await api('merchant/products'+q,{token,signal:ctrl.signal});if(!ctrl.signal.aborted)setLegacy(true);return d;}
  })().then(d=>{
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw Error('INVALID_LIST');
   setTotal(d.total);
   if(pageNumber>Math.max(1,Math.ceil(d.total/pageSize))){setPageNumber(Math.max(1,Math.ceil(d.total/pageSize)));return;}
   setRows(d.items);
  }).catch(e=>{if(!ctrl.signal.aborted){setError(e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':'商品列表读取失败，请重试');if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[token,refresh,onExpired,pageNumber,pageSize,applied,status]);
 const columns=[
  {title:'商品信息',key:'product',width:340,render:(_,r)=><div className="merchant-product-info">
   <CoverThumb objectKey={r.cover_key} productId={r.id} token={token} onExpired={onExpired}/>
   <div className="merchant-product-text">
    <Button type="link" onClick={()=>onOpenProduct(r.id,pageNumber,pageSize)}>{r.name}</Button>
    <small>商品编号：{r.id}</small>
   </div>
  </div>},
  ...(!legacy?[{title:'商品分类',dataIndex:'platform_category_name',render:v=>String(v??'—')},{title:'品牌',dataIndex:'catalog_brand_name',render:v=>String(v??'—')}]:[]),
  {title:'状态',dataIndex:'status',render:s=><Tag color={Number(s)===1?'green':'default'}>{Number(s)===1?'启用':'未启用'}</Tag>},
  {title:'操作',key:'product-detail',render:(_,r)=><Space size={0}><Button type="link" aria-label={'查看商品详情 '+r.id} onClick={()=>onOpenProduct(r.id,pageNumber,pageSize)}>详情</Button>{draftEnabled&&<Button type="link" aria-label={'编辑商品草稿 '+r.id} onClick={()=>onOpenEditor('edit',r.id,pageNumber,pageSize)}>编辑</Button>}</Space>}
 ];
 return <section className="catalog-workspace catalog-list merchant-list-v2" data-testid="merchant-product-list">
  <div className="head"><div><h1>商品列表</h1></div></div>
  <Card>
   <form className="catalog-search" onSubmit={e=>{e.preventDefault();setPageNumber(1);setApplied(keyword.trim());setRefresh(n=>n+1);}}>
    <label>商品搜索<Input aria-label="商品关键词" value={keyword} maxLength={200} placeholder="商品名称 / 编号 / SPU" disabled={busy} onChange={e=>setKeyword(e.target.value)}/></label>
    <Space wrap>
     <Button type="primary" htmlType="submit" disabled={busy}>查询</Button>
     <Button onClick={()=>{setKeyword('');setApplied('');setStatus('all');setPageNumber(1);}}>重置</Button>
    </Space>
   </form>
   {error&&<Alert type="error" showIcon message={error}/>}
   {!draftEnabled&&<Alert type="info" message="商家商品草稿暂不可用或未获授权"/>}
   {legacy&&<Alert type="warning" showIcon message="V2扩展资料暂不可用，当前显示旧版基础商品列表。"/>}
   <div className="catalog-status-tabs" role="tablist" aria-label="商品状态筛选">
    {[['all','全部商品'],['on','启用商品'],['off','未启用商品']].map(([id,label])=><button key={id} type="button" role="tab" aria-selected={status===id} className={status===id?'is-active':''} onClick={()=>{setPageNumber(1);setStatus(id);}}>{label}</button>)}
   </div>
   <div className="catalog-toolbar">
    <Space wrap>
     <Button type="primary" disabled={!draftEnabled} onClick={()=>onOpenEditor('new',null,pageNumber,pageSize)}>添加商品</Button>
     <Button disabled={!draftEnabled} onClick={()=>onOpenEditor('drafts',null,pageNumber,pageSize)}>商品草稿</Button>
     <Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(n=>n+1)}>刷新</Button>
    </Space>
    
   </div>
   <Table scroll={{x:'max-content'}} rowKey={r=>r.id} loading={busy} columns={columns} dataSource={rows} pagination={false} locale={{emptyText:error?'读取失败':busy?'正在读取':<Empty description="暂无匹配商品"/>}}/>
   <div className="merchant-list-pagination">
    <span data-testid="page-summary">{total===null?(error?'总数读取失败':'正在读取总数'):`第 ${pageNumber} 页 · 共 ${total} 条`}</span>
    <ConfigProvider locale={zhCN}>
     <Pagination current={pageNumber} pageSize={pageSize}
     total={Math.min(total??0,10000*pageSize)} disabled={busy}
     showSizeChanger showQuickJumper pageSizeOptions={[10,20,50,100]}
     onChange={(page,size)=>{setPageNumber(size===pageSize?page:1);setPageSize(size);}}/>
     </ConfigProvider>
   </div>
  </Card>
 </section>;
}
