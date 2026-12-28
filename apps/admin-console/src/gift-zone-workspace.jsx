import {formatUtcTime} from './datetime.mjs';
import React,{useCallback,useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Form,Input,InputNumber,Select,Space,Table,Tag,Pagination,Empty,Radio,Breadcrumb} from 'antd';
import {PlusOutlined} from '@ant-design/icons';
import {api,ApiError} from './api.mjs';
import {parseGiftsRoute,giftsRoute,giftCatalogRoute} from './gifts-route.mjs';
import {ProductEditor} from './product-editor.jsx';
import './gift-zone-editor-v2.css';

const messageFor=e=>e instanceof ApiError?(e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===404?'记录不存在':e.status===422?'请核对礼包商品、规格数量或配置项':e.status===503?'礼包专区服务暂不可用':'服务暂不可用，请稍后重试'):'服务暂不可用，请稍后重试';

function currentRoute(){
 return parseGiftsRoute(location.hash)||{kind:'home',page:1,size:10};
}

export function GiftZoneWorkspace({token,onExpired,onDirty,onRouteChange,mayLeave,canEditCatalog=false}){
 const [route,setRoute]=useState(()=>currentRoute());
 const go=useCallback(async (next,replace=false)=>{if(!replace&&mayLeave&&!(await mayLeave()))return;history[replace?'replaceState':'pushState'](null,'',next);onRouteChange?.();setRoute(currentRoute());},[onRouteChange,mayLeave]);
 useEffect(()=>{
  if(!parseGiftsRoute(location.hash))go(giftsRoute(),true);
  const sync=()=>setRoute(currentRoute());
  window.addEventListener('ve-gift-route',sync);
  return()=>window.removeEventListener('ve-gift-route',sync);
 },[go]);
 const openGiftCatalog=(mode,id=null,merchant=null,page=route.page,size=route.size,giftId=null)=>{
  if(!canEditCatalog)return;
  return go(giftCatalogRoute(
   mode,id,merchant,page,size,
   giftId||(route.kind==='product'?route.id:null)
  ));
 };
 const backFromCatalog=()=>go(giftsRoute(
  'product',route.giftId||null,route.page,route.size
 ));
 if(route.kind==='catalog'){
  if(!canEditCatalog)return <Card title="礼包商品资料">
   <Alert type="error" showIcon message="没有商品编辑权限"/>
   <Button onClick={backFromCatalog}>返回礼包专区</Button>
  </Card>;
  return <ProductEditor
   key={'gift-catalog:'+route.product.mode+':'+(route.product.id||'')}
   route={route.product}
   token={token}
   onExpired={onExpired}
   onDirty={onDirty}
   giftContext={true}
   giftDirect={!route.giftId&&route.mode!=='edit'}
   onGiftCreated={id=>go(
    giftsRoute('product',id,route.page,route.size),true
   )}
   onBack={backFromCatalog}
   onSaved={(id,merchant,revision)=>{
    onDirty?.(false);
    go(giftCatalogRoute(
     'draft',id,merchant,
     route.page,route.size,route.giftId
    ),true);
   }}
  />;
 }
 if(route.kind==='invalid')return <Card title="礼包专区"><Alert type="error" showIcon message="礼包地址无效"/><Button aria-label="返回礼包专区" onClick={()=>go(giftsRoute())}>返回礼包专区</Button></Card>;
 if(route.kind==='reward')return <RewardConfig token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(giftsRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='member')return <MemberConfig token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(giftsRoute('home',null,route.page,route.size))}/>;
 if(route.kind==='identity')return <IdentityReview token={token} onExpired={onExpired} page={route.page} size={route.size} onPage={(page,size)=>go(giftsRoute('identity',null,page,size),true)} onBack={()=>go(giftsRoute())}/>;
 if(route.kind==='product'&&!route.id&&canEditCatalog)
  return <ProductEditor
   key="direct-gift-new"
   route={{mode:'new'}}
   token={token}
   onExpired={onExpired}
   onDirty={onDirty}
   giftContext
   giftDirect
   onBack={()=>go(giftsRoute('home',null,route.page,route.size))}
   onSaved={(id,merchant)=>openGiftCatalog(
    'draft',id,merchant,route.page,route.size,null
   )}
   onGiftCreated={id=>go(
    giftsRoute('product',id,route.page,route.size),true
   )}
  />;
 if(route.kind==='product')return <GiftProductEditor key={route.id||'new'} id={route.id} page={route.page} size={route.size} token={token} onExpired={onExpired} onDirty={onDirty} onOpenProductEditor={openGiftCatalog} onBack={()=>go(giftsRoute('home',null,route.page,route.size))} onSaved={id=>go(giftsRoute('product',id,route.page,route.size),true)}/>;
 return <GiftProductList route={route} token={token} onExpired={onExpired} onOpen={id=>go(giftsRoute('product',id,route.page,route.size))} onNew={()=>go(giftsRoute('product',null,route.page,route.size))} onReward={()=>go(giftsRoute('reward'))} onMember={()=>go(giftsRoute('member'))} onIdentity={()=>go(giftsRoute('identity'))} onPage={(page,size)=>go(giftsRoute('home',null,page,size),true)} onOpenProductEditor={openGiftCatalog}/>;
}

