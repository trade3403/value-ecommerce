import React,{
 useState,useEffect,useRef
} from 'react';

import {
 Alert,Button,Modal,Pagination,
 Space,Spin,Empty
} from 'antd';

import {VideoCameraOutlined} from '@ant-design/icons';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import {api} from './api.mjs';

import '../../shared-admin-ui/image-library.css';

const MAX_VIDEO=64*1024*1024;

const validVideo=file=>
 file&&file.size>0&&file.size<=MAX_VIDEO&&
 ['video/mp4','video/webm'].includes(file.type);

function fileName(file){
 return file?.name||'';
}

function formatSize(size){
 if(!Number.isFinite(Number(size)))return '—';
 return (Number(size)/1024/1024).toFixed(2)+' MB';
}

async function readMedia(path,token,signal,types,limit){
 const response=await fetch('/api/v1/'+path,{
  headers:{
   Authorization:'Bearer '+token,
   Accept:types.join(', ')
  },
  signal,
  cache:'no-store',
  credentials:'same-origin'
 });

 if(!response.ok){
  const e=new Error('素材读取失败');
  e.status=response.status;
  throw e;
 }

 const mime=(response.headers.get('Content-Type')||'')
  .split(';')[0].trim();

 if(!types.includes(mime)){
  throw Error('素材格式不正确');
 }

 const length=Number(
  response.headers.get('Content-Length')||0
 );

 if(length>limit){
  throw Error('素材超过允许大小');
 }

 const blob=await response.blob();

 if(!blob.size||blob.size>limit){
  throw Error('素材大小不正确');
 }

 return blob;
}

