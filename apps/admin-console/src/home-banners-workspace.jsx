import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Input,InputNumber,Modal,Space,Spin,Switch,Table,Tag,Upload} from 'antd';
import {PlusOutlined} from '@ant-design/icons';
import {api,ApiError} from './api.mjs';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import {homeBannerRoute,parseHomeBannerRoute} from './home-banners-route.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有首页轮播权限':e.status===404?'轮播图不存在':e.status===409?(e.message==='HOME_BANNER_LIMIT'?'首页轮播最多 12 张':e.message==='MEDIA_QUOTA_EXCEEDED'?'轮播图片数量已达上限':'保存冲突，请刷新后重试'):e.status===422?'请填写标题、排序并上传轮播图片':e.status===503?'首页轮播暂不可用':'服务暂不可用，请稍后重试';
const imageError=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有首页轮播权限':e.status===404?'轮播图片不存在':e.status===409?'轮播图片数量已达上限':e.status===422?'请上传 2MB 以内的 JPG、PNG 或 WebP 图片':e.status===503?'图片服务暂不可用':'上传失败，请重试';
const uploadedKey=key=>typeof key==='string'&&/^catalog-images\/[0-9a-f]{32}\.(?:jpg|png)$/.test(key);
const imageMime=file=>{
 if(['image/jpeg','image/png','image/webp'].includes(file?.type))return file.type;
 const name=String(file?.name||'').toLowerCase();
 if(name.endsWith('.png'))return 'image/png';
 if(name.endsWith('.webp'))return 'image/webp';
 if(name.endsWith('.jpg')||name.endsWith('.jpeg'))return 'image/jpeg';
 return '';
};

function useDirtyGuard(dirty,onDirty){
 useEffect(()=>{onDirty?.(dirty);const unload=e=>{if(dirty){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);return()=>{window.removeEventListener('beforeunload',unload);onDirty?.(false);};},[dirty,onDirty]);
}

async function readImage({token,id,objectKey,signal}){
 const params=new URLSearchParams();
 if(id)params.set('id',id);
 else if(objectKey)params.set('object_key',objectKey);
 const response=await fetch('/api/v1/admin/home-banners/images/content?'+params,{headers:{Authorization:'Bearer '+token,Accept:'image/png, image/jpeg'},credentials:'same-origin',cache:'no-store',signal});
 if(!response.ok)throw new ApiError(response.status,'IMAGE_REQUEST_FAILED');
 const mime=response.headers.get('Content-Type');
 if(!['image/png','image/jpeg'].includes(mime))throw Error('INVALID_IMAGE_RESPONSE');
 const blob=await response.blob();
 if(!blob.size||blob.size>2097152)throw Error('INVALID_IMAGE_RESPONSE');
 return blob;
}

function BannerThumb({token,id,hasImage,title,onExpired}){
 const [url,setUrl]=useState(''),[failed,setFailed]=useState(false);
 useEffect(()=>{
  if(!hasImage){setUrl('');setFailed(false);return;}
  const ctrl=new AbortController();let local='';setUrl('');setFailed(false);
  readImage({token,id,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;setFailed(true);if(e.status===401||e.status===403)onExpired();});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[token,id,hasImage,onExpired]);
 if(!hasImage)return <span>无图</span>;
 if(failed)return <span>图片读取失败</span>;
 if(!url)return <Spin size="small"/>;
 return <img src={url} alt={title||'轮播图'} style={{width:132,height:56,objectFit:'cover',borderRadius:6,background:'#f5f5f5'}}/>;
}

export function HomeBannersWorkspace({token,onExpired,onDirty}){
 const [route,setRoute]=useState(()=>parseHomeBannerRoute(location.hash)||{kind:'list',page:1,size:10});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseHomeBannerRoute(location.hash)||{kind:'list',page:1,size:10});},[]);
 useEffect(()=>{
  if(!parseHomeBannerRoute(location.hash))go(homeBannerRoute(),true);
  const sync=()=>setRoute(parseHomeBannerRoute(location.hash)||{kind:'list',page:1,size:10});
  window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);
  return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};
 },[go]);
 if(route.kind==='invalid')return <Card title="首页轮播"><Alert type="error" showIcon message="轮播地址无效"/><Button aria-label="返回轮播列表" onClick={()=>go(homeBannerRoute('list',null,route.page,route.size))}>返回轮播列表</Button></Card>;
 if(route.kind==='new'||route.kind==='edit')return <HomeBannerEditor route={route} token={token} onExpired={onExpired} onDirty={onDirty}
    onCreated={id=>go(homeBannerRoute(
        'edit',id,route.page,route.size
    ),true)}
    onBack={()=>go(homeBannerRoute('list',null,route.page,route.size))}/>;
 return <HomeBannerList route={route} token={token} onExpired={onExpired} onOpen={(kind,id)=>go(homeBannerRoute(kind,id,route.page,route.size))} onPage={(page,size)=>go(homeBannerRoute('list',null,page,size),true)}/>;
}

