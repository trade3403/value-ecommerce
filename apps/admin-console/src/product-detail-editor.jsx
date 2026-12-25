import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Tooltip} from 'antd';
import {
    BoldOutlined,
    ItalicOutlined,
    UnderlineOutlined,
    AlignLeftOutlined,
    AlignCenterOutlined,
    AlignRightOutlined,
    UnorderedListOutlined,
    OrderedListOutlined,
    UndoOutlined,
    RedoOutlined,
    PictureOutlined,
    UploadOutlined,
    MobileOutlined
} from '@ant-design/icons';
import {ApiError} from './api.mjs';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import {uploadedKey} from './product-media.mjs';
import {detailRowsFromHtml,serializeDetailRoot} from './product-detail-html.mjs';

const errorText=e=>e.status===403?'没有图片权限':e.status===404?'图片不存在或不属于当前商家':e.status===409?'图片数量已达上限':e.status===422?'请上传 2MB 以内的 JPG 或 PNG 图片':e.status===503?'图片服务暂不可用':'上传失败，请重试';

async function binary(path,{token,signal,file}){
 const headers={Authorization:'Bearer '+token,Accept:file?'application/json':'image/png, image/jpeg'};
 if(file)headers['Content-Type']=file.type;
 const r=await fetch('/api/v1/'+path,{method:file?'POST':'GET',headers,body:file,signal,credentials:'same-origin',cache:'no-store'});
 if(!r.ok)throw new ApiError(r.status,'IMAGE_REQUEST_FAILED');
 if(file){const d=await r.json();if(!uploadedKey(d?.data?.object_key))throw Error('INVALID_UPLOAD_RESPONSE');return d.data;}
 const mime=r.headers.get('Content-Type');
 if(!['image/png','image/jpeg'].includes(mime))throw Error('INVALID_IMAGE_RESPONSE');
 const blob=await r.blob();
 if(!blob.size||blob.size>2097152)throw Error('INVALID_IMAGE_RESPONSE');
 return blob;
}