function GiftProductList({route,token,onExpired,onOpen,onNew,onReward,onMember,onIdentity,onPage,onOpenProductEditor}){
 const [rows,setRows]=useState([]),[total,setTotal]=useState(0),[busy,setBusy]=useState(true),[error,setError]=useState(''),[keyword,setKeyword]=useState(''),[listed,setListed]=useState(''),[applied,setApplied]=useState({keyword:'',listed:''}),[refresh,setRefresh]=useState(0);
 const page=route.page||1,size=route.size||10;
 const pageHandler=useRef(onPage);pageHandler.current=onPage;
 const pageRef=useRef(onPage);pageRef.current=onPage;
 const search=()=>{setApplied({keyword:keyword.trim(),listed});onPage(1,size);};
 useEffect(()=>{
  const ctrl=new AbortController();setBusy(true);setError('');
  const q=new URLSearchParams({page:String(page),page_size:String(size)});
  if(applied.keyword)q.set('keyword',applied.keyword);
  if(applied.listed==='0'||applied.listed==='1')q.set('listed',applied.listed);
  api('admin/gift-zone/products?'+q.toString(),{token,signal:ctrl.signal}).then(data=>{
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(data?.items)||!Number.isSafeInteger(data.total))throw Error('INVALID_LIST');
   setRows(data.items);setTotal(data.total);
   const last=Math.max(1,Math.ceil(data.total/size));if(page>last)pageRef.current(last,size);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403){onExpired();return;}setError(messageFor(e));}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[page,size,token,onExpired,applied,refresh]);
 const apply=()=>{setApplied({keyword:keyword.trim(),listed});onPage(1,size);};
 const columns=[
  {title:'礼包名称',dataIndex:'name',render:(v,r)=><Button type="link" onClick={()=>onOpen(r.id)}>{v||r.id}</Button>},
  {title:'商品编号',dataIndex:'id'},
  {title:'所属商家',dataIndex:'merchant_name'},
  {title:'售价',dataIndex:'min_price',render:v=>v?('¥'+v):'—'},
  {title:'礼包内容',dataIndex:'pack_item_count',render:v=>v?v+' 项':'未配置'},
  {title:'礼包状态',dataIndex:'listed',render:v=><Tag color={String(v)==='1'?'green':'default'}>{String(v)==='1'?'已上架':'未上架'}</Tag>},
  {title:'商品状态',dataIndex:'status',render:(v,r)=><Tag>{Number(v)===1&&r.review_status==='approved'?'商城可售':'待上架或未过审'}</Tag>},
  {title:'更新时间',dataIndex:'updated_at',render:v=>formatUtcTime(v)||'—'},
  {title:'操作',key:'actions',render:(_,r)=><Space>
    <Button type="link" onClick={()=>onOpen(r.id)}>编辑</Button>
    
  </Space>}
 ];
 return <section className="catalog-workspace" data-testid="admin-gift-zone">
  <div className="head"><div><h1>礼包专区</h1></div>
   <Space wrap>
    
    
    
    
    <Button type="primary" icon={<PlusOutlined/>} onClick={onNew}>新增礼包</Button>
   </Space>
  </div>
  <Card>
   <Space wrap style={{marginBottom:12}}>
    <Input aria-label="搜索礼包商品" placeholder="请输入礼包名称" value={keyword} onChange={e=>setKeyword(e.target.value)} onPressEnter={search} allowClear/>
    <Select aria-label="筛选上架状态" value={listed} onChange={setListed} style={{width:140}} options={[{value:'',label:'全部状态'},{value:'1',label:'已上架'},{value:'0',label:'未上架'}]}/>
    <Button type="primary" onClick={search}>查询</Button>
    <Button onClick={()=>{setKeyword('');setListed('');setApplied({keyword:'',listed:''});setRefresh(n=>n+1);onPage(1,size);}}>重置</Button>
   </Space>
   {error&&<Alert type="error" showIcon message={error} action={<Button size="small" onClick={()=>setRefresh(n=>n+1)}>重试</Button>}/>}
   <Table scroll={{x:1050}} rowKey="id" loading={busy} dataSource={error?[]:rows} columns={columns} pagination={false} locale={{emptyText:busy?'正在读取…':'暂无礼包商品'}}/>
   <Pagination locale={{items_per_page:"条/页",jump_to:"跳至",page:"页",prev_page:"上一页",next_page:"下一页"}} style={{marginTop:16,textAlign:'right'}} current={page} pageSize={size} total={total} showTotal={n=>`共 ${n} 条`} showSizeChanger pageSizeOptions={[10,20,50,100]} onChange={onPage}/>
  </Card>
 </section>;
}

