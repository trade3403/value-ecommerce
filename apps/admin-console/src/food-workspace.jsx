import {businessDialog} from "./business-dialog.mjs";
import React,{useEffect,useState,useRef} from 'react';
import {Alert,Button,Card,Input,Select,Space,Spin,Switch,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===422?'请核对品牌、分类与价格':e.status===404?'记录不存在':e.status===503?'点餐目录暂不可用':'服务暂不可用，请稍后重试';

function validPrice(value){
 const text=String(value).trim();
 return /^\d+(?:\.\d{1,2})?$/.test(text)
   &&Number.isFinite(Number(text))
   &&Number.isSafeInteger(
      Math.round(Number(text)*100)
   );
}

export function FoodWorkspace({token,onExpired,onDirty}){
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
 const [cfg,setCfg]=useState(null),[brands,setBrands]=useState([]),[menu,setMenu]=useState([]);
 const [error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(true);
 const [enabled,setEnabled]=useState(true),[trade,setTrade]=useState('order');
 const [title,setTitle]=useState(''),[desc,setDesc]=useState(''),[cat,setCat]=useState('burger');
 const [brandPublic,setBrandPublic]=useState(''),[itemTitle,setItemTitle]=useState(''),[price,setPrice]=useState('');
 const dirty=!!cfg&&(enabled!==!!cfg.enabled||trade!==cfg.trade_mode);
 const draftDirty=Boolean(title||desc||itemTitle||price||cat!=='burger');
 useEffect(()=>{
   onDirty?.(dirty||draftDirty||busy);
 },[dirty,draftDirty,busy,onDirty]);
 useEffect(()=>()=>onDirty?.(false),[onDirty]);
 async function load(signal){
  setLoading(true);setError('');
  try{
   const [c,list]=await Promise.all([
    api('admin/food-config',{token,signal}),
    api('admin/food-catalog',{token,signal})
   ]);
   if(signal?.aborted)return;
   setCfg(c);setEnabled(!!c.enabled);setTrade(c.trade_mode||'order');
   setBrands(list.brands||[]);setMenu(list.menu_items||[]);
   if((list.brands||[])[0])setBrandPublic(list.brands[0].public_id);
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
   const d=await api('admin/food-config/save',{token,body:{enabled,trade_mode:trade}});
   setCfg(d);setEnabled(!!d.enabled);setTrade(d.trade_mode);setSaved('已保存大牌点餐配置');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 async function saveBrand(){

if(actionLock.current||busy||loading||!cfg)return;
if(!title.trim()){
    setError('请填写品牌名称');
    return;
}
if(!(await businessDialog.confirm('确认发布该品牌？')))return;
actionLock.current=true;
  
if(v3SubmitLock.current||busy||loading||!cfg)return;

if(!title.trim()){
    setError('请填写品牌名称');
    return;
}
if(!(await businessDialog.confirm('确认发布该品牌？')))return;

v3SubmitLock.current=true;
setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/food-catalog/brand/save',{token,body:{title,description:desc,category_code:cat}});
   setBrands(d.brands||[]);setMenu(d.menu_items||[]);setSaved('已发布品牌 '+title);setTitle('');setDesc('');setCat('burger');setCat('burger');
   if((d.brands||[])[0])setBrandPublic(d.brands[0].public_id);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 async function saveItem(){

if(actionLock.current||busy||loading||!cfg)return;
if(!itemTitle.trim()||!brands.some(
    b=>b.public_id===brandPublic
)){
    setError('请选择真实品牌并填写菜品名称');
    return;
}
if(!validPrice(price)){
    setError('请输入有效的非负价格，最多两位小数');
    return;
}
if(!(await businessDialog.confirm('确认发布该菜品？')))return;
actionLock.current=true;
  
if(v3SubmitLock.current||busy||loading||!cfg)return;

if(!itemTitle.trim()||!brands.some(
    b=>b.public_id===brandPublic
)){
    setError('请选择已登记品牌并填写菜品名称');
    return;
}
if(!v3ValidPrice(price)){
    setError('请输入有效的非负价格，最多两位小数');
    return;
}
if(!(await businessDialog.confirm('确认发布该菜品？')))return;

v3SubmitLock.current=true;
setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/food-catalog/menu/save',{token,body:{brand_public_id:brandPublic,title:itemTitle,price_cents:String(Math.round(Number(price)*100))}});
   setBrands(d.brands||[]);setMenu(d.menu_items||[]);setSaved('已发布菜品 '+itemTitle);setItemTitle('');setPrice('');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{actionLock.current=false;v3SubmitLock.current=false;setBusy(false);}
 }
 return <Space className="v3-local-business" direction="vertical" size={16} style={{width:'100%'}}>
  <Card title="大牌点餐配置">
   <Alert type="info" showIcon style={{marginBottom:12}} message="品牌与菜单由后台发布，消费者可浏览并提交点餐意向。无需等待外部品牌合作接口。"/>
   {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
   {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
   {!cfg?(loading?<Spin/>:<Alert type="warning" message="配置尚未读取，请重新打开工作区重试"/>):<>
    <Space wrap style={{marginBottom:12}}>
     <span>开放大牌点餐</span><Switch disabled={busy||loading||!cfg} checked={enabled} onChange={setEnabled} aria-label="开放大牌点餐"/>
     <span>交易模式</span>
     <Select disabled={busy||loading||!cfg} aria-label="点餐交易模式" style={{width:160}} value={trade} onChange={setTrade}
      options={[{value:'order',label:'可点餐'},{value:'browse_only',label:'仅浏览'}]}/>
    </Space>
    <Button type="primary" aria-label="保存点餐配置" loading={busy} disabled={loading||!cfg} onClick={saveConfig}>保存配置</Button>
   </>}
  </Card>
  <Card title="发布品牌">
   <label htmlFor="food-cat">分类</label>
   <Select disabled={busy||loading||!cfg} id="food-cat" aria-label="品牌分类" style={{width:180,display:'block',margin:'8px 0 12px'}} value={cat} onChange={setCat}
    options={[{value:'burger',label:'汉堡'},{value:'coffee',label:'咖啡'},{value:'salad',label:'轻食'},{value:'noodles',label:'面食'}]}/>
   <label htmlFor="food-title">品牌名称</label>
   <Input disabled={busy||loading||!cfg} id="food-title" aria-label="品牌名称" value={title} onChange={e=>setTitle(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="food-desc">介绍</label>
   <Input disabled={busy||loading||!cfg} id="food-desc" aria-label="品牌介绍" value={desc} onChange={e=>setDesc(e.target.value)} style={{maxWidth:420,display:'block',margin:'8px 0 16px'}}/>
   <Button type="primary" aria-label="发布点餐品牌" loading={busy} disabled={loading||!cfg} onClick={saveBrand}>发布品牌</Button>
  </Card>
  <Card title="发布菜品">
   <label htmlFor="food-brand">所属品牌</label>
   <Select disabled={busy||loading||!cfg} id="food-brand" aria-label="所属品牌" style={{width:280,display:'block',margin:'8px 0 12px'}} value={brandPublic||undefined} onChange={setBrandPublic}
    options={brands.map(b=>({value:b.public_id,label:b.title}))}/>
   <label htmlFor="food-item">菜品名称</label>
   <Input disabled={busy||loading||!cfg} id="food-item" aria-label="菜品名称" value={itemTitle} onChange={e=>setItemTitle(e.target.value)} style={{maxWidth:280,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="food-price">价格（元）</label>
   <Input disabled={busy||loading||!cfg} id="food-price" aria-label="菜品价格" value={price} onChange={e=>setPrice(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 16px'}}/>
   <Button type="primary" aria-label="发布菜品" loading={busy} disabled={loading||!cfg} onClick={saveItem}>发布菜品</Button>
  </Card>
  <Card title="已发布品牌" extra={<Tag>共 {brands.length} 条</Tag>}>
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={loading} pagination={{
          defaultPageSize:10,
          pageSizeOptions:[10,20,50],
          showSizeChanger:true,
          showQuickJumper:true,
          showTotal:n=>'当前已读取 '+n+' 条'
        }} dataSource={brands} locale={{emptyText:'暂无品牌'}} columns={[
    {title:'名称',dataIndex:'title'},{title:'分类',dataIndex:'category_code',render:v=>mappedLabel(v,'其他分类')},{title:'编号',dataIndex:'public_id'},{title:'状态',dataIndex:'state',render:v=>mappedLabel(v,'其他状态')}
   ]}/>
  </Card>
  <Card title="已发布菜品" extra={<Tag>共 {menu.length} 条</Tag>}>
   <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={loading} pagination={{
          defaultPageSize:10,
          pageSizeOptions:[10,20,50],
          showSizeChanger:true,
          showQuickJumper:true,
          showTotal:n=>'当前已读取 '+n+' 条'
        }} dataSource={menu} locale={{emptyText:'暂无菜品'}} columns={[
    {title:'品牌',dataIndex:'brand_title'},{title:'菜品',dataIndex:'title'},{title:'价格分',dataIndex:'price_cents'},{title:'状态',dataIndex:'state',render:v=>mappedLabel(v,'其他状态')}
   ]}/>
  </Card>
 </Space>;
}