function VideoLibrary({
 open,onClose,onSelect,token,onExpired
}){
 const [rows,setRows]=useState([]);
 const [page,setPage]=useState(1);
 const [total,setTotal]=useState(0);
 const [selected,setSelected]=useState(null);
 const [localFile,setLocalFile]=useState(null);
 const [preview,setPreview]=useState('');
 const [previewFile,setPreviewFile]=useState(null);
 const [duration,setDuration]=useState(null);
 const [loading,setLoading]=useState(false);
 const [reading,setReading]=useState(false);
 const [error,setError]=useState('');
 const [revision,setRevision]=useState(0);

 const input=useRef(null);
 const readCtrl=useRef(null);

 const size=20;

 useEffect(()=>{
  if(!open)return;

  const ctrl=new AbortController();

  setLoading(true);
  setError('');

  api(
   'merchant/video-lifecycle?page='+page+
   '&page_size='+size,
   {token,signal:ctrl.signal}
  ).then(data=>{
   if(ctrl.signal.aborted)return;

   if(!Array.isArray(data?.items)){
    throw Error('素材列表格式异常');
   }

   setRows(data.items.filter(
    row=>String(row.asset_uploaded)==='1'
   ));

   const count=Number(data.total);

   setTotal(
    Number.isFinite(count)&&count>=0
     ?count:0
   );

  }).catch(e=>{
   if(ctrl.signal.aborted)return;

   if(e.status===401)onExpired?.();
   else setError('视频素材列表读取失败，请刷新');

  }).finally(()=>{
   if(!ctrl.signal.aborted)setLoading(false);
  });

  return()=>ctrl.abort();

 },[open,page,revision,token,onExpired]);

 useEffect(()=>{
  setPreview('');
  setDuration(null);

  if(!previewFile)return;

  const url=URL.createObjectURL(previewFile);

  setPreview(url);

  return()=>URL.revokeObjectURL(url);

 },[previewFile]);

 useEffect(()=>{
  return()=>readCtrl.current?.abort();
 },[]);

 function chooseLocal(file){
  if(!validVideo(file)){
   setError('请选择64MB以内的MP4或WebM视频');
   return;
  }

  readCtrl.current?.abort();
  setReading(false);
  setError('');
  setLocalFile(file);
  setSelected('local');
  setPreviewFile(file);
 }

 async function chooseExisting(row){
  readCtrl.current?.abort();

  const ctrl=new AbortController();
  readCtrl.current=ctrl;

  setSelected(String(row.id));
  setPreviewFile(null);
  setReading(true);
  setError('');

  try{
   const blob=await readMedia(
    'merchant/video-media/preview?'+
    new URLSearchParams({
     version_id:String(row.id)
    }),
    token,ctrl.signal,
    ['video/mp4','video/webm'],
    MAX_VIDEO
   );

   if(ctrl.signal.aborted)return;

   const extension=blob.type==='video/webm'
    ?'webm':'mp4';

   setPreviewFile(new File(
    [blob],
    'video-'+row.id+'.'+extension,
    {type:blob.type}
   ));

  }catch(e){
   if(ctrl.signal.aborted)return;

   if(e.status===401)onExpired?.();
   else setError('该视频素材暂时无法读取');

  }finally{
   if(!ctrl.signal.aborted)setReading(false);
  }
 }

 function confirm(){
  if(reading||!validVideo(previewFile))return;
  onSelect(previewFile);
 }

 return <Modal
  open={open}
  title="选择视频素材"
  width={960}
  footer={null}
  maskClosable={false}
  onCancel={onClose}
  className="ve-image-library"
  destroyOnHidden
  centered={true}>
  <div className="ve-library-layout">
   <aside className="ve-library-sidebar">
    <div className="ve-library-folder">
     全部视频素材
    </div>
    <p>当前商家素材</p>
    <p>私有视频存储</p>
   </aside>

   <main className="ve-library-main">
    <Space wrap className="ve-library-toolbar">
     <Button
      type="primary"
      htmlType="button"
      disabled={reading||!previewFile}
      onClick={confirm}
     >
      使用选中视频
     </Button>

     <Button
      htmlType="button"
      disabled={reading}
      onClick={()=>input.current?.click()}
     >
      上传视频
     </Button>

     <Button
      htmlType="button"
      disabled={loading||reading}
      onClick={()=>setRevision(n=>n+1)}
     >
      刷新
     </Button>

     <span>已选 {previewFile?1:0}/1</span>
    </Space>

    <input
     ref={input}
     type="file"
     accept="video/mp4,video/webm,.mp4,.webm"
     hidden
     onChange={e=>{
      const file=e.target.files?.[0];
      e.target.value='';
      if(file)chooseLocal(file);
     }}
    />

    {error&&<Alert
     type="error"
     showIcon
     message={error}
     style={{marginBottom:12}}
    />}

    <Spin spinning={loading}>
     {(rows.length>0||localFile)?
      <div className="ve-library-grid">

       {localFile&&<button
        type="button"
        className={
         've-library-tile'+
         (selected==='local'?' is-selected':'')
        }
        aria-pressed={selected==='local'}
        onClick={()=>chooseLocal(localFile)}
       >
        <div className="ve-library-thumb">
         <VideoCameraOutlined
          style={{fontSize:30,color:'#1677ff'}}
         />
        </div>

        <span className="ve-library-caption">
         {fileName(localFile)}
        </span>

        <small>
         待保存 · {formatSize(localFile.size)}
        </small>
       </button>}

       {rows.map(row=><button
        key={row.id}
        type="button"
        className={
         've-library-tile'+
         (selected===String(row.id)
          ?' is-selected':'')
        }
        aria-pressed={selected===String(row.id)}
        disabled={reading}
        onClick={()=>chooseExisting(row)}
       >
        <div className="ve-library-thumb">
         <VideoCameraOutlined
          style={{fontSize:30,color:'#595959'}}
         />
        </div>

        <span className="ve-library-caption">
         {row.title||'视频素材'}
        </span>

        <small>
         {selected===String(row.id)
          ?'已选中':'点击预览'}
        </small>
       </button>)}
      </div>:
      !loading&&<Empty
       description="暂无已保存视频素材，请上传视频"
      />}
    </Spin>

    {reading&&<div style={{padding:16}}>
     <Spin size="small"/> 正在读取视频素材
    </div>}

    {preview&&<div style={{
     marginTop:16,
     padding:12,
     border:'1px solid #e8e8e8',
     borderRadius:6
    }}>
     <video
      key={preview}
      src={preview}
      controls
      playsInline
      preload="metadata"
      onLoadedMetadata={e=>{
       const value=e.currentTarget.duration;
       setDuration(
        Number.isFinite(value)?value:null
       );
      }}
      style={{
       display:'block',
       width:'100%',
       maxWidth:480,
       aspectRatio:'16 / 9',
       background:'#111',
       objectFit:'contain'
      }}
     />

     <div style={{
      marginTop:8,
      color:'#595959',
      overflowWrap:'anywhere'
     }}>
      {previewFile?.name}
      {' · '}
      {formatSize(previewFile?.size)}
      {duration!==null&&
       ' · '+Math.floor(duration/60)+':'+
       String(Math.floor(duration%60))
        .padStart(2,'0')}
     </div>
    </div>}

    <div className="ve-library-pagination">
     <Pagination
      current={page}
      pageSize={size}
      total={total}
      showSizeChanger={false}
      disabled={loading||reading}
      onChange={value=>setPage(value)}
     />
    </div>

    <p style={{
     fontSize:12,
     color:'#8c8c8c'
    }}>
     支持 MP4、WebM，最大64MB。
     新选择的视频随草稿保存上传，
     不会自动提交审核或发布。
    </p>
   </main>
  </div>
 </Modal>;
}