function CatalogPicker({kind,token,onExpired,disabled,onPick,selected}){
 const [keyword,setKeyword]=useState(''),[query,setQuery]=useState({keyword:'',page:1}),[rows,setRows]=useState([]),[total,setTotal]=useState(0),[busy,setBusy]=useState(true),[error,setError]=useState('');
 useEffect(()=>{
  const ctrl=new AbortController();setBusy(true);setError('');setRows([]);
  const params=new URLSearchParams({kind,page:String(query.page),page_size:'10',keyword:query.keyword});
  api('admin/gift-zone/catalog?'+params,{token,signal:ctrl.signal}).then(data=>{
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(data?.items)||!Number.isSafeInteger(data.total)||data.total<0)throw Error('INVALID_LIST');
   setRows(data.items);setTotal(data.total);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401){onExpired();return;}setError(messageFor(e));setTotal(0);}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[kind,token,onExpired,query]);
 const search=()=>setQuery({keyword:keyword.trim(),page:1});
 const columns=kind==='sku'?[{title:'商品名称',dataIndex:'product_name'},{title:'规格',dataIndex:'spec_label'},{title:'编码',dataIndex:'sku_code'},{title:'售价',dataIndex:'price',render:v=>v==null?'—':'¥'+v}]:[{title:'商品名称',dataIndex:'name'},{title:'商品编号',dataIndex:'id'},{title:'所属商家',dataIndex:'merchant_name'},{title:'商品状态',render:(_,r)=><Tag>{Number(r.status)===1&&r.review_status==='approved'?'商城可售':'待上架或未过审'}</Tag>}];
 columns.push({title:'操作',width:110,render:(_,r)=><Button type="link" disabled={disabled||busy||selected.includes(String(r.id))} onClick={()=>onPick(r)}>{selected.includes(String(r.id))?'已选择':kind==='sku'?'加入礼包':'选择商品'}</Button>});
 return <div className="gz-admin-picker">
  <Space wrap><Input aria-label={kind==='sku'?'搜索商品规格':'搜索商城商品'} placeholder={kind==='sku'?'商品名称 / 规格 / 编码':'输入商品名称'} value={keyword} onChange={e=>setKeyword(e.target.value)} onPressEnter={search} allowClear disabled={disabled}/><Button onClick={search} disabled={disabled}>搜索</Button></Space>
  {error&&<Alert type="error" showIcon message={error} action={<Button onClick={()=>setQuery(q=>({...q}))}>重试</Button>}/>}
  <Table size="small" rowKey="id" scroll={{x:620}} loading={busy} pagination={false} dataSource={rows} columns={columns} locale={{emptyText:'暂无匹配商品'}}/>
  <Pagination locale={{items_per_page:"条/页",jump_to:"跳至",page:"页",prev_page:"上一页",next_page:"下一页"}} current={query.page} pageSize={10} total={total} showSizeChanger={false} disabled={busy||disabled} onChange={page=>setQuery(q=>({...q,page}))}/>
 </div>;
}

