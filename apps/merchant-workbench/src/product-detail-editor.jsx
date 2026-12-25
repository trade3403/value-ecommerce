import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card} from 'antd';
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

export function ProductDetailEditor({form,change,token,onExpired,disabled,onUploadBusy}){
 const merchant=form.merchant_public_id;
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
    const blob=await binary('merchant/products/v2/images/content?'+new URLSearchParams({object_key:key}),{token});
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
  onUploadBusy?.(true);

  const prepared=[];
  const inserted=[];

  try{
   for(const key of selected){
    const blob=await binary(
     'merchant/products/v2/images/content?'+
     new URLSearchParams({object_key:key}),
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

   onUploadBusy?.(false);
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
   onUploadBusy?.(false);

   if(active.current)setLibraryBusy(false);
  }
 }

 async function insertFiles(files){
  if(locked||!files.length)return;
  setUploading(true);onUploadBusy?.(true);setError('');setNotice('');
  try{
   const current=detailRowsFromHtml(serializeDetailRoot(editor.current));
   for(const item of files){
    if(current.length>=50){setError('详情图片最多 50 张');break;}
    if(!['image/png','image/jpeg'].includes(item.type)||item.size<1||item.size>2097152){setError('请上传 2MB 以内的 JPG 或 PNG 图片');break;}
    const result=await binary('merchant/products/v2/images/upload',{token,file:item});
    if(!active.current)return;
    const blob=await binary('merchant/products/v2/images/content?'+new URLSearchParams({object_key:result.object_key}),{token});
    const url=URL.createObjectURL(blob);urls.current.set(result.object_key,url);
    editor.current?.focus();
    const img=document.createElement('img');
    img.setAttribute('data-object-key',result.object_key);img.alt='';img.src=url;
    const sel=window.getSelection();
    if(sel&&sel.rangeCount&&editor.current?.contains(sel.anchorNode)){const range=sel.getRangeAt(0);range.deleteContents();range.insertNode(img);range.setStartAfter(img);range.collapse(true);sel.removeAllRanges();sel.addRange(range);}
    else editor.current?.appendChild(img);
    current.push({object_key:result.object_key,alt_text:null});
   }
   emit();
   setNotice('详情图片已插入');
  }catch(e){if(e.status===401)onExpired();else setError(errorText(e));}
  finally{onUploadBusy?.(false);if(active.current)setUploading(false);}
  if(active.current){
   const html=serializeDetailRoot(editor.current);
   if(html.length>20000)setError('商品详情过长，请删减后再保存');
   else change({...form,detailHtml:html});
  }
 }
 const previewHtml=(()=>{
  const root=editor.current;if(!root)return '';
  return serializeDetailRoot(root).replace(/<img data-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))" alt="([^"]*)">/g,(_,key,alt)=>{
   const src=urls.current.get(key);return src?'<img src="'+src+'" alt="'+alt+'">':'';
  });
 })();
 return <Card className="editor-v7-richtext" title="商品详情" id="catalog-detail">
  <p className="product-detail-note">在这里写商品介绍，需要时插入图片。支持 JPG/PNG，单张不超过 2MB。</p>
  {error&&<Alert type="error" message={error} showIcon/>}{notice&&<Alert type="success" message={notice} showIcon/>}
  <div className="catalog-detail-toolbar" role="toolbar" aria-label="商品详情格式">
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('formatBlock','h2')}>标题</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('formatBlock','h3')}>小标题</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('bold')}>加粗</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('italic')}>斜体</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('underline')}>下划线</Button>
   <label className="catalog-detail-color">颜色<input aria-label="详情文字颜色" type="color" disabled={locked} defaultValue="#222222" onChange={e=>command('foreColor',e.target.value)}/></label>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyLeft')}>左对齐</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyCenter')}>居中</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('justifyRight')}>右对齐</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('insertUnorderedList')}>项目符号</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('insertOrderedList')}>编号</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('undo')}>撤销</Button>
   <Button htmlType="button" disabled={locked} onMouseDown={e=>e.preventDefault()} onClick={()=>command('redo')}>恢复</Button>
   <input ref={file} className="catalog-image-file" type="file" accept="image/jpeg,image/png" multiple aria-label="插入详情图片" tabIndex={-1} disabled={locked} onChange={e=>{const files=[...(e.target.files||[])];e.target.value='';if(files.length)insertFiles(files);}}/>
   <Button htmlType="button"
     disabled={locked}
     onMouseDown={e=>e.preventDefault()}
     onClick={openLibrary}>素材库选图</Button>
    <Button htmlType="button" disabled={locked}
     onClick={()=>file.current?.click()}>直接上传图片</Button>
   <Button htmlType="button" onClick={()=>setPreview(v=>!v)}>{preview?'关闭手机预览':'手机预览'}</Button>
  </div>
  <div ref={editor} className="catalog-detail-body" role="textbox" aria-label="商品详情" aria-multiline="true" contentEditable={!locked} suppressContentEditableWarning onInput={emit} onBlur={emit} onPaste={e=>{e.preventDefault();document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));emit();}}/>
  {preview&&<div className="catalog-detail-phone" aria-label="手机预览"><div className="catalog-detail-phone-body" dangerouslySetInnerHTML={{__html:previewHtml}}/></div>}
 
 {libraryOpen&&<ImageLibraryPicker
  open={true}
  portal="merchant"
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
