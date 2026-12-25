import React,{useEffect,useState} from 'react';
import {Alert,Button,Card,ConfigProvider,Empty,Input,Pagination,Space,Table,Tag,Tooltip} from 'antd';
import zhCN from 'antd/locale/zh_CN';
import {
  PlusOutlined,
  ReloadOutlined,
  DownOutlined,
  UpOutlined,
  AuditOutlined,
  FileTextOutlined
} from '@ant-design/icons';
import {api} from './api.mjs';
import {filterFields,cleanFilters,catalogQuery,displayValue,priceRange,stockValue,validExpandedRow} from './product-list-model.mjs';

const emptyFilters={};
const moreKeys=['merchant_public_id','platform_category_id','brand_id','review_status'];

function CoverThumb({id,hasCover,token,onExpired}){
 const [url,setUrl]=useState(''),[failed,setFailed]=useState(false);
 useEffect(()=>{
  setUrl('');setFailed(false);
   if(!hasCover)return;
  const ctrl=new AbortController();let local='';
  fetch('/api/v1/admin/products/v2/expanded/image?'+new URLSearchParams({record_id:id,kind:'cover'}),{headers:{Accept:'image/jpeg, image/png',Authorization:'Bearer '+token},credentials:'same-origin',cache:'no-store',signal:ctrl.signal}).then(async r=>{
   if(!r.ok){const e=Error('IMAGE');e.status=r.status;throw e;}
   if(!['image/jpeg','image/png'].includes(r.headers.get('Content-Type')))throw Error('IMAGE');
   const blob=await r.blob();
   if(!blob.size||blob.size>2097152)throw Error('IMAGE');
   if(ctrl.signal.aborted)return;
   local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setFailed(true);});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[id,hasCover,token,onExpired]);
 if(!hasCover)return <span className="catalog-thumb-empty">无图</span>;
 return url?<img className="catalog-thumb" src={url} alt="" onError={()=>{setUrl('');setFailed(true);}}/>:<span className="catalog-thumb-empty">{failed?'加载失败':'读取中'}</span>;
}

export function ProductList({route,filters=emptyFilters,onFilters,onPage,onOpen,onOpenEditor,token,onExpired}){
 const [draft,setDraft]=useState(filters),[rows,setRows]=useState([]),[total,setTotal]=useState(null),[busy,setBusy]=useState(true),[error,setError]=useState(''),[legacy,setLegacy]=useState(false),[refresh,retry]=useState(0),[more,setMore]=useState(()=>moreKeys.some(key=>filters[key]));
 const page=route?.page||1,size=route?.size||10;
 const query=catalogQuery(page,size,filters);
 useEffect(()=>{setDraft(filters);},[filters]);
 useEffect(()=>{
  const ctrl=new AbortController();setRows([]);setTotal(null);setBusy(true);setError('');setLegacy(false);
  (async()=>{
   let data,old=false;
   try{data=await api('admin/products/v2/expanded?'+query,{token,signal:ctrl.signal});}
   catch(e){if(e.status!==503||ctrl.signal.aborted||Object.keys(cleanFilters(filters)).length)throw e;old=true;data=await api('admin/products?page='+page+'&page_size='+size,{token,signal:ctrl.signal});}
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(data?.items)||!Number.isSafeInteger(data.total)||data.total<0||(!old&&!data.items.every(validExpandedRow)))throw Error('INVALID_LIST');
   setLegacy(old);setTotal(data.total);setRows(data.items);
   const last=Math.max(1,Math.ceil(data.total/size));if(page>last)onPage(last,size);
  })().catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403){onExpired();return;}setError(e.status===422?'查询条件无效，请核对编号及状态':e.status===503?'商品扩展查询暂不可用，已保留筛选条件；重试或重置筛选。':'商品列表读取失败，请重试');}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[query,page,size,token,onExpired,onPage,refresh]);
 const statusTab=filters.status===undefined||filters.status===''?'all':String(filters.status)==='1'?'on':String(filters.status)==='0'?'off':'other';
 const columns=[
  {title:'商品信息',key:'product',width:320,render:(_,r)=>
    <div className="product-list-info">
      {!legacy&&<CoverThumb id={r.id} hasCover={Number(r.has_cover)===1} token={token} onExpired={onExpired}/>}
      <div className="product-list-text">
        <Button type="link" className="product-list-name" onClick={()=>onOpen(r.id,page,size)}>{displayValue(r.name)}</Button>
        <small>商品编号：{displayValue(r.id)}</small>
      </div>
    </div>},
  {title:'所属商家',dataIndex:'merchant_name',render:displayValue},
  {title:'商品分类',key:'category',render:(_,r)=>legacy?displayValue(r.category_name):([r.platform_root_name,r.platform_parent_name,r.platform_category_name].filter(Boolean).join(' / ')||displayValue(r.platform_category_name))},
  ...(!legacy?[
   {title:<Tooltip title="各规格记录价，不代表实际成交价">售价</Tooltip>,key:'price',render:(_,r)=>priceRange(r.catalog_price_min,r.catalog_price_max)},
   {title:<Tooltip title="已登记的库存记录汇总">库存</Tooltip>,dataIndex:'recorded_stock_quantity',render:stockValue},
   {title:'规格数',dataIndex:'sku_count',render:displayValue},
   {title:<Tooltip title="已登记的预占库存，不代表实际可售库存">预占库存</Tooltip>,dataIndex:'recorded_reserved_quantity',render:stockValue},
   {title:'品牌',dataIndex:'catalog_brand_name',render:displayValue}
  ]:[]),
  {title:'状态',dataIndex:'status',render:v=><Tag color={Number(v)===1?'green':'default'}>{Number(v)===1?'启用':Number(v)===0?'未启用':displayValue(v)}</Tag>},
  {title:'操作',key:'actions',width:116,fixed:'right',render:(_,r)=><Space size={0}><Button type="link" aria-label={'查看商品详情 '+r.id} onClick={()=>onOpen(r.id,page,size)}>详情</Button>{r.merchant_public_id&&<Button type="link" aria-label={'编辑商品 '+r.id} onClick={()=>onOpenEditor('edit',r.id,r.merchant_public_id,page,size)}>编辑</Button>}</Space>}
 ];
 const apply=next=>onFilters(cleanFilters(next));
 return <section className="catalog-workspace catalog-list v3-product-list" data-testid="admin-product-list">
 <div className="head v3-product-heading"><div><h1>商品管理</h1></div></div>
 <Card className="v3-product-search-card">
 <form className="catalog-search" onSubmit={e=>{e.preventDefault();apply(draft);}}>
  <label>商品搜索<Input aria-label="商品关键词" value={draft.keyword??''} maxLength={200} placeholder="商品编号 / SPU / 名称" disabled={busy||legacy} onChange={e=>setDraft(v=>({...v,keyword:e.target.value}))}/></label>
  <Space wrap>
   <Button type="primary" htmlType="submit" aria-label="查询商品" disabled={busy||legacy}>查询</Button>
   <Button htmlType="button" aria-label="重置商品筛选" disabled={busy} onClick={()=>{setDraft({});apply({});}}>重置</Button>
   <Button htmlType="button" disabled={busy||legacy} onClick={()=>setMore(v=>!v)}>{more?'收起筛选':'更多筛选'}{more?<UpOutlined/>:<DownOutlined/>}</Button>
   <Button htmlType="button" aria-label="刷新" icon={<ReloadOutlined/>} autoInsertSpace={false} disabled={busy} onClick={()=>retry(n=>n+1)}>刷新</Button>
  </Space>
  {more&&<div className="catalog-more">{filterFields.filter(([key])=>moreKeys.includes(key)).map(([key,label,maxLength,placeholder])=><label key={key}>{label}<Input aria-label={label} value={draft[key]??''} maxLength={maxLength} placeholder={placeholder} disabled={busy||legacy} onChange={e=>setDraft(v=>({...v,[key]:e.target.value}))}/></label>)}</div>}
 </form></Card>
