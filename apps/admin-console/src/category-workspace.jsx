import {businessDialog} from './business-dialog.mjs';
import React,{useEffect,useMemo,useRef,useState} from 'react';
import {Alert,Button,Card,Form,Input,InputNumber,Modal,Space,Spin,Table,Tag,TreeSelect,Upload} from 'antd';
import {PlusOutlined} from '@ant-design/icons';
import {api,ApiError} from './api.mjs';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import {buildCategoryTree,collectExpandableIds,filterCategoryTree,platformStatusLabel} from './category-tree.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有分类管理权限':e.status===404?'分类不存在':e.status===409?({CATEGORY_NAME_CONFLICT:'这个分类名称已经有了，请换一个',CATEGORY_LIMIT:'分类数量已达上限',CATEGORY_IN_USE:'这个分类还在商品或草稿里使用，不能删除或添加下级',CATEGORY_HAS_CHILDREN:'请先删除下级分类',CATEGORY_DEPTH:'平台分类最多三级',MEDIA_QUOTA_EXCEEDED:'分类图片数量已达上限'}[e.message]||'保存冲突，请刷新后重试'):e.status===422?(e.message==='INVALID_IMAGE'?'请上传 2MB 以内的 JPG、PNG 或 WebP 图片':'请填写分类名称，排序填 0 到 999999 的整数'):'分类服务暂不可用，请稍后重试';
const imageError=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有分类图片权限':e.status===404?'分类图片不存在':e.status===409?'分类图片数量已达上限':e.status===422?'请上传 2MB 以内的 JPG、PNG 或 WebP 图片':e.status===503?'图片服务暂不可用':'上传失败，请重试';
const uploadedKey=key=>typeof key==='string'&&/^catalog-images\/[0-9a-f]{32}\.(?:jpg|png)$/.test(key);
const imageMime=file=>{
 if(['image/jpeg','image/png','image/webp'].includes(file?.type))return file.type;
 const name=String(file?.name||'').toLowerCase();
 if(name.endsWith('.png'))return 'image/png';
 if(name.endsWith('.webp'))return 'image/webp';
 if(name.endsWith('.jpg')||name.endsWith('.jpeg'))return 'image/jpeg';
 return '';
};
const emptyForm={parent_id:'root',name:'',sort_order:null,image_key:''};

function parentTree(items){
 const usable=(items||[]).filter(row=>Number(row.level)<3);
 const map=nodes=>nodes.map(node=>({
  value:node.id,
  title:node.name+(node.can_add_child?'':'（不能再加下级）'),
  disabled:!node.can_add_child,
  children:node.children?map(node.children):undefined
 }));
 return [{value:'root',title:'顶级分类'},...map(buildCategoryTree(usable))];
}

async function readImage({token,id,objectKey,signal}){
 const params=new URLSearchParams();
 if(id)params.set('id',id);
 else if(objectKey)params.set('object_key',objectKey);
 const response=await fetch('/api/v1/admin/products/v2/categories/images/content?'+params,{headers:{Authorization:'Bearer '+token,Accept:'image/png, image/jpeg'},credentials:'same-origin',cache:'no-store',signal});
 if(!response.ok)throw new ApiError(response.status,'IMAGE_REQUEST_FAILED');
 const mime=response.headers.get('Content-Type');
 if(!['image/png','image/jpeg'].includes(mime))throw Error('INVALID_IMAGE_RESPONSE');
 const blob=await response.blob();
 if(!blob.size||blob.size>2097152)throw Error('INVALID_IMAGE_RESPONSE');
 return blob;
}

function CategoryThumb({token,id,hasImage,name,onExpired}){
 const [url,setUrl]=useState(''),[failed,setFailed]=useState(false);
 useEffect(()=>{
  if(!hasImage){setUrl('');setFailed(false);return;}
  const ctrl=new AbortController();let local='';setUrl('');setFailed(false);
  readImage({token,id,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setFailed(true);});
  return()=>{ctrl.abort();if(local)URL.revokeObjectURL(local);};
 },[token,id,hasImage,onExpired]);
 if(!hasImage)return <span className="category-thumb-empty">—</span>;
 if(failed)return <span className="category-thumb-empty" role="status">无法预览</span>;
 if(!url)return <span className="category-thumb-empty">读取中</span>;
 return <img className="category-thumb" src={url} alt={name+' 分类图片'} />;
}

