import {businessDialog} from "./business-dialog.mjs";
import React,{useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Input,Select,Space,Spin,Switch,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对分类标识、标题与价格':e.status===404?'记录不存在':e.status===503?'本地生活服务暂不可用':'服务暂不可用，请稍后重试';

function validPrice(value){
 const text=String(value).trim();
 return /^\d+(?:\.\d{1,2})?$/.test(text)
   &&Number.isFinite(Number(text))
   &&Number.isSafeInteger(
      Math.round(Number(text)*100)
   );
}

export function LocalLifeWorkspace({token,onExpired,onDirty}){
const v3SubmitLock=useRef(false);
const v3ValidPrice=function validPrice(value){
    const text=String(value).trim();

    return /^\d+(?:\.\d{1,2})?$/.test(text)
        &&Number.isFinite(Number(text))
        &&Number.isSafeInteger(
            Math.round(Number(text)*100)
        );
};

 const actionLock=useRef(false);
 const [cfg,setCfg]=useState(null),[items,setItems]=useState([]),[categories,setCategories]=useState([]);
 const [error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(true);
 const [enabled,setEnabled]=useState(true),[trade,setTrade]=useState('purchase'),[location,setLocation]=useState('off');
 const [catCode,setCatCode]=useState('food'),[catLabel,setCatLabel]=useState('餐饮美食'),[catIcon,setCatIcon]=useState('cutlery');
 const [title,setTitle]=useState(''),[desc,setDesc]=useState(''),[price,setPrice]=useState(''),[svcCat,setSvcCat]=useState('food'),[svcTrade,setSvcTrade]=useState('');
 const dirty=!!cfg&&(enabled!==!!cfg.enabled||trade!==cfg.trade_mode||location!==cfg.location_mode);
 const draftDirty=Boolean(title||desc||price||svcTrade||catCode!=='food'||catLabel!=='餐饮美食'||catIcon!=='cutlery');
 useEffect(()=>{
   onDirty?.(dirty||draftDirty||busy);
 },[dirty,draftDirty,busy,onDirty]);
 useEffect(()=>()=>onDirty?.(false),[onDirty]);
 async function load(signal){
  setLoading(true);setError('');
  try{
   const [c,list]=await Promise.all([
    api('admin/local-life-config',{token,signal}),
    api('admin/local-life-catalog?page=1&page_size=50',{token,signal})
   ]);
   if(signal?.aborted)return;
   setCfg(c);setEnabled(!!c.enabled);setTrade(c.trade_mode||'purchase');setLocation(c.location_mode||'off');
   setItems(list.items||[]);setCategories(list.categories||[]);
   if((list.categories||[])[0])setSvcCat(list.categories[0].category_code);
  }catch(e){if(!signal?.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}
  finally{if(!signal?.aborted)setLoading(false);}
 }
 useEffect(()=>{const ctrl=new AbortController();load(ctrl.signal);return()=>ctrl.abort();},[token,onExpired]);
 async function saveConfig(){

if(actionLock.current||busy||loading||!cfg)return;
if(!(await businessDialog.confirm('确认保存当前交易配置？')))return;
actionLock.current=true;
  
if(v3SubmitLock.current||busy||loading||!cfg)return;

if(!(await businessDialog.confirm('确认保存当前交易配置？')))return;

v3SubmitLock.current=true;
setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/local-life-config/save',{token,body:{enabled,trade_mode:trade,location_mode:location}});
   setCfg(d);setEnabled(!!d.enabled);setTrade(d.trade_mode);setLocation(d.location_mode);
   setSaved('已保存本地生活交易模式');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 async function saveCategory(){

if(actionLock.current||busy||loading||!cfg)return;
if(!catCode.trim()||!catLabel.trim()){
    setError('请填写分类标识及分类名称');
    return;
}
if(!(await businessDialog.confirm('确认保存该分类？')))return;
actionLock.current=true;
  
if(v3SubmitLock.current||busy||loading||!cfg)return;

if(!catCode.trim()||!catLabel.trim()){
    setError('请填写分类标识及分类名称');
    return;
}
if(!(await businessDialog.confirm('确认保存分类？')))return;

v3SubmitLock.current=true;
setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/local-life-catalog/category/save',{token,body:{category_code:catCode,label:catLabel,icon_code:catIcon,sort_order:1,visibility:true}});
   setItems(d.items||[]);setCategories(d.categories||[]);setSaved('已保存分类 '+catLabel);setCatCode('food');setCatLabel('餐饮美食');setCatIcon('cutlery');
    setCatCode('food');setCatLabel('餐饮美食');setCatIcon('cutlery');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 async function saveService(){

if(actionLock.current||busy||loading||!cfg)return;
if(!title.trim()||!categories.some(
    c=>c.category_code===svcCat
)){
    setError('请填写服务标题并选择真实分类');
    return;
}
if(price!==''&&!validPrice(price)){
    setError('请输入有效的非负价格，最多两位小数');
    return;
}
if(!(await businessDialog.confirm('确认发布该服务？')))return;
actionLock.current=true;
  
if(v3SubmitLock.current||busy||loading||!cfg)return;

if(!title.trim()||!categories.some(
    c=>c.category_code===svcCat
)){
    setError('请选择已登记分类并填写服务标题');
    return;
}
if(price!==''&&!v3ValidPrice(price)){
    setError('请输入有效的非负价格，最多两位小数');
    return;
}
if(!(await businessDialog.confirm('确认发布该服务？')))return;

v3SubmitLock.current=true;
setBusy(true);setError('');setSaved('');
  try{
   const body={category_code:svcCat,title,description:desc,state:'published'};
   if(price!=='')body.price_cents=String(Math.round(Number(price)*100));
   if(svcTrade)body.trade_mode=svcTrade;
   const d=await api('admin/local-life-catalog/service/save',{token,body});
   setItems(d.items||[]);setCategories(d.categories||[]);setSaved('已发布服务 '+title);setTitle('');setDesc('');setPrice('');setSvcTrade('');setSvcTrade('');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 return <Space className="v3-local-business" direction="vertical" size={16} style={{width:'100%'}}>
  <Card title="本地生活配置">
   <Alert type="info" showIcon style={{marginBottom:12}} message="首页已确认本地商家/服务展示。交易模式（仅浏览/购买/预约）后台可配；定位默认关闭，不伪造公里数。"/>
   {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
   {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
   {!cfg?(loading?<Spin/>:<Alert type="warning" message="配置尚未读取，请重新打开工作区重试"/>):<>
    <Space wrap style={{marginBottom:12}}>
     <span>开放本地生活</span><Switch disabled={busy||loading||!cfg} checked={enabled} onChange={setEnabled} aria-label="开放本地生活"/>
     <span>交易模式</span>
     <Select disabled={busy||loading||!cfg} aria-label="交易模式" style={{width:180}} value={trade} onChange={setTrade}
      options={[{value:'browse_only',label:'仅浏览'},{value:'purchase',label:'购买/下单'},{value:'book',label:'预约'}]}/>
     <span>定位</span>
     <Select disabled={busy||loading||!cfg} aria-label="定位策略" style={{width:160}} value={location} onChange={setLocation}
      options={[{value:'off',label:'关闭'},{value:'optional',label:'可选（仍不算假距离）'}]}/>
    </Space>
    <Button type="primary" aria-label="保存本地生活配置" loading={busy} disabled={loading||!cfg} onClick={saveConfig}>保存配置</Button>
   </>}
  </Card>
  <Card title="发布分类">
   <label htmlFor="ll-cat-code">分类标识</label>
   <Input disabled={busy||loading||!cfg} id="ll-cat-code" aria-label="分类标识" value={catCode} onChange={e=>setCatCode(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="ll-cat-label">分类名称</label>
   <Input disabled={busy||loading||!cfg} id="ll-cat-label" aria-label="分类名称" value={catLabel} onChange={e=>setCatLabel(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="ll-cat-icon">图标 code</label>
   <Input disabled={busy||loading||!cfg} id="ll-cat-icon" aria-label="图标 code" value={catIcon} onChange={e=>setCatIcon(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Button aria-label="保存本地生活分类" loading={busy} disabled={loading||!cfg} onClick={saveCategory}>保存分类</Button>
  </Card>
  <Card title="发布服务">
   <label htmlFor="ll-svc-cat">所属分类</label>
   <Select disabled={busy||loading||!cfg} id="ll-svc-cat" aria-label="所属分类" style={{width:240,display:'block',margin:'8px 0 12px'}} value={svcCat} onChange={setSvcCat}
    options={categories.map(c=>({value:c.category_code,label:c.label||c.category_code}))}/>
   <label htmlFor="ll-svc-title">服务标题</label>
   <Input disabled={busy||loading||!cfg} id="ll-svc-title" aria-label="服务标题" value={title} onChange={e=>setTitle(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="ll-svc-desc">说明</label>
   <Input disabled={busy||loading||!cfg} id="ll-svc-desc" aria-label="服务说明" value={desc} onChange={e=>setDesc(e.target.value)} style={{maxWidth:480,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="ll-svc-price">价格（元，可选）</label>
   <Input disabled={busy||loading||!cfg} id="ll-svc-price" aria-label="服务价格" value={price} onChange={e=>setPrice(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="ll-svc-trade">单条交易模式（可空=跟全局）</label>
   <Select disabled={busy||loading||!cfg} id="ll-svc-trade" aria-label="单条交易模式" allowClear style={{width:240,display:'block',margin:'8px 0 16px'}} value={svcTrade||undefined} onChange={v=>setSvcTrade(v||'')}
    options={[{value:'browse_only',label:'仅浏览'},{value:'purchase',label:'购买/下单'},{value:'book',label:'预约'}]}/>
   <Button type="primary" aria-label="发布本地生活服务" loading={busy} disabled={loading||!cfg} onClick={saveService}>发布服务</Button>
  </Card>
  <Card title="已发布服务" extra={<Tag>当前已读取 {items.length} 条</Tag>}>
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={loading} pagination={{
          defaultPageSize:10,
          pageSizeOptions:[10,20,50],
          showSizeChanger:true,
          showQuickJumper:true,
          showTotal:n=>'当前已读取 '+n+' 条'
        }} dataSource={items} locale={{emptyText:'暂无服务，请先发布'}} columns={[
    {title:'标题',dataIndex:'title'},
    {title:'分类',dataIndex:'category_label'},
    {title:'价格分',dataIndex:'price_cents',render:v=>v??'—'},
    {title:'模式',dataIndex:'trade_mode',render:v=>v?mappedLabel(v,'其他模式'):'跟随全局'},
    {title:'状态',dataIndex:'state',render:v=>mappedLabel(v,'其他状态')},
    {title:'编号',dataIndex:'public_id'},
   ]}/>
  </Card>
 </Space>;
}