function HomeBannerList({route,token,onExpired,onOpen,onPage}){
 const [items,setItems]=useState([]),[total,setTotal]=useState(0),[loading,setLoading]=useState(true),[error,setError]=useState(''),[refresh,setRefresh]=useState(0);
 useEffect(()=>{
  const ctrl=new AbortController();setLoading(true);setError('');
  api('admin/home-banners?page='+route.page+'&size='+route.size,{token,signal:ctrl.signal}).then(d=>{
   if(ctrl.signal.aborted)return;
   setItems(d.items||[]);setTotal(Number(d.total)||0);
  }).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[token,route.page,route.size,refresh,onExpired]);
 function confirmDelete(row){
  Modal.confirm({
   title:'删除这张首页轮播？',
   content:'删除后消费者首页不再展示「'+row.title+'」。',
   okText:'删除',okType:'danger',cancelText:'取消',
   onOk:async()=>{
    try{await api('admin/home-banners/delete',{token,body:{id:row.id}});setRefresh(x=>x+1);}
    catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();throw e;}
   }
  });
 }
 return <Card className="v3-banner-list" title="首页轮播" extra={<Space><Button aria-label="刷新轮播列表" disabled={loading} onClick={()=>setRefresh(x=>x+1)}>刷新</Button><Button type="primary" aria-label="新增首页轮播" onClick={()=>onOpen('new')}>新增轮播</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="这里设置消费者首页顶部轮播。已发布且排序靠前的会先显示。建议上传接近 7:2 的横图。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {loading?<Spin/>:<Table size="small" scroll={{x:'max-content'}} rowKey="id" dataSource={items} locale={{emptyText:'暂无首页轮播'}} pagination={{current:route.page,pageSize:route.size,total:error?0:total,
    showSizeChanger:true,
    showQuickJumper:true,
    showLessItems:true,
    showTotal:n=>'共 '+n+' 张轮播',
    pageSizeOptions:['10','20','50','100'],
    onChange:(page,size)=>onPage(
      size===route.size?page:1,size
    )}} columns={[
   {title:'图片',dataIndex:'id',render:(_,r)=><BannerThumb token={token} id={r.id} hasImage={!!r.has_image} title={r.title} onExpired={onExpired}/>},
   {title:'标题',dataIndex:'title'},
   {title:'排序',dataIndex:'sort_order'},
   {title:'状态',dataIndex:'published',render:v=>v?<Tag color="green">已发布</Tag>:<Tag>未发布</Tag>},
   {title:'更新时间',dataIndex:'updated_at',render:formatUtcTime},
   {title:'操作',key:'ops',render:(_,r)=><Space>
    <Button type="link" aria-label={'编辑轮播 '+r.title} onClick={()=>onOpen('edit',r.id)}>编辑</Button>
    <Button type="link" danger aria-label={'删除轮播 '+r.title} onClick={()=>confirmDelete(r)}>删除</Button>
   </Space>}
  ]}/>}
 </Card>;
}