export function CategoryWorkspace({token,onExpired,onDirty}){
 const [platform,setPlatform]=useState(null);
 const [error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[refresh,setRefresh]=useState(0);
 const [keyword,setKeyword]=useState(''),[applied,setApplied]=useState('');
 const [expanded,setExpanded]=useState([]),[formOpen,setFormOpen]=useState(false),[formMode,setFormMode]=useState('create'),[editing,setEditing]=useState(null),[parentLocked,setParentLocked]=useState(false),[form,setForm]=useState(emptyForm),[baseline,setBaseline]=useState(emptyForm),[formError,setFormError]=useState('');
 const [previewUrl,setPreviewUrl]=useState(''),[uploadError,setUploadError]=useState(''),[uploading,setUploading]=useState(false);
 const previewRef=useRef(''),uploadCtrl=useRef(null);
 const [libraryOpen,setLibraryOpen]=useState(false);
 const dirty=formOpen&&(form.name!==baseline.name||form.sort_order!==baseline.sort_order||form.parent_id!==baseline.parent_id||form.image_key!==baseline.image_key);
 useEffect(()=>{onDirty?.(dirty);return()=>onDirty?.(false);},[dirty,onDirty]);
 useEffect(()=>{
  const ctrl=new AbortController();setError('');
  api('admin/products/v2/categories',{token,signal:ctrl.signal}).then(p=>{
   if(ctrl.signal.aborted)return;
   if(!Array.isArray(p.items))throw Error('INVALID_CATEGORY_LIST');
   setPlatform(p);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setError(messageFor(e));});
  return()=>ctrl.abort();
 },[token,refresh,onExpired]);
 const platformTree=useMemo(()=>filterCategoryTree(buildCategoryTree(platform?.items||[]),applied),[platform,applied]);
 useEffect(()=>{if(platform)setExpanded(collectExpandableIds(buildCategoryTree(platform.items||[])));},[platform]);
 useEffect(()=>()=>{if(previewRef.current)URL.revokeObjectURL(previewRef.current);uploadCtrl.current?.abort();},[]);
 function setPreview(url){
  if(previewRef.current)URL.revokeObjectURL(previewRef.current);
  previewRef.current=url||'';
  setPreviewUrl(url||'');
 }
 async function run(task){
  setBusy(true);setError('');setSaved('');
  try{await task();setRefresh(n=>n+1);}
  catch(e){if(e.status===401)onExpired();else setError(messageFor(e));throw e;}
  finally{setBusy(false);}
 }
 function resetForm(){
  setLibraryOpen(false);
  uploadCtrl.current?.abort();uploadCtrl.current=null;setUploading(false);setUploadError('');setPreview('');
  setFormOpen(false);setEditing(null);setParentLocked(false);setForm(emptyForm);setBaseline(emptyForm);setFormError('');onDirty?.(false);
 }
 async function closeForm(){
  if(libraryOpen||uploading||busy)return;
  if(dirty&&!(await businessDialog.leave('有未保存的分类资料，确定关闭？')))return;
  resetForm();
 }
 function openCreate(parent){
  const next={parent_id:parent?.id||'root',name:'',sort_order:null,image_key:''};
  setFormMode('create');setEditing(null);setParentLocked(!!parent);setFormError('');setUploadError('');
  setForm(next);setBaseline(next);setPreview('');setFormOpen(true);
 }
 function openEdit(row){
  const next={parent_id:row.parent_id||'root',name:row.name||'',sort_order:row.sort_order==null||row.sort_order===''?null:Number(row.sort_order),image_key:uploadedKey(row.image_key)?row.image_key:''};
  setFormMode('edit');setEditing(row);setParentLocked(true);setFormError('');setUploadError('');
  setForm(next);setBaseline(next);setPreview('');setFormOpen(true);
 }
 useEffect(()=>{
  if(!formOpen||!uploadedKey(form.image_key)||previewRef.current)return;
  const ctrl=new AbortController();
  const query=formMode==='edit'&&editing?.id&&form.image_key===baseline.image_key?{id:editing.id}:{objectKey:form.image_key};
  readImage({token,...query,signal:ctrl.signal}).then(blob=>{
   if(ctrl.signal.aborted)return;setPreview(URL.createObjectURL(blob));
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401)onExpired();else setUploadError(imageError(e));});
  return()=>ctrl.abort();
 },[formOpen,form.image_key,formMode,editing,baseline.image_key,token,onExpired]);
 function confirmDelete(title,onOk){
  Modal.confirm({title,okText:'删除',okType:'danger',cancelText:'取消',onOk});
 }
 async function uploadImage(file){
  if(busy||uploading||uploadCtrl.current)return false;
  const mime=imageMime(file);
  if(!mime||file.size<1||file.size>2097152){setUploadError('请上传 2MB 以内的 JPG、PNG 或 WebP 图片');return false;}
  const ctrl=new AbortController();uploadCtrl.current=ctrl;setUploading(true);setUploadError('');
  try{
   const response=await fetch('/api/v1/admin/products/v2/categories/images/upload',{method:'POST',headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':mime},body:file,credentials:'same-origin',cache:'no-store',signal:ctrl.signal});
   const data=await response.json().catch(()=>null);
   if(!response.ok)throw new ApiError(response.status,data?.code||'IMAGE_REQUEST_FAILED');
   if(!uploadedKey(data?.data?.object_key))throw Error('INVALID_UPLOAD_RESPONSE');
   setForm(current=>({...current,image_key:data.data.object_key}));
   setPreview(URL.createObjectURL(file));
  }catch(e){
   if(ctrl.signal.aborted)return false;
   if(e.status===401)onExpired();
   else setUploadError(e.message==='INVALID_UPLOAD_RESPONSE'?'上传失败，服务器没有返回有效图片':imageError(e));
  }finally{if(uploadCtrl.current===ctrl)uploadCtrl.current=null;setUploading(false);}
  return false;
 }
 function removeImage(){
  setForm(current=>({...current,image_key:''}));
  setPreview('');
  setUploadError('');
 }
 async function saveForm(){
  if(libraryOpen||uploading||busy)return;
  const name=form.name.trim();
  if(!name){setFormError('请填写分类名称');return;}
  if(form.sort_order!=null&&(!Number.isInteger(form.sort_order)||form.sort_order<0||form.sort_order>999999)){setFormError('排序请填 0 到 999999 的整数');return;}
  if(uploading){setFormError('图片还在上传，请稍候');return;}
  const sort=form.sort_order==null?undefined:form.sort_order;
  setBusy(true);setFormError('');setError('');setSaved('');
  try{
   if(formMode==='create'){
    const body={name,image_key:form.image_key||null};if(form.parent_id&&form.parent_id!=='root')body.parent_id=form.parent_id;if(sort!==undefined)body.sort_order=sort;
    await api('admin/products/v2/categories/save',{token,body});
    setSaved('已添加商品分类 '+name);
   }else{
    const body={id:editing.id,name,image_key:form.image_key||null};if(sort!==undefined)body.sort_order=sort;
    await api('admin/products/v2/categories/update',{token,body});
    setSaved('已保存商品分类 '+name);
   }
   resetForm();setRefresh(n=>n+1);
  }catch(e){if(e.status===401)onExpired();else setFormError(messageFor(e));}
  finally{setBusy(false);}
 }
 const platformActions=(_,row)=><Space wrap size={0}>
  {Number(row.level)<3&&<Button type="link" disabled={busy||!row.can_add_child} aria-label={'添加子分类 '+row.name} title={row.can_add_child?'添加子分类':'该分类已有商品或草稿，不能再加下级'} onClick={()=>openCreate(row)}>添加子分类</Button>}
  <Button type="link" disabled={busy} aria-label={'编辑商品分类 '+row.name} onClick={()=>openEdit(row)}>编辑</Button>
  <Button type="link" danger disabled={busy||!row.can_delete} aria-label={'删除商品分类 '+row.name} onClick={()=>confirmDelete('删除商品分类「'+row.path+'」？',()=>run(async()=>{await api('admin/products/v2/categories/delete',{token,body:{id:row.id}});setSaved('已删除商品分类 '+row.name);}))}>删除</Button>
 </Space>;
 const formTitle=formMode==='create'?(parentLocked?'添加子分类':'添加分类'):'编辑商品分类';
 const parentLabel=(platform?.items||[]).find(row=>row.id===form.parent_id)?.path;
 const locked=busy||uploading||libraryOpen;
 return <section className="product-detail-page category-workspace v3-category-workspace" data-testid="admin-category-workspace">
  <div className="head"><div><h1>商品分类</h1><p>商品与供应链 / 商品分类</p></div><Space wrap><Tag color="blue">总后台维护</Tag><Button aria-label="刷新分类" autoInsertSpace={false} onClick={()=>setRefresh(n=>n+1)}>刷新</Button></Space></div>
  <Alert type="info" showIcon message="分类只能由总后台增加、修改或删除。商品分类会显示在商城分类页。商家新增商品时只选择这里已有的商品分类。已被商品或草稿使用的分类不能删除。" style={{marginBottom:12}}/>
  {error&&<Alert type="error" showIcon role="alert" message={error} style={{marginBottom:12}}/>}
  {saved&&<Alert type="success" showIcon message={saved} style={{marginBottom:12}}/>}
  <Card>
   <form className="catalog-search" onSubmit={e=>{e.preventDefault();setApplied(keyword);}}>
    <label>分类名称<Input aria-label="商品分类名称查询" value={keyword} maxLength={120} placeholder="请输入分类名称" onChange={e=>setKeyword(e.target.value)}/></label>
    <Space wrap><Button type="primary" htmlType="submit" aria-label="查询商品分类">查询</Button><Button htmlType="button" aria-label="重置商品分类查询" onClick={()=>{setKeyword('');setApplied('');}}>重置</Button></Space>
   </form>
   <Space wrap className="category-toolbar">
    <Button type="primary" aria-label="添加分类" disabled={busy} onClick={()=>openCreate(null)}>添加分类</Button>
    <Button aria-label="展开全部分类" disabled={!platformTree.length} onClick={()=>setExpanded(collectExpandableIds(platformTree))}>展开全部</Button>
    <Button aria-label="收起全部分类" disabled={!platformTree.length} onClick={()=>setExpanded([])}>收起全部</Button>
   </Space>
   {!platform?<Spin/>:<Table className="category-tree-table" size="small" rowKey="id" pagination={false} scroll={{x:'max-content'}} dataSource={platformTree} expandable={{indentSize:24,expandedRowKeys:expanded,onExpandedRowsChange:keys=>setExpanded(keys)}} locale={{emptyText:applied?'没有匹配的商品分类':'还没有商品分类'}} columns={[
    {title:'分类名称',dataIndex:'name',width:360},
    {title:'分类图片',width:120,align:'center',render:(_,row)=><CategoryThumb token={token} id={row.id} hasImage={!!row.has_image} name={row.name} onExpired={onExpired}/>},
    {title:'排序',dataIndex:'sort_order',width:90,render:v=>v==null||v===''?'—':v},
    {title:'状态',width:160,render:(_,row)=><Space wrap><Tag>{platformStatusLabel(row.status)}</Tag>{row.in_use&&<Tag color="blue">使用中</Tag>}</Space>},
    {title:'操作',width:280,render:platformActions}
   ]}/>}
  </Card>
  <Modal className="v3-catalog-form-modal" title={formTitle} open={formOpen} onCancel={closeForm} destroyOnClose footer={null} width={560} centered={true}>
   <Form layout="vertical" className="category-form" onFinish={saveForm}>
    {formError&&<Alert type="error" showIcon role="alert" message={formError} style={{marginBottom:12}}/>}
    <Form.Item label="上级分类">
     <TreeSelect aria-label="上级分类" treeDefaultExpandAll value={form.parent_id} disabled={parentLocked||formMode!=='create'||locked} onChange={v=>setForm(current=>({...current,parent_id:v||'root'}))} treeData={parentTree(platform?.items)} placeholder="请选择上级分类" style={{width:'100%'}}/>
    </Form.Item>
    {formMode==='create'&&form.parent_id!=='root'&&<p className="product-detail-note">将添加到「{parentLabel||'所选上级'}」下面。</p>}
    {formMode==='edit'&&<p className="product-detail-note">编辑时不改上级分类。要调整层级，请在目标上级下重新添加。</p>}
    <Form.Item label="分类名称" required>
     <Input aria-label="分类名称" value={form.name} maxLength={120} autoFocus onChange={e=>setForm(current=>({...current,name:e.target.value}))} placeholder="请输入分类名称"/>
    </Form.Item>
    <Form.Item label="分类图片" extra="选填。建议尺寸 300×300 像素，支持 JPG、PNG、WebP，单张不超过 2MB。">
     {uploadError&&<Alert type="error" showIcon role="alert" message={uploadError} style={{marginBottom:8}}/>}
     <div className="category-image-upload">
      <button type="button"
       className="ve-library-field-button"
       disabled={locked}
       aria-label="选择分类图片"
       onClick={()=>setLibraryOpen(true)}>
       {previewUrl
        ?<img src={previewUrl} alt="分类图片预览"/>
        :<span><PlusOutlined/><div>选择图片</div></span>}
      </button>
      <Space wrap>
       {form.image_key&&<Button htmlType="button" disabled={locked} aria-label="删除分类图片" onClick={removeImage}>删除图片</Button>}
      </Space>
     </div>
    </Form.Item>
    <Form.Item label="排序" extra="不填则排在同级最后。数字越小越靠前。">
     <InputNumber aria-label="分类排序" value={form.sort_order} min={0} max={999999} precision={0} style={{width:'100%'}} onChange={v=>setForm(current=>({...current,sort_order:v}))} placeholder="选填"/>
    </Form.Item>
    <Space>
     <Button type="primary" htmlType="submit" loading={busy} disabled={locked} aria-label="保存分类">保存</Button>
     <Button onClick={closeForm} aria-label="取消保存分类">取消</Button>
    </Space>
   </Form>
  </Modal>
 {libraryOpen&&<ImageLibraryPicker
   open={true}
   portal="admin"
   scope="category"
   token={token}
   onExpired={onExpired}
   max={1}
   onClose={()=>setLibraryOpen(false)}
   onSelect={keys=>{
    if(!uploadedKey(keys[0]))return;
    if(keys[0]!==form.image_key)setPreview('');
    setUploadError('');
    setForm(current=>({...current,image_key:keys[0]}));
    setLibraryOpen(false);
   }}
  />}
 </section>;
}