function GiftCatalogPicker({kind,token,onExpired,onPick,selected,disabled}){
 const [keyword,setKeyword]=useState(''),[query,setQuery]=useState(''),[page,setPage]=useState(1),[rows,setRows]=useState([]),[total,setTotal]=useState(0),[busy,setBusy]=useState(true),[error,setError]=useState(''),[retry,setRetry]=useState(0);
 const sku=kind==='sku';
 useEffect(()=>{
  const ctrl=new AbortController();setBusy(true);setError('');setRows([]);
  const params=new URLSearchParams({page:String(page),page_size:'20',keyword:query});if(sku)params.set('kind','sku');
  api('admin/gift-zone/catalog?'+params,{token,signal:ctrl.signal}).then(data=>{
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(data?.items)||!Number.isSafeInteger(data.total)||data.total<0)throw Error('INVALID_LIST');
   setRows(data.items);setTotal(data.total);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(messageFor(e));}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[sku,page,query,retry,token,onExpired]);
 const search=()=>{setPage(1);setQuery(keyword.trim());setRetry(n=>n+1);};
 const columns=sku?[{title:'商品',dataIndex:'product_name'},{title:'规格',dataIndex:'spec_label'},{title:'编码',dataIndex:'sku_code'},{title:'售价',dataIndex:'price'}]:[{title:'商品名称',dataIndex:'name'},{title:'商品编号',dataIndex:'id'},{title:'所属商家',dataIndex:'merchant_name'}];
 columns.push({title:'操作',key:'pick',render:(_,row)=><Button disabled={disabled||selected.includes(String(row.id))} type="link" onClick={()=>onPick(row)}>{selected.includes(String(row.id))?'已选择':sku?'加入礼包':'选择商品'}</Button>});
 return <div className="gz-admin-picker">
  <Space wrap><Input aria-label={sku?'搜索规格':'搜索商城商品'} placeholder={sku?'商品名、规格或编码':'商品名称'} allowClear value={keyword} onChange={e=>setKeyword(e.target.value)} onPressEnter={search}/><Button onClick={search}>搜索</Button></Space>
  {error&&<Alert type="error" showIcon message={error} action={<Button onClick={()=>setRetry(n=>n+1)}>重试</Button>}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} pagination={false} dataSource={rows} columns={columns}/>
  <Pagination locale={{items_per_page:"条/页",jump_to:"跳至",page:"页",prev_page:"上一页",next_page:"下一页"}} current={page} pageSize={20} total={total} showSizeChanger={false} onChange={setPage} showTotal={n=>`共 ${n} 条`}/>
 </div>;
}

function GiftProductEditor({id,page,size,token,onExpired,onDirty,onBack,onSaved,onOpenProductEditor}){
 const [detail,setDetail]=useState(null),[busy,setBusy]=useState(Boolean(id)),[error,setError]=useState(''),[saving,setSaving]=useState(false),[retry,setRetry]=useState(0);
 const [productId,setProductId]=useState(id||''),[listed,setListed]=useState(0),[sortOrder,setSortOrder]=useState(0),[items,setItems]=useState([]);
 const lock=useRef(false);
 const mark=()=>onDirty?.(true);
 useEffect(()=>()=>onDirty?.(false),[onDirty]);
 useEffect(()=>{
  if(!id)return;
  const ctrl=new AbortController();setBusy(true);setError('');setDetail(null);
  api('admin/gift-zone/products/detail?product_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(data=>{
   if(ctrl.signal.aborted)return;
   if(String(data?.id)!==String(id)||!Array.isArray(data.items))throw Error('INVALID_DETAIL');
   setDetail(data);setProductId(String(data.id));setListed(Number(data.listed)===1?1:0);setSortOrder(Number(data.sort_order)||0);
   setItems(data.items.map(row=>({...row,sku_id:String(row.sku_id),quantity:Number(row.quantity)})));
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(messageFor(e));}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[id,token,onExpired,retry]);
 const choose=row=>{if(lock.current)return;setProductId(String(row.id));setDetail(row);mark();};
 const addSku=row=>{if(lock.current||items.length>=50)return;setItems(list=>list.some(item=>item.sku_id===String(row.id))?list:[...list,{sku_id:String(row.id),quantity:1,product_name:row.product_name,spec_label:row.spec_label,sku_code:row.sku_code}]);mark();};
 const ready=Boolean(detail)&&!busy;
 const save=async(targetListed=listed)=>{
  if(targetListed!==0&&targetListed!==1)return;
  if(targetListed===1&&(
   String(detail?.status)!=='1'||
   detail?.review_status!=='approved'
  )){
   setError('请先完成商品审核并确保商品处于可售状态');
   return;
  }
  if(lock.current||!ready)return;
  if(!/^[1-9][0-9]{0,19}$/.test(productId)||!Number.isInteger(sortOrder)||sortOrder<0||sortOrder>100000||items.length>50||items.some(i=>!Number.isInteger(i.quantity)||i.quantity<1||i.quantity>99999)){setError('请核对商品、排序及礼包数量');return;}
  lock.current=true;setSaving(true);setError('');
  try{
   const saved=await api('admin/gift-zone/products/save',{token,body:{product_id:productId,listed:targetListed,sort_order:sortOrder,items:items.map(i=>({sku_id:i.sku_id,quantity:i.quantity}))}});
   if(String(saved?.id)!==productId)throw Error('INVALID_SAVE');
   setListed(Number(saved.listed)===1?1:0);
   onDirty?.(false);
   onSaved(String(saved.id));
   setRetry(n=>n+1);
  }catch(e){if(e.status===401)onExpired();else setError(messageFor(e));}
  finally{lock.current=false;setSaving(false);}
 };
 return <section className="catalog-workspace gz-admin-editor" aria-busy={busy||saving}>
  <div className="head"><div><h1>{id?'编辑礼包':'新增礼包'}</h1></div><Button disabled={saving} onClick={onBack}>返回列表</Button></div>
  <div className="gz-admin-steps"><span>01　礼包商品</span><span>02　基础资料与详情</span><span>03　礼包配置</span></div>
  {error&&<Alert type="error" showIcon message={error} action={id&&!detail&&!busy?<Button onClick={()=>setRetry(n=>n+1)}>重新读取</Button>:null}/>}
  <Card title="01　礼包商品" loading={busy}>
   {!id&&<><Button disabled={saving} onClick={()=>onOpenProductEditor?.('new')}>新建商城商品</Button><div style={{margin:"16px 0 8px",fontWeight:500}}>选择已有商品</div><GiftCatalogPicker kind="product" token={token} onExpired={onExpired} onPick={choose} selected={[productId]} disabled={saving}/></>}
   {detail&&<div className="gz-admin-selected"><div><Tag color={listed===1?'green':'default'}>
     {listed===1?'已上架':'未上架'}
    </Tag><h2>{detail.name}</h2><div>商品编号：{productId}　所属商家：{detail.merchant_name||'—'}</div></div></div>}
  </Card>
  <Card title="02　基础资料与详情">
   <div className="gz-admin-media"><div><strong>封面、轮播图、富文本、规格与库存</strong></div><Button type="primary" disabled={!ready||saving||!detail?.merchant_public_id} onClick={()=>onOpenProductEditor?.('edit',productId,detail.merchant_public_id,page,size)}>编辑商品资料</Button></div>
   <div className="gz-admin-help"></div>
  </Card>
  <Card title="03　礼包组成（选填）">
   <div className="gz-admin-help">已选 {items.length} 项</div>
   <Table scroll={{x:'max-content'}} rowKey="sku_id" pagination={false} dataSource={items} locale={{emptyText:'暂无组合商品'}} columns={[
    {title:'商品',dataIndex:'product_name'},{title:'规格',dataIndex:'spec_label'},{title:'规格编号',dataIndex:'sku_id'},
    {title:'数量',dataIndex:'quantity',render:(v,r)=><InputNumber aria-label={'数量 '+r.sku_id} disabled={!ready||saving} min={1} max={99999} precision={0} value={v} onChange={n=>{setItems(list=>list.map(i=>i.sku_id===r.sku_id?{...i,quantity:n}:i));mark();}}/>},
    {title:'操作',render:(_,r)=><Button disabled={!ready||saving} type="link" danger onClick={()=>{setItems(list=>list.filter(i=>i.sku_id!==r.sku_id));mark();}}>移除</Button>}
   ]}/>
   <GiftCatalogPicker kind="sku" token={token} onExpired={onExpired} onPick={addSku} selected={items.map(i=>i.sku_id)} disabled={!ready||saving||items.length>=50}/>
   <Form layout="vertical"><Space wrap align="start"><Form.Item label="展示排序（越小越靠前）"><InputNumber disabled={!ready||saving} min={0} max={100000} precision={0} value={sortOrder} onChange={v=>{setSortOrder(v);mark();}}/></Form.Item></Space></Form>
  </Card>
  
<div className="gz-admin-save">
 <Space wrap>
  <Tag color={listed===1?'green':'default'}>
   {listed===1?'已上架':'未上架'}
  </Tag>
 </Space>
 <Space wrap>
  <Button disabled={saving} onClick={onBack}>
   取消
  </Button>
  <Button
   disabled={!ready||saving}
   onClick={()=>save(listed)}
  >
   保存礼包
  </Button>
  {listed===1?
   <Button
    danger
    disabled={!ready||saving}
    onClick={()=>save(0)}
   >
    下架
   </Button>:
   <Button
    type="primary"
    disabled={!ready||saving}
    loading={saving}
    onClick={()=>save(1)}
   >
    保存并上架
   </Button>
  }
 </Space>
</div>
 </section>;
}


function RewardConfig({token,onExpired,onBack}){
 const [cfg,setCfg]=useState(null);
 const [error,setError]=useState('');

 useEffect(()=>{
  const ctrl=new AbortController();
  api('admin/gift-zone/reward',{
   token,signal:ctrl.signal
  }).then(setCfg).catch(e=>{
   if(ctrl.signal.aborted)return;
   if(e.status===401||e.status===403)onExpired();
   else setError(messageFor(e));
  });
  return()=>ctrl.abort();
 },[token,onExpired]);

 return <section>
  <div className="head">
   <div>
    <h1>礼包消费值结算规则</h1>
    
   </div>
   
  </div>

  {error&&<Alert type="error" showIcon message={error}/>}

  {!cfg&&!error&&<Card loading/>}

  {cfg&&<>
   

   <Card title="消费值结算标准">
    <Form layout="vertical">
     <Form.Item label="商家让利上限">
      <strong>{cfg.max_concession_bps/100}%</strong>
     </Form.Item>
     <Form.Item label="用户消费值">
      让利金额 × {cfg.consumer_multiplier}
     </Form.Item>
     <Form.Item label="商家消费值">
      让利金额 × {cfg.merchant_multiplier}
     </Form.Item>
     <Form.Item label="让利消费券销毁比例">
      {cfg.voucher_burn_bps/100}%
     </Form.Item>
     <Form.Item label="礼包独立奖励">
      <Tag>不单独叠加</Tag>
     </Form.Item>
    </Form>
   </Card>

   <Card title="消费值计算示例"
     style={{marginTop:16}}>
    <Table
     pagination={false}
     rowKey="rate"
     dataSource={[10,20,30,50].map(rate=>({
      rate,
      price:1000,
      concession:rate*10,
      consumer:rate*100,
      merchant:rate*20
     }))}
     columns={[
      {title:'商品金额（元）',dataIndex:'price'},
      {title:'让利比例',dataIndex:'rate',
       render:v=>`${v}%`},
      {title:'让利金额（元）',dataIndex:'concession'},
      {title:'用户消费值',dataIndex:'consumer'},
      {title:'商家消费值',dataIndex:'merchant'}
     ]}
    />
    <p style={{marginTop:12,color:'#595959'}}>
     消费值根据订单实际让利金额计算。
    </p>
   </Card>

   
  </>}
 </section>;
}

function MemberConfig({token,onExpired,onDirty,onBack}){
 const [cfg,setCfg]=useState(null),[error,setError]=useState(''),[saving,setSaving]=useState(false),[kind,setKind]=useState('contribution'),[units,setUnits]=useState(''),[qualify,setQualify]=useState('pending'),[refund,setRefund]=useState('pending');
 useEffect(()=>{
  const ctrl=new AbortController();
  api('admin/member-gift/config',{token,signal:ctrl.signal}).then(data=>{
   setCfg(data);setKind(data.reward_kind||'contribution');setUnits(data.reward_units==null?'':String(data.reward_units));setQualify(data.qualify_on||'pending');setRefund(data.refund_policy||'pending');
  }).catch(e=>{if(e.status===401||e.status===403)onExpired();else setError(messageFor(e));});
  return()=>ctrl.abort();
 },[token,onExpired]);
 const save=async()=>{
  setSaving(true);setError('');
  try{
   const data=await api('admin/member-gift/config/save',{token,body:{reward_kind:kind,reward_units:units.trim()===''?null:Number(units),qualify_on:qualify,refund_policy:refund}});
   setCfg(data);onDirty?.(false);
  }catch(e){if(e.status===401||e.status===403)onExpired();else setError(messageFor(e));}
  finally{setSaving(false);}
 };
 return <section>
  <div className="head"><div><h1>普通会员大礼包配置</h1><p>领取条件：完成消费、实名认证及邀请3人消费。</p></div><Space><Button type="primary" loading={saving} onClick={save}>保存配置</Button></Space></div>
  {error&&<Alert type="error" showIcon message={error}/>}
  <Card>
   <Form layout="vertical">
    <Form.Item label="奖励类型"><Select value={kind} onChange={v=>{setKind(v);onDirty?.(true);}} options={[{value:'contribution',label:'消费值'},{value:'voucher',label:'消费券'}]}/></Form.Item>
    <Form.Item label="奖励数量"><Input value={units} onChange={e=>{setUnits(e.target.value);onDirty?.(true);}}/></Form.Item>
    <Form.Item label="达标时点"><Select value={qualify} onChange={v=>{setQualify(v);onDirty?.(true);}} options={[{value:'pending',label:'未设置'},{value:'paid',label:'支付成功'},{value:'received',label:'收货完成'}]}/></Form.Item>
    <Form.Item label="退款后处理"><Select value={refund} onChange={v=>{setRefund(v);onDirty?.(true);}} options={[{value:'pending',label:'未设置'},{value:'revoke',label:'撤销资格'},{value:'keep',label:'保留资格'}]}/></Form.Item>
    <Form.Item label="发放开关"><Tag>未启用</Tag></Form.Item>
   </Form>
  </Card>
 </section>;
}

function IdentityReview({token,onExpired,page,size,onPage,onBack}){
 const [rows,setRows]=useState([]),[total,setTotal]=useState(0),[busy,setBusy]=useState(true),[error,setError]=useState(''),[userId,setUserId]=useState(''),[status,setStatus]=useState('verified'),[note,setNote]=useState('');
 const load=useCallback(()=>{
  const ctrl=new AbortController();setBusy(true);setError('');
  api('admin/identity-verifications?page='+page+'&page_size='+size,{token,signal:ctrl.signal}).then(data=>{
   setRows(Array.isArray(data?.items)?data.items:[]);setTotal(data.total||0);
  }).catch(e=>{if(e.status===401||e.status===403)onExpired();else setError(messageFor(e));}).finally(()=>setBusy(false));
  return()=>ctrl.abort();
 },[page,size,token,onExpired]);
 useEffect(()=>load(),[load]);
 const review=async()=>{
  try{
   await api('admin/identity-verifications/review',{token,body:{user_id:Number(userId),status,review_note:note||null}});
   setUserId('');setNote('');load();
  }catch(e){if(e.status===401||e.status===403)onExpired();else setError(messageFor(e));}
 };
 return <section>
  <div className="head"><div><h1>实名认证审核记录</h1><p>采集通道关闭，不收集身份证号。可登记隔离测试账号的核验状态。</p></div></div>
  {error&&<Alert type="error" showIcon message={error}/>}
  <Card title="登记审核结果" style={{marginBottom:16}}>
   <Space wrap>
    <Input aria-label="用户编号" placeholder="用户编号" value={userId} onChange={e=>setUserId(e.target.value.trim())}/>
    <Select value={status} onChange={setStatus} options={[{value:'verified',label:'已通过'},{value:'rejected',label:'未通过'},{value:'pending',label:'待审核'}]}/>
    <Input aria-label="审核说明" placeholder="说明" value={note} onChange={e=>setNote(e.target.value)}/>
    <Button type="primary" onClick={review}>保存审核</Button>
   </Space>
  </Card>
  <Table rowKey="user_id" loading={busy} dataSource={rows} pagination={false} locale={{emptyText:'暂无审核记录'}} columns={[
   {title:'用户',dataIndex:'user_id'},{title:'昵称',dataIndex:'nickname'},{title:'状态',dataIndex:'status'},
   {title:'审核时间',dataIndex:'reviewed_at',render:v=>formatUtcTime(v)||'—'},{title:'说明',dataIndex:'review_note'}
  ]}/>
  <Pagination locale={{items_per_page:"条/页",jump_to:"跳至",page:"页",prev_page:"上一页",next_page:"下一页"}} style={{marginTop:16,textAlign:'right'}} current={page} pageSize={size} total={total} onChange={onPage}/>
 </section>;
}