export function ProductDetailEditor({form,change,token,onExpired,disabled}){
 const merchant=form.merchant_public_id;
    const latest=useRef({form,change,disabled});
    latest.current={form,change,disabled};
    const uploadPending=useRef(false);
 const [libraryOpen,setLibraryOpen]=useState(false);
 const [libraryBusy,setLibraryBusy]=useState(false);
 const libraryRange=useRef(null);
 const libraryPending=useRef(false);
 const editor=useRef(null),file=useRef(null),urls=useRef(new Map()),active=useRef(true);
 const [error,setError]=useState(''),[notice,setNotice]=useState(''),[uploading,setUploading]=useState(false),[preview,setPreview]=useState(false);
 const locked=disabled||uploading||libraryBusy||!merchant;
 useEffect(()=>{active.current=true;return()=>{active.current=false;for(const url of urls.current.values())URL.revokeObjectURL(url);urls.current.clear();};},[]);
 async function showImages(){
  const root=editor.current;if(!root||!merchant)return;
  for(const img of root.querySelectorAll('img[data-object-key]')){
   const key=img.getAttribute('data-object-key');
   if(!uploadedKey(key))continue;
   if(urls.current.has(key)){img.src=urls.current.get(key);continue;}
   try{
    const blob=await binary('admin/products/v2/images/content?'+new URLSearchParams({merchant_public_id:merchant,object_key:key}),{token});
    if(!active.current)return;
    const url=URL.createObjectURL(blob);urls.current.set(key,url);img.src=url;
   }catch(e){if(e.status===401)onExpired();}
  }
 }
 useEffect(()=>{
  const root=editor.current;if(!root)return;
  const next=form.detailHtml||'';
  if(serializeDetailRoot(root)!==next){root.innerHTML=next;showImages();}
  else showImages();
 },[form.detailHtml,merchant,token]);
 function emit(){
  const root=editor.current;if(!root||locked)return;
  const html=serializeDetailRoot(root);
  if(html.length>20000){setError('商品详情过长，请删减后再保存');return;}
  change({...form,detailHtml:html});
 }
 function command(name,value){
  if(locked)return;
  editor.current?.focus();
  document.execCommand(name,false,value);
  emit();
 }

 function openLibrary(){
  if(locked||!editor.current)return;
  const sel=window.getSelection();

  libraryRange.current=
   sel&&sel.rangeCount&&
   editor.current.contains(sel.anchorNode)&&
   editor.current.contains(sel.focusNode)
    ?sel.getRangeAt(0).cloneRange():null;

  setLibraryOpen(true);
 }

 async function insertLibraryImages(keys){
  if(locked||libraryPending.current||
     !Array.isArray(keys)||!keys.length||
     keys.some(k=>!uploadedKey(k)))return;

  const root=editor.current;
  if(!root)return;

  const before=serializeDetailRoot(root);
  const existing=detailRowsFromHtml(before);
  const used=new Set(existing.map(x=>x.object_key));

  const selected=[...new Set(keys)].filter(k=>!used.has(k));

  if(existing.length+selected.length>50){
   setError('详情图片最多50张');
   return;
  }

  if(!selected.length){
   setError('所选图片已经存在于商品详情中');
   return;
  }

  libraryPending.current=true;
  setLibraryBusy(true);
  setError('');
  setNotice('');
  

  const prepared=[];
  const inserted=[];

  try{
   for(const key of selected){
    const blob=await binary(
     'admin/products/v2/images/content?'+
     new URLSearchParams({merchant_public_id:merchant,object_key:key}),
     {token}
    );

    if(!active.current)return;

    prepared.push({key,blob});
   }

   if(!active.current||editor.current!==root)return;

   if(serializeDetailRoot(root)!==before)
    throw Error('DETAIL_CHANGED');

   const range=libraryRange.current;

   const validRange=range&&
    root.contains(range.startContainer)&&
    root.contains(range.endContainer);

   if(validRange)range.collapse(false);

   for(const item of prepared){
    let url=urls.current.get(item.key);

    if(!url){
     url=URL.createObjectURL(item.blob);
     urls.current.set(item.key,url);
    }

    const img=document.createElement('img');
    img.setAttribute('data-object-key',item.key);
    img.alt='';
    img.src=url;

    if(validRange){
     range.insertNode(img);
     range.setStartAfter(img);
     range.collapse(true);
    }else{
     root.appendChild(img);
    }

    inserted.push(img);
   }

   const html=serializeDetailRoot(root);

   if(html.length>20000){
    throw Error('DETAIL_TOO_LONG');
   }

   
   change({...form,detailHtml:html});

   setLibraryOpen(false);
   setNotice('已插入 '+prepared.length+' 张素材图片');

  }catch(e){
   for(const node of inserted)node.remove();

   if(e.status===401)onExpired();
   else if(e.message==='DETAIL_TOO_LONG')
    setError('商品详情过长，请删减后再插入');
   else if(e.message==='DETAIL_CHANGED')
    setError('商品详情已变化，请重新选择插入位置');
   else setError('素材图片读取失败，请重试');

  }finally{
   libraryPending.current=false;
   

   if(active.current)setLibraryBusy(false);
  }
 }


 async function insertFiles(files){
   if(locked||uploadPending.current||!files.length)return;

   const root=editor.current;
   if(!root)return;

   const before=serializeDetailRoot(root);
   const current=detailRowsFromHtml(before);
   const prepared=[];
   const inserted=[];

   if(current.length+files.length>50){
     setError('详情图片最多50张');
     return;
   }

   if(files.some(item=>
      !['image/png','image/jpeg'].includes(item.type)||
      item.size<1||item.size>2097152
   )){
     setError('请上传2MB以内的JPG或PNG图片');
     return;
   }

   uploadPending.current=true;
   setUploading(true);
   setError('');
   setNotice('');

   try{
     for(const item of files){
       const result=await binary(
         'admin/products/v2/images/upload?'+
         new URLSearchParams({
           merchant_public_id:merchant
         }),
         {token,file:item}
       );

       if(!active.current)return;

       const blob=await binary(
         'admin/products/v2/images/content?'+
         new URLSearchParams({
           merchant_public_id:merchant,
           object_key:result.object_key
         }),
         {token}
       );

       if(!active.current)return;

       prepared.push({
         key:result.object_key,
         blob
       });
     }

     if(!active.current||editor.current!==root)return;

     if(latest.current.disabled||
        latest.current.form.merchant_public_id!==merchant||
        serializeDetailRoot(root)!==before){
       throw Error('DETAIL_CHANGED');
     }

     const used=new Set(
       current.map(x=>x.object_key)
     );

     for(const item of prepared){
       if(used.has(item.key))continue;

       let url=urls.current.get(item.key);

       if(!url){
         url=URL.createObjectURL(item.blob);
         urls.current.set(item.key,url);
       }

       const img=document.createElement('img');

       img.setAttribute('data-object-key',item.key);
       img.alt='';
       img.src=url;

       root.appendChild(img);
       inserted.push(img);
       used.add(item.key);
     }

     const html=serializeDetailRoot(root);

     if(html.length>20000){
       throw Error('DETAIL_TOO_LONG');
     }

     latest.current.change({
       ...latest.current.form,
       detailHtml:html
     });

     setNotice(inserted.length
       ?'已插入 '+inserted.length+' 张详情图片'
       :'所选图片已存在于详情中');

   }catch(e){
     for(const node of inserted)node.remove();

     if(!active.current)return;

     if(e.status===401)onExpired();
     else if(e.message==='DETAIL_CHANGED'){
       setError('商品详情或编辑状态已变化，请从素材库重新选择已上传图片');
     }else if(e.message==='DETAIL_TOO_LONG'){
       setError('商品详情过长，请删减后再插入');
     }else{
       setError(errorText(e));
     }

   }finally{
     uploadPending.current=false;
     if(active.current)setUploading(false);
   }
 }
 const previewHtml=(()=>{
   const root=editor.current;if(!root)return '';
   return serializeDetailRoot(root).replace(/<img data-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))" alt="([^"]*)">/g,(_,key,alt)=>{
    const src=urls.current.get(key);return src?'<img src="'+src+'" alt="'+alt+'">':'';
   });
  })();
 return <Card className="editor-v7-richtext v3-richtext" title="商品详情" id="catalog-detail">
  {!merchant?<p className="product-detail-note">请先选择所属商家，再编辑详情。</p>:<>
   <p className="product-detail-note">在这里写商品介绍，需要时插入图片。支持 JPG/PNG，单张不超过 2MB。</p>
   {error&&<Alert type="error" message={error} showIcon/>}{notice&&<Alert type="success" message={notice} showIcon/>}
   <div className="catalog-detail-toolbar" role="toolbar" aria-label="商品详情格式">
    <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('formatBlock','h2')}>标题</Button>
    <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('formatBlock','h3')}>小标题</Button>
    <Tooltip title="加粗"><Button htmlType="button" aria-label="加粗" icon={<BoldOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('bold')}/></Tooltip>
    <Tooltip title="斜体"><Button htmlType="button" aria-label="斜体" icon={<ItalicOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('italic')}/></Tooltip>
    <Tooltip title="下划线"><Button htmlType="button" aria-label="下划线" icon={<UnderlineOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('underline')}/></Tooltip>
    <label className="catalog-detail-color">颜色<input aria-label="详情文字颜色" type="color" disabled={locked} defaultValue="#222222" onChange={e=>command('foreColor',e.target.value)}/></label>
    <Tooltip title="左对齐"><Button htmlType="button" aria-label="左对齐" icon={<AlignLeftOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyLeft')}/></Tooltip>
    <Tooltip title="居中"><Button htmlType="button" aria-label="居中" icon={<AlignCenterOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyCenter')}/></Tooltip>
    <Tooltip title="右对齐"><Button htmlType="button" aria-label="右对齐" icon={<AlignRightOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyRight')}/></Tooltip>
    <Tooltip title="项目符号"><Button htmlType="button" aria-label="项目符号" icon={<UnorderedListOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('insertUnorderedList')}/></Tooltip>
    <Tooltip title="编号"><Button htmlType="button" aria-label="编号" icon={<OrderedListOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('insertOrderedList')}/></Tooltip>
    <Tooltip title="撤销"><Button htmlType="button" aria-label="撤销" icon={<UndoOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('undo')}/></Tooltip>
    <Tooltip title="恢复"><Button htmlType="button" aria-label="恢复" icon={<RedoOutlined/>} disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('redo')}/></Tooltip>
    <input ref={file} className="catalog-image-file" type="file" accept="image/jpeg,image/png" multiple aria-label="插入详情图片" tabIndex={-1} disabled={locked} onChange={e=>{const files=[...(e.target.files||[])];e.target.value='';if(files.length)insertFiles(files);}}/>
    <Button htmlType="button"
     disabled={locked}
     onMouseDown={e=>e.preventDefault()}
     icon={<PictureOutlined/>} onClick={openLibrary}>素材库选图</Button>
    <Button htmlType="button" disabled={locked}
     icon={<UploadOutlined/>} onClick={()=>file.current?.click()}>上传图片</Button>
    <Button htmlType="button" disabled={!merchant} icon={<MobileOutlined/>} onClick={()=>setPreview(v=>!v)}>{preview?'关闭手机预览':'手机预览'}</Button>
   </div>
   <div ref={editor} className="catalog-detail-body" data-placeholder="请输入商品详情，支持文字排版及图片插入…" role="textbox" aria-label="商品详情" aria-multiline="true" contentEditable={!locked} suppressContentEditableWarning onInput={emit} onBlur={emit} onPaste={e=>{e.preventDefault();document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));emit();}}/>
   <div className="v3-richtext-footer">
      <span>支持 JPG / PNG，单张不超过 2MB</span>
      <span>
        图片 {detailRowsFromHtml(form.detailHtml||'').length}/50
        {' · '}
        HTML长度 {(form.detailHtml||'').length}/20000
      </span>
    </div>
    {preview&&<div className="catalog-detail-phone" aria-label="手机预览"><div className="catalog-detail-phone-body" dangerouslySetInnerHTML={{__html:previewHtml}}/></div>}
  </>}
 
 {libraryOpen&&<ImageLibraryPicker
  open={true}
  portal="admin"
  merchant={merchant}
  token={token}
  onExpired={onExpired}
  max={Math.max(1,50-detailRowsFromHtml(form.detailHtml||'').length)}
  excluded={detailRowsFromHtml(form.detailHtml||'').map(x=>x.object_key)}
  onClose={()=>{if(!libraryPending.current)setLibraryOpen(false);}}
  onSelect={insertLibraryImages}
 />}
</Card>;
}