<Card className="v3-product-table-card">
 {legacy&&<Alert type="warning" showIcon message="V2商品扩展暂不可用，当前显示旧版基础资料。旧库不支持扩展筛选。"/>}
 {error&&<Alert type="error" showIcon message={error}/>}
 <div className="v3-product-toolbar-row"><div className="catalog-status-tabs" role="tablist" aria-label="商品状态筛选">
  {[['all','全部商品'],['on','启用商品'],['off','未启用商品']].map(([id,label])=><button key={id} type="button" role="tab" aria-selected={statusTab===id} className={statusTab===id?'is-active':''} disabled={busy||legacy} onClick={()=>{const next={...filters,status:id==='on'?'1':id==='off'?'0':''};setDraft(next);apply(next);}}>{label}</button>)}
 </div>
 <div className="catalog-toolbar">
  <Space wrap>
   <Button type="primary" icon={<PlusOutlined/>} onClick={()=>onOpenEditor('new',null,null,page,size)}>新增商品</Button>
   <Button icon={<AuditOutlined/>} aria-label="商品审核" onClick={()=>{location.hash='#/catalog-reviews';}}>商品审核</Button>
   <Button icon={<FileTextOutlined/>} aria-label="商品草稿" onClick={()=>onOpenEditor('drafts',null,null,page,size)}>商品草稿</Button>
  </Space>
 </div>
 </div>
 <Table size="small" scroll={{x:'max-content'}} rowKey="id" columns={columns} dataSource={rows} loading={busy} pagination={false} locale={{emptyText:error?'读取失败':busy?'正在读取':<Empty description="暂无匹配商品"/>}}/>
 <div className="product-list-pagination v3-user-pagination">
   <span data-testid="page-summary" className="product-list-summary">{total===null?(error?'总数未读取':'正在读取总数'):'第 '+page+' 页 · 共 '+total+' 条'}</span>
   <ConfigProvider locale={zhCN}>
   <Pagination
     current={page}
     pageSize={size}
     total={Math.min(total??0,10000*size)}
     disabled={busy||total===null}
     showQuickJumper
      showLessItems
     showSizeChanger
     pageSizeOptions={[10,20,50,100]}
     onChange={(next,nextSize)=>onPage(nextSize===size?next:1,nextSize)}
   />
   </ConfigProvider>

 </div>
 </Card></section>;
}
