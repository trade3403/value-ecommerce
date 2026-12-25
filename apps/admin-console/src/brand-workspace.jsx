import {businessDialog} from './business-dialog.mjs';
import {formatUtcTime,isTimeField} from './datetime.mjs';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import React,{useEffect,useState} from 'react';
import {
 Alert,Button,Card,Form,Input,InputNumber,
 Modal,Space,Table,Tag
} from 'antd';
import {api} from './api.mjs';

const root='admin/products/v2/brands';

function BrandLogo({objectKey,token,onExpired}){
 const [url,setUrl]=useState('');
 const [failed,setFailed]=useState(false);

 useEffect(()=>{
  setUrl('');
  setFailed(false);

  if(!objectKey)return;

  const ctrl=new AbortController();
  let localUrl='';

  const query=new URLSearchParams({
   object_key:objectKey
  });

  fetch('/api/v1/admin/products/v2/categories/images/content?'+query,{
   headers:{Authorization:'Bearer '+token},
   signal:ctrl.signal,
   cache:'no-store'
  }).then(async response=>{
   if(response.status===401){
    if(!ctrl.signal.aborted)onExpired();
    return null;
   }

   if(!response.ok)throw Error('IMAGE_UNAVAILABLE');

   const blob=await response.blob();

   if(!['image/png','image/jpeg','image/webp'].includes(blob.type))
    throw Error('INVALID_IMAGE');

   return blob;
  }).then(blob=>{
   if(!blob||ctrl.signal.aborted)return;

   localUrl=URL.createObjectURL(blob);
   setUrl(localUrl);
  }).catch(()=>{
   if(!ctrl.signal.aborted)setFailed(true);
  });

  return()=>{
   ctrl.abort();
   if(localUrl)URL.revokeObjectURL(localUrl);
  };
 },[objectKey,token,onExpired]);

 return <div className="platform-brand-logo">
  {url&&!failed?
   <img src={url} alt="品牌 Logo"
    onError={()=>setFailed(true)}/>:
   <span>{failed?'读取失败':objectKey?'加载中':'暂无图片'}</span>}
 </div>;
}


const statusText={
 draft:'待启用',
 active:'已启用',
 disabled:'已停用'
};

const blank=()=>({
 brand_name:'',
 description:'',
 sort_order:0,
 logo_key:null
});

const errorText=e=>({
 BRAND_NAME_CONFLICT:'品牌名称已存在',
 BRAND_IN_USE:'品牌仍有关联商品或草稿，暂不能停用',
 MEDIA_NOT_AVAILABLE:'图片素材不存在或不可用',
 INVALID_REQUEST:'请检查填写的品牌资料',
 NOT_FOUND:'品牌不存在或已变化'
}[e.message]||'操作失败，请重试');