export function VideoMaterialInput({
 accept='',disabled=false,onChange,
 token,onExpired,...props
}){
 const [open,setOpen]=useState(false);
 const [reading,setReading]=useState(false);
 const [error,setError]=useState('');
 const [name,setName]=useState('');

 const ctrl=useRef(null);
 const image=accept.includes('image/');

 useEffect(()=>{
  return()=>ctrl.current?.abort();
 },[]);

 function apply(file){
  // 保留原有表单文件校验和保存流程。
  onChange?.({
   target:{
    files:[file],
    value:''
   }
  });

  setName(file.name);
  setOpen(false);
 }

 async function chooseImage(keys){
  if(reading||!Array.isArray(keys)||keys.length!==1){
   return;
  }

  const key=keys[0];

  if(!/^catalog-images\/[a-f0-9]{32}\.(jpg|png)$/.test(key)){
   setError('图片素材编号不正确');
   return;
  }

  const controller=new AbortController();
  ctrl.current=controller;

  setReading(true);
  setError('');

  try{
   const blob=await readMedia(
    'merchant/products/v2/images/content?'+
    new URLSearchParams({object_key:key}),
    token,controller.signal,
    ['image/jpeg','image/png'],
    2*1024*1024
   );

   if(controller.signal.aborted)return;

   apply(new File(
    [blob],
    key.split('/').pop(),
    {type:blob.type}
   ));

  }catch(e){
   if(controller.signal.aborted)return;

   if(e.status===401)onExpired?.();
   else setError('图片素材读取失败，请重试');

  }finally{
   if(!controller.signal.aborted)setReading(false);
  }
 }

 return <>
  <Space wrap>
   <Button
    type="default"
    htmlType="button"
    disabled={disabled||reading}
    loading={reading}
    aria-label={props['aria-label']||
     (image?'选择视频封面':'选择视频素材')}
    onClick={()=>{
     setError('');
     setOpen(true);
    }}
   >
    {image?(name?'更换封面':'选择封面'):(name?'更换视频':'选择视频')}
   </Button>

   {name&&<span style={{
    color:'#595959',
    overflowWrap:'anywhere'
   }}>{image?'已选择封面':'已选择视频'}</span>}
  </Space>

  {error&&<Alert
   type="error"
   showIcon
   message={error}
   style={{marginTop:8}}
  />}

  {open&&image&&<ImageLibraryPicker
   open={true}
   portal="merchant"
   token={token}
   onExpired={onExpired}
   max={1}
   onClose={()=>{
    if(!reading)setOpen(false);
   }}
   onSelect={chooseImage}
  />}

  {open&&!image&&<VideoLibrary
   open={true}
   token={token}
   onExpired={onExpired}
   onClose={()=>setOpen(false)}
   onSelect={apply}
  />}
 </>;
}