function HomeBannerEditor({route,token,onExpired,onDirty,onBack,onCreated}){
 const creating=route.kind==='new';
 const [data,setData]=useState(creating?{title:'',image_key:'',sort_order:10,published:true}:null);
 const [title,setTitle]=useState(''),[imageKey,setImageKey]=useState(''),[sortOrder,setSortOrder]=useState(10),[published,setPublished]=useState(true);
 const [preview,setPreview]=useState(''),[error,setError]=useState(''),[uploadError,setUploadError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[uploading,setUploading]=useState(false),[loading,setLoading]=useState(!creating);
 const uploadCtrl=useRef(null);
 const saveLock=useRef(false);
 const [libraryOpen,setLibraryOpen]=useState(false);
 const dirty=creating?(title!==''||imageKey!==''||sortOrder!==10||published!==true):!!data&&(title!==(data.title||'')||imageKey!==(data.image_key||'')||Number(sortOrder)!==Number(data.sort_order)||published!==!!data.published);
 useDirtyGuard(dirty,onDirty);
 useEffect(()=>{
  if(creating){setData({title:'',image_key:'',sort_order:10,published:true});setTitle('');setImageKey('');setSortOrder(10);setPublished(true);setLoading(false);return;}
  const ctrl=new AbortController();setLoading(true);setError('');setSaved('');
  api('admin/home-banners/detail?id='+encodeURIComponent(route.id),{token,signal:ctrl.signal}).then(d=>{
   if(ctrl.signal.aborted)return;
   setData(d);setTitle(d.title||'');setImageKey(d.image_key||'');setSortOrder(Number(d.sort_order)||0);setPublished(!!d.published);
  }).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setLoading(false);});
  return()=>ctrl.abort();
 },[creating,route.id,token,onExpired]);
 useEffect(()=>{
  if(!uploadedKey(imageKey)){setPreview('');return;}
  const ctrl=new AbortController();let local='';setPreview('');
  const query=!creating&&data?.id&&imageKey===data.image_key?{id:data.id}:{objectKey:imageKey};
  readImage({token,...query,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;local=URL.createObjectURL(blob);setPreview(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403)onExpired();else setUploadError(imageError(e));});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[creating,data,imageKey,token,onExpired]);
 async function uploadImage(file){
  if(busy||uploading||uploadCtrl.current)return false;
  const mime=imageMime(file);
  if(!mime||file.size<1||file.size>2097152){setUploadError('请上传 2MB 以内的 JPG、PNG 或 WebP 图片');return false;}
  const ctrl=new AbortController();uploadCtrl.current=ctrl;setUploading(true);setUploadError('');
  try{
   const response=await fetch('/api/v1/admin/home-banners/images/upload',{method:'POST',headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':mime},body:file,credentials:'same-origin',cache:'no-store',signal:ctrl.signal});
   const data=await response.json().catch(()=>null);
   if(!response.ok)throw new ApiError(response.status,data?.code||'IMAGE_REQUEST_FAILED');
   if(!uploadedKey(data?.data?.object_key))throw Error('INVALID_UPLOAD_RESPONSE');
   setImageKey(data.data.object_key);
   setPreview(URL.createObjectURL(file));
  }catch(e){
   if(ctrl.signal.aborted)return false;
   if(e.status===401||e.status===403)onExpired();
   else setUploadError(e.message==='INVALID_UPLOAD_RESPONSE'?'上传失败，服务器没有返回有效图片':imageError(e));
  }finally{if(uploadCtrl.current===ctrl)uploadCtrl.current=null;setUploading(false);}
  return false;
 }
 async function save(){
  if(saveLock.current||libraryOpen||uploading||busy||loading||!data)return;
  if(!title.trim()){setError('请填写轮播标题');return;}
  if(!uploadedKey(imageKey)){setError('请上传轮播图片');return;}
  if(!Number.isInteger(Number(sortOrder))||Number(sortOrder)<0||Number(sortOrder)>999999){setError('排序请填 0 到 999999 的整数');return;}
  if(published&&!(await businessDialog.confirm('确认保存并发布轮播？消费者首页将按现有排序展示。')))return;
  saveLock.current=true;
  setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/home-banners/save',{token,body:{id:creating?undefined:route.id,title:title.trim(),image_key:imageKey,sort_order:Number(sortOrder),published}});
   setData(d);setTitle(d.title||'');setImageKey(d.image_key||'');setSortOrder(Number(d.sort_order)||0);setPublished(!!d.published);
   setSaved(d.published?'已保存并发布，消费者首页将按排序展示。':'已保存为未发布，消费者首页暂不展示。');
   onDirty?.(false);
   if(creating)onCreated(d.id);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{saveLock.current=false;setBusy(false);}
 }
 async function cancel(){
  if(saveLock.current||libraryOpen||uploading||busy)return;
  if(dirty&&!(await businessDialog.leave('有未保存的轮播内容，确定离开？')))return;
  onDirty?.(false);onBack();
 }
 function restore(){
  if(!data)return;
  setTitle(data.title||'');setImageKey(data.image_key||'');setSortOrder(Number(data.sort_order)||0);setPublished(!!data.published);setSaved('');setError('');setUploadError('');
 }
 return <Card className="v3-banner-editor" title={creating?'新增首页轮播':'编辑首页轮播'} extra={<Button aria-label="返回轮播列表" onClick={cancel}>返回列表</Button>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="发布后立即出现在消费者首页。未发布的轮播只留在后台。"/>
  {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
  {uploadError&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={uploadError}/>}
  {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
  {loading||!data?<Spin/>:<form onSubmit={e=>{e.preventDefault();save();}}>
   <label htmlFor="home-banner-title">标题</label>
   <Input id="home-banner-title" disabled={busy||uploading||libraryOpen} aria-label="轮播标题" value={title} maxLength={80} onChange={e=>setTitle(e.target.value)} style={{maxWidth:420,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="home-banner-sort">排序</label>
   <InputNumber id="home-banner-sort" disabled={busy||uploading||libraryOpen} aria-label="轮播排序" min={0} max={999999} value={sortOrder} onChange={v=>setSortOrder(v??0)} style={{display:'block',margin:'8px 0 12px'}}/>
   <div style={{marginBottom:12,color:'#595959'}}>数字越小越靠前。消费者首页按排序从小到大展示已发布轮播。</div>
   <Space style={{marginBottom:12}}><span>向消费者发布</span><Switch disabled={busy||uploading||libraryOpen} checked={published} onChange={setPublished} aria-label="向消费者发布轮播"/></Space>
   <div style={{marginBottom:8}}>轮播图片</div>
   <button type="button"
     aria-label="选择轮播图片"
     className="ve-library-field-button ve-library-banner-button"
     disabled={busy||uploading||libraryOpen}
     onClick={()=>setLibraryOpen(true)}>
     {preview
      ?<img src={preview} alt="轮播预览"/>
      :<span><PlusOutlined/><div>选择图片</div></span>}
    </button>
   <div style={{margin:'8px 0 16px',color:'#595959'}}>支持 JPG、PNG、WebP，大小不超过 2MB。建议接近首页横幅比例。</div>
   <Space>
    <Button type="primary" htmlType="submit" aria-label="保存轮播" loading={busy} disabled={libraryOpen||uploading}>保存</Button>
    <Button aria-label="取消并返回轮播列表" onClick={cancel}>取消</Button>
    {!creating&&<Button aria-label="恢复为已保存内容" disabled={!dirty||busy||libraryOpen||uploading} onClick={restore}>恢复</Button>}
   </Space>
  </form>}
  {libraryOpen&&<ImageLibraryPicker
   open={true}
   portal="admin"
   scope="banner"
   token={token}
   onExpired={onExpired}
   max={1}
   onClose={()=>setLibraryOpen(false)}
   onSelect={keys=>{
    if(!uploadedKey(keys[0]))return;
    if(keys[0]!==imageKey)setPreview('');
    setImageKey(keys[0]);
    setUploadError('');
    setLibraryOpen(false);
   }}
  />}
 </Card>;
}