export function BrandWorkspace({token,onExpired,onDirty}){
 const [rows,setRows]=useState([]);
 const [total,setTotal]=useState(0);
 const [page,setPage]=useState(1);
 const [size,setSize]=useState(20);
 const [keyword,setKeyword]=useState('');
 const [applied,setApplied]=useState('');
 const [refresh,setRefresh]=useState(0);
 const [loading,setLoading]=useState(false);
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [formError,setFormError]=useState('');
 const [saved,setSaved]=useState('');
 const [editing,setEditing]=useState(null);
 const [open,setOpen]=useState(false);
 const [form,setForm]=useState(blank);
 const [dirty,setDirty]=useState(false);
 const [libraryOpen,setLibraryOpen]=useState(false);

 useEffect(()=>{
  const ctrl=new AbortController();

  setLoading(true);
  setError('');

  const query=new URLSearchParams({
   page:String(page),
   page_size:String(size),
   keyword:applied
  });

  api(root+'?'+query,{
   token,signal:ctrl.signal
  }).then(data=>{
   if(ctrl.signal.aborted)return;

   if(!Array.isArray(data.items)||
      !Number.isSafeInteger(data.total))
    throw Error('INVALID_RESPONSE');

   setRows(data.items);
   setTotal(data.total);
  }).catch(e=>{
   if(ctrl.signal.aborted)return;

   setRows([]);
   setTotal(0);

   if(e.status===401)onExpired();
   else setError(errorText(e));
  }).finally(()=>{
   if(!ctrl.signal.aborted)setLoading(false);
  });

  return()=>ctrl.abort();
 },[token,page,size,applied,refresh,onExpired]);

 function begin(row){
  setEditing(row||null);
  setForm(row?{
   brand_name:row.brand_name,
   description:row.description||'',
   sort_order:Number(row.sort_order),
   logo_key:row.logo_key||null
  }:blank());
  setFormError('');
  setDirty(false);
  setOpen(true);
 }

 function field(key,value){
  setForm(old=>({...old,[key]:value}));
  setDirty(true);
  onDirty?.(true);
 }

 async function close(){
  if(busy||libraryOpen)return;

  if(dirty&&!(await businessDialog.leave('放弃尚未保存的品牌资料？')))
   return;

  setOpen(false);
  setDirty(false);
  onDirty?.(false);
 }

 async function save(){
  if(busy||libraryOpen)return;

  const name=form.brand_name.trim();

  if(!name){
   setFormError('请输入品牌名称');
   return;
  }

  if(!Number.isInteger(form.sort_order)||
     form.sort_order<0||form.sort_order>999999){
   setFormError('请输入有效排序');
   return;
  }

  setBusy(true);
  setFormError('');
  setSaved('');

  try{
   await api(root+(editing?'/update':'/save'),{
    token,
    body:{
     ...form,
     brand_name:name,
     ...(editing?{id:editing.id}:{})
    }
   });

   setOpen(false);
   setDirty(false);
   onDirty?.(false);
   setSaved(editing?'品牌已保存':'品牌已创建，请启用后使用');
   if(!editing)setPage(1);
   setRefresh(n=>n+1);
  }catch(e){
   if(e.status===401)onExpired();
   else setFormError(errorText(e));
  }finally{
   setBusy(false);
  }
 }

 function changeStatus(row){
  const next=row.status==='active'?'disabled':'active';

  Modal.confirm({
   title:(next==='active'?'启用':'停用')+'品牌',
   content:row.brand_name+
    (next==='disabled'
     ?'：停用后不再供新商品选择，已关联商品或当前商品草稿的品牌暂不允许停用。'
     :'：启用后可供平台和商家选择。'),
   okText:'确认',
   cancelText:'取消',
   async onOk(){
    try{
     await api(root+'/status',{
      token,
      body:{id:row.id,status:next}
     });

     setSaved('品牌状态已更新');
     setRefresh(n=>n+1);
    }catch(e){
     if(e.status===401)onExpired();
     else setError(errorText(e));
     throw e;
    }
   }
  });
 }

 return <section className="catalog-workspace v3-brand-workspace"
  data-testid="platform-brand-workspace">

  <div className="head">
   <div>
    <h1>品牌管理</h1>
    <p>商品与供应链 / 品牌管理</p>
   </div>
   <Tag color="blue">平台统一维护</Tag>
  </div>

  {error&&<Alert type="error" showIcon
   message={error} style={{marginBottom:12}}/>}

  {saved&&<Alert type="success" showIcon
   message={saved} style={{marginBottom:12}}/>}

  <Card>
   <form className="catalog-search"
    onSubmit={e=>{
     e.preventDefault();
     setPage(1);
     setApplied(keyword.trim());
     setRefresh(n=>n+1);
    }}>

    <label>品牌搜索
     <Input
      aria-label="品牌搜索"
      placeholder="品牌名称 / 编码"
      maxLength={160}
      value={keyword}
      onChange={e=>setKeyword(e.target.value)}
     />
    </label>

    <Space wrap>
     <Button type="primary" htmlType="submit">
      查询
     </Button>
     <Button htmlType="button" onClick={()=>{
      setKeyword('');
      setApplied('');
      setPage(1);
      setRefresh(n=>n+1);
     }}>重置</Button>
    </Space>
   </form>

   <Space wrap style={{margin:'16px 0'}}>
    <Button type="primary" onClick={()=>begin(null)}>
     新增品牌
    </Button>
    <Button onClick={()=>setRefresh(n=>n+1)}>
     刷新
    </Button>
   </Space>

   <Table size="small"
    rowKey="id"
    loading={loading}
    dataSource={rows}
    scroll={{x:1000}}
    locale={{emptyText:'暂无品牌，请新增品牌'}}
    pagination={{showQuickJumper:true,showLessItems:true,
     current:page,
     pageSize:size,
     total,
     showSizeChanger:true,
     pageSizeOptions:[10,20,50,100],
     showTotal:n=>'共 '+n+' 条',
     onChange:(p,s)=>{
      setPage(s!==size?1:p);
      setSize(s);
     }
    }}
    columns={[
     {title:'品牌名称',dataIndex:'brand_name',width:200},
     {title:'品牌编码',dataIndex:'brand_code',width:260},
     {title:'Logo',dataIndex:'logo_key',width:100,
      render:v=><BrandLogo
       objectKey={v}
       token={token}
       onExpired={onExpired}/>},
     {title:'关联商品',dataIndex:'product_count',width:110,
      render:v=>String(v??'—')},
     {title:'排序',dataIndex:'sort_order',width:90},
     {title:'状态',dataIndex:'status',width:110,
      render:v=><Tag color={
       v==='active'?'green':'default'
      }>{statusText[v]||v}</Tag>},
     {title:'创建时间',dataIndex:'created_at',render:formatUtcTime,width:180},
     {title:'操作',width:160,fixed:'right',
      render:(_,row)=><Space size={0}>
       <Button type="link" onClick={()=>begin(row)}>
        编辑
       </Button>
       <Button type="link"
        danger={row.status==='active'}
        onClick={()=>changeStatus(row)}>
        {row.status==='active'?'停用':'启用'}
       </Button>
      </Space>}
    ]}
   />
  </Card>

  <Modal className="v3-catalog-form-modal"
   title={editing?'编辑品牌':'新增品牌'}
   open={open}
   onCancel={close}
   onOk={save}
   confirmLoading={busy}
   okButtonProps={{disabled:libraryOpen}}
   cancelButtonProps={{disabled:busy||libraryOpen}}
   closable={!busy&&!libraryOpen}
   keyboard={!busy&&!libraryOpen}
   maskClosable={false}
   okText="保存"
   cancelText="取消"
   width={560}
   centered={true}>
   {formError&&<Alert type="error" showIcon
    message={formError} style={{marginBottom:12}}/>}

   <Form layout="vertical" disabled={busy}>
    <Form.Item label="品牌名称" required>
     <Input
      aria-label="品牌名称"
      maxLength={160}
      value={form.brand_name}
      onChange={e=>field('brand_name',e.target.value)}
     />
    </Form.Item>

    <Form.Item label="品牌 Logo">
     <Space direction="vertical" size={8}>
      <Space wrap>
       <Button
        disabled={busy||libraryOpen}
        onClick={()=>setLibraryOpen(true)}>
        {form.logo_key?'更换图片':'选择图片'}
       </Button>
       {form.logo_key&&<Button
        disabled={busy||libraryOpen}
        onClick={()=>field('logo_key',null)}>
        移除图片
       </Button>}
      </Space>
      <BrandLogo
       objectKey={form.logo_key}
       token={token}
       onExpired={onExpired}/>
      <span className="muted">从平台素材库选择品牌 Logo</span>
     </Space>
    </Form.Item>
    <Form.Item label="品牌介绍">
     <Input.TextArea
      aria-label="品牌介绍"
      rows={4}
      maxLength={2000}
      showCount
      value={form.description}
      onChange={e=>field('description',e.target.value)}
     />
    </Form.Item>

    <Form.Item label="排序">
     <InputNumber
      aria-label="品牌排序"
      min={0}
      max={999999}
      precision={0}
      value={form.sort_order}
      onChange={v=>field('sort_order',v)}
     />
    </Form.Item>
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
    if(!Array.isArray(keys)||keys.length!==1||
       typeof keys[0]!=='string'||!keys[0])return;
    field('logo_key',keys[0]);
    setLibraryOpen(false);
   }}
  />}
 </section>;
}
