

import './image-library.css';

const validKey=k=>typeof k==='string'&&
 /^catalog-images\/[0-9a-f]{32}\.(jpg|png)$/.test(k);

const PAGE_SIZE=18;

function message(e){
 if(e.status===403)return '没有图片操作权限';
 if(e.status===409)return '图片素材容量已达上限';
 if(e.status===422)return '请检查图片格式及大小';
 if(e.status===503)return '图片服务暂不可用';
 return '图片请求失败，请重试';
}

async function request(path,token,signal,file){
 const headers={
  Authorization:'Bearer '+token,
  Accept:file?'application/json':'*/*'
 };
 if(file)headers['Content-Type']=file.type;

 const r=await fetch('/api/v1/'+path,{
  method:file?'POST':'GET',
  headers,signal,body:file,
  credentials:'same-origin',
  cache:'no-store'
 });

 if(!r.ok){
  const e=new Error('IMAGE_REQUEST_FAILED');
  e.status=r.status;
  throw e;
 }
 return r;
}

export function createImageLibraryPicker(React,antd){
 const {useEffect,useRef,useState}=React;
 const {Alert,Button,Modal,Pagination,Space,Spin,Empty}=antd;

function Thumbnail({path,token,onExpired,onReady}){
 const [url,setUrl]=useState('');
 const [failed,setFailed]=useState(false);

 useEffect(()=>{
  const ctrl=new AbortController();
  let local='';
  setUrl('');
  setFailed(false);
  request(path,token,ctrl.signal).then(async r=>{
   if(!['image/jpeg','image/png'].includes(
     r.headers.get('Content-Type')
   ))throw Error('INVALID_IMAGE');

   const blob=await r.blob();

   if(!blob.size||blob.size>2097152)
    throw Error('INVALID_IMAGE');

   if(ctrl.signal.aborted)return;

   local=URL.createObjectURL(blob);
   setUrl(local);
  }).catch(e=>{
   if(ctrl.signal.aborted)return;
   if(e.status===401)onExpired();
   else setFailed(true);
  });

  return()=>{
   ctrl.abort();
   if(local)URL.revokeObjectURL(local);
  };
 },[path,token,onExpired]);

 return <div className="ve-library-thumb">
  {failed?'图片不可用':url?
   <img src={url} alt="素材预览"
    onLoad={()=>onReady(true)}
    onError={()=>{
     setFailed(true);
     onReady(false);
    }}/>:<Spin size="small"/>}
 </div>;
}

function ImageLibraryPicker({
 open,onClose,onSelect,token,merchant,
 portal,onExpired,max=1,excluded=[],scope='product'
}){
 const [items,setItems]=useState([]);
 const [picked,setPicked]=useState([]);
 const [ready,setReady]=useState({});
 const [page,setPage]=useState(1);
 const [loading,setLoading]=useState(false);
 const [uploading,setUploading]=useState(false);
 const [error,setError]=useState('');
 const [notice,setNotice]=useState('');
 const [retry,setRetry]=useState(0);

 const input=useRef(null);
 const uploadCtrl=useRef(null);
 const active=useRef(false);

 const platformScope=scope==='category'||scope==='banner';

 const root=scope==='category'
  ?'admin/products/v2/categories/images'
  :scope==='banner'
   ?'admin/home-banners/images'
   :portal==='admin'
    ?'admin/products/v2/images'
    :'merchant/products/v2/images';

 const libraryTitle=scope==='category'
  ?'分类图片'
  :scope==='banner'?'首页轮播图片':'商品图片';

 const allowedTypes=platformScope
  ?['image/jpeg','image/png','image/webp']
  :['image/jpeg','image/png'];

 function query(key){
  const params=new URLSearchParams();

  if(portal==='admin'&&!platformScope)
   params.set('merchant_public_id',merchant);

  if(key)params.set('object_key',key);

  const text=params.toString();
  return text?'?'+text:'';
 }

 useEffect(()=>{
  if(!open)return;
  active.current=true;
  setPicked([]);
  setPage(1);
  setReady({});
  setNotice('');

  return()=>{
   active.current=false;
   uploadCtrl.current?.abort();
  };
 },[open,merchant,portal,token,scope]);

 useEffect(()=>{
  if(!open)return;
  const ctrl=new AbortController();

  setLoading(true);
  setError('');
  setItems([]);
  setReady({});

  request(
   platformScope?root+'/content?library=1':root+query(),
   token,ctrl.signal
  )
   .then(r=>r.json())
   .then(r=>{
    if(ctrl.signal.aborted)return;
    const d=r.data;

    if(!Array.isArray(d?.items)||
       d.items.some(x=>!validKey(x.object_key)))
     throw Error('INVALID_LIST');

    setItems(d.items);
    setPicked(old=>old.filter(k=>
     d.items.some(x=>x.object_key===k)
    ));

    if(d.truncated)
     setNotice('素材列表已达到展示上限');
   })
   .catch(e=>{
    if(ctrl.signal.aborted)return;
    if(e.status===401)onExpired();
    else setError(message(e));
   })
   .finally(()=>{
    if(!ctrl.signal.aborted)setLoading(false);
   });

  return()=>ctrl.abort();
 },[open,merchant,portal,token,retry,onExpired,scope]);

 function choose(key){
  if(loading||uploading||!ready[key]||
     excluded.includes(key))return;

  setPicked(old=>{
   if(old.includes(key))
    return old.filter(k=>k!==key);

   if(max===1)return [key];
   if(old.length>=max)return old;

   return [...old,key];
  });
 }

 async function upload(files){
  if(uploading||uploadCtrl.current||!files.length)return;

  const ctrl=new AbortController();
  uploadCtrl.current=ctrl;

  setUploading(true);
  setError('');
  setNotice('');

  let count=0;

  try{
   for(const file of files){
    if(!allowedTypes.includes(file.type)
      ||file.size<1||file.size>2097152){
     setError(platformScope
      ?'仅支持2MB以内的JPG、PNG或WebP图片'
      :'仅支持2MB以内的JPG或PNG图片');
     break;
    }

    const r=await request(
     root+'/upload'+query(),
     token,ctrl.signal,file
    );

    const d=(await r.json()).data;

    if(!validKey(d?.object_key))
     throw Error('INVALID_UPLOAD');

    count++;
   }
  }catch(e){
   if(!ctrl.signal.aborted){
    if(e.status===401)onExpired();
    else setError(message(e));
   }
  }finally{
   uploadCtrl.current=null;

   if(active.current&&!ctrl.signal.aborted){
    setUploading(false);

    if(count){
     setNotice('已处理 '+count+' 张图片，请选择所需素材');
     setPage(1);
     setRetry(n=>n+1);
    }
   }
  }
 }

 const visible=items.slice(
  (page-1)*PAGE_SIZE,page*PAGE_SIZE
 );

 const canConfirm=!loading&&!uploading&&
  picked.length>0&&picked.length<=max&&
  picked.every(k=>
   ready[k]&&!excluded.includes(k)&&
   items.some(x=>x.object_key===k)
  );

 return <Modal
  open={open}
  title={"选择"+libraryTitle}
  width={960}
  footer={null}
  onCancel={()=>{if(!uploading)onClose();}}
  closable={!uploading}
  maskClosable={false}
  keyboard={!uploading}
  destroyOnHidden
  className="ve-image-library"
  centered={true}>
  <div className="ve-library-layout">
   <aside className="ve-library-sidebar">
    <div className="ve-library-folder">
     全部{libraryTitle}
    </div>
    <p>{platformScope?'平台专用素材':'当前商家素材'}</p>
    <p>共 {items.length} 张</p>
   </aside>

   <main className="ve-library-main">
    <Space wrap className="ve-library-toolbar">
     <Button type="primary" htmlType="button"
      disabled={!canConfirm}
      onClick={()=>onSelect([...picked])}>
      使用选中图片
     </Button>

     <Button loading={uploading}
      disabled={loading}
      onClick={()=>input.current?.click()}>
      上传图片
     </Button>

     <Button disabled={loading||uploading}
      onClick={()=>setRetry(n=>n+1)}>
      刷新
     </Button>

     <span>已选 {picked.length}/{max}</span>
    </Space>

    <input ref={input} type="file"
     accept={allowedTypes.join(",")}
     multiple={max>1}
     hidden
     disabled={uploading}
     onChange={e=>{
      const files=[...(e.target.files||[])];
      e.target.value='';
      upload(files);
     }}/>

    {error&&<Alert type="error" showIcon message={error}/>}
    {notice&&<Alert type="info" showIcon message={notice}/>}

    <Spin spinning={loading}>
     {visible.length?
      <div className="ve-library-grid">
       {visible.map(item=>{
        const key=item.object_key;
        const selected=picked.includes(key);
        const unavailable=excluded.includes(key);

        return <button type="button"
         key={key}
         className={
          've-library-tile'+
          (selected?' is-selected':'')
         }
         disabled={unavailable||uploading||!ready[key]}
         aria-pressed={selected}
         aria-label={
          '选择图片 '+key.split('/').pop()
         }
         onClick={()=>choose(key)}
        >
         <Thumbnail
          path={root+'/content'+query(key)}
          token={token}
          onExpired={onExpired}
          onReady={value=>setReady(old=>({
           ...old,[key]:value
          }))}
         />
         <span className="ve-library-caption">
          {item.width_px} × {item.height_px}
         </span>
         <small>
          {unavailable?'已使用':
           selected?'已选中':
           Math.ceil(item.byte_size/1024)+' KB'}
         </small>
        </button>;
       })}
      </div>:
      !loading&&<Empty description="暂无图片，请先上传"/>}
    </Spin>

    <div className="ve-library-pagination">
     <Pagination
      current={page}
      pageSize={PAGE_SIZE}
      total={items.length}
      showSizeChanger={false}
      disabled={loading||uploading}
      showTotal={n=>'共 '+n+' 张'}
      onChange={setPage}
     />
    </div>
   </main>
  </div>
 </Modal>;
}

 return ImageLibraryPicker;
}
