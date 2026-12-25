import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Space} from 'antd';
import {ApiError} from './api.mjs';
import {ImageLibraryPicker} from './image-library-picker.jsx';
import {emptyMedia,uploadedKey,moveImage} from './product-media.mjs';
const root='admin/products/v2/images';
const query=(merchant,key)=>'?'+new URLSearchParams({merchant_public_id:merchant,...(key?{object_key:key}:{})});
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
function Preview({merchant,product,token,objectKey,onExpired,cover}){
 const [url,setUrl]=useState(''),[error,setError]=useState('');
 useEffect(()=>{
  const c=new AbortController();let local='';setUrl('');setError('');
  const legacy=typeof objectKey==='string'&&/^demo-products\/[a-z0-9-]{1,80}\.jpg$/.test(objectKey)&&!!product;
  if(merchant&&(uploadedKey(objectKey)||legacy))binary(root+'/content'+query(merchant,objectKey)+(legacy?'&'+new URLSearchParams({product_id:product}):''),{token,signal:c.signal}).then(blob=>{
   if(c.signal.aborted)return;local=URL.createObjectURL(blob);setUrl(local);
  }).catch(e=>{if(c.signal.aborted)return;if(e.status===401)onExpired();else setError(errorText(e));});
  return()=>{c.abort();if(local)URL.revokeObjectURL(local);};
 },[merchant,product,token,objectKey,onExpired]);
 return <div className="catalog-image-preview" aria-live="polite">{!objectKey?<span>未上传</span>:!uploadedKey(objectKey)&&!(product&&/^demo-products\/[a-z0-9-]{1,80}\.jpg$/.test(objectKey))?<span>图片无法预览</span>:error?<span role="alert">{error}</span>:url?<img data-testid={cover?'catalog-image-preview':undefined} data-object-key={objectKey} src={url} alt="商品图片预览" onError={()=>setError('图片解码失败')}/>:<span>正在读取图片</span>}</div>;
}
function PickButton({label,disabled,multiple,onFiles}){
 const input=useRef(null);
 return <>
  <input ref={input} className="catalog-image-file" type="file" accept="image/jpeg,image/png" multiple={!!multiple} aria-label={label} tabIndex={-1} disabled={disabled} onChange={e=>{const files=[...(e.target.files||[])];e.target.value='';if(files.length)onFiles(files);}}/>
  <Button htmlType="button" disabled={disabled} onClick={()=>input.current?.click()}>{label}</Button>
 </>;
}
export function ProductMedia({form,change,token,onExpired,disabled,canEnable,parts='all'}){
 const merchant=form.merchant_public_id,m=form.mediaForm;
 const [library,setLibrary]=useState(null);
 const [error,setError]=useState(''),[notice,setNotice]=useState(''),[uploading,setUploading]=useState(false);
 const uploadCtrl=useRef(null),active=useRef(true),formRef=useRef(form);
const latestMedia=useRef({merchant,disabled,change});
latestMedia.current={merchant,disabled,change};
function canApplyUpload(){
    return active.current&&
      !latestMedia.current.disabled&&
      latestMedia.current.merchant===merchant&&
      formRef.current.merchant_public_id===merchant&&
      !!formRef.current.mediaForm;
}

 formRef.current=form;
 useEffect(()=>{active.current=true;return()=>{active.current=false;uploadCtrl.current?.abort();};},[]);
 useEffect(()=>{if(parts==='sku'||m||!canEnable||!merchant)return;change({...formRef.current,mediaForm:emptyMedia()});},[!!m,canEnable,merchant,parts]);
 const locked=disabled||uploading||!merchant;
 async function uploadFiles(files){
if(files.some(file=>
    !['image/png','image/jpeg'].includes(file.type)||
    file.size<1||file.size>2097152
)){
    setError('请上传2MB以内的JPG或PNG图片');
    return [];
}

  if(locked||uploadCtrl.current)return [];
  const keys=[];
  const c=new AbortController();uploadCtrl.current=c;setUploading(true);setNotice('');setError('');
  try{
   for(const file of files){
    if(!['image/png','image/jpeg'].includes(file.type)||file.size<1||file.size>2097152){setError('请上传 2MB 以内的 JPG 或 PNG 图片');break;}
    const result=await binary(root+'/upload'+query(merchant),{token,file,signal:c.signal});
    if(!active.current||c.signal.aborted)return keys;
    keys.push(result.object_key);
   }
   if(keys.length)setNotice(keys.length===1?'图片已上传':'已上传 '+keys.length+' 张图片');
  }catch(e){if(!active.current||c.signal.aborted)return keys;if(e.status===401)onExpired();else setError(errorText(e));}
  finally{uploadCtrl.current=null;if(active.current)setUploading(false);}
  return keys;
 }
 function current(){return formRef.current;}
 
async function setCover(files){
    const original=current().mediaForm?.cover_key;
    const keys=await uploadFiles(files.slice(0,1));
    if(!keys[0])return;

    if(!canApplyUpload()||
       current().mediaForm.cover_key!==original){
        if(active.current)setError(
          '主图或编辑状态已变化，请从素材库重新选择'
        );
        return;
    }

    const f=current();
    latestMedia.current.change({
        ...f,
        mediaForm:{...f.mediaForm,cover_key:keys[0]}
    });
}

 
async function addList(kind,limit,files){
    const rows=current().mediaForm[kind];
    const room=limit-rows.length;

    if(room<=0||files.length>room){
        setError('所选图片超过剩余可上传数量');
        return;
    }

    const keys=await uploadFiles(files);
    if(!keys.length)return;

    if(!canApplyUpload()){
        if(active.current)setError(
          '编辑状态已变化，请从素材库重新选择'
        );
        return;
    }

    const f=current();
    const next=[...f.mediaForm[kind]];

    for(const key of keys){
        if(next.length<limit&&
           !next.some(row=>row.object_key===key)){
            next.push({object_key:key,alt_text:''});
        }
    }

    latestMedia.current.change({
        ...f,
        mediaForm:{...f.mediaForm,[kind]:next}
    });
}

 
async function setSku(index,files){
    const original=current().skus[index];
    if(!original)return;

    const keys=await uploadFiles(files.slice(0,1));
    if(!keys[0])return;

    if(!canApplyUpload()||
       current().skus[index]!==original){
        if(active.current)setError(
          'SKU已变化，请从素材库重新选择图片'
        );
        return;
    }

    const f=current();

    latestMedia.current.change({
        ...f,
        skus:f.skus.map((row,n)=>
            n===index?{...row,imageKey:keys[0]}:row
        )
    });
}


 function applyLibrary(keys){
  if(!library||locked||!Array.isArray(keys)||!keys.length||
     keys.some(k=>!uploadedKey(k)))return;

  const f=current();

  if(!f.mediaForm)return;

  if(library.kind==='cover'){
   change({...f,mediaForm:{
    ...f.mediaForm,cover_key:keys[0]
   }});
  }else if(library.kind==='sku'){
   const index=library.index;
   if(!f.skus[index])return;

   change({...f,skus:f.skus.map(
    (row,n)=>n===index?{...row,imageKey:keys[0]}:row
   )});
  }else if(library.kind==='gallery'||library.kind==='detail'){
   const kind=library.kind;
   const limit=kind==='gallery'?20:50;
   const next=[...f.mediaForm[kind]];

   for(const key of keys){
    if(next.length<limit&&
       !next.some(row=>row.object_key===key)){
     next.push({object_key:key,alt_text:''});
    }
   }

   change({...f,mediaForm:{
    ...f.mediaForm,[kind]:next
   }});
  }

  setLibrary(null);
 }

 function list(kind,label,limit){
  const rows=m[kind];
  return <div className="editor-media-row"><span className="editor-label">{label}</span><div className="editor-skus"><div className="editor-sku-head"><span className="product-detail-note">{rows.length}/{limit}</span><Button htmlType="button"
    disabled={locked||rows.length>=limit}
    onClick={()=>setLibrary({
     kind,max:limit-rows.length,
     excluded:rows.map(row=>row.object_key)
    })}>选择{label}</Button>
<PickButton
  label={'直接上传'+label}
  disabled={locked||rows.length>=limit}
  multiple
  onFiles={files=>addList(kind,limit,files)}
/>
</div>
  <div className="catalog-image-grid">{rows.map((row,i)=><div className="catalog-image-tile" key={row.object_key}>
   <Preview merchant={merchant} product={form.product_id} token={token} objectKey={row.object_key} onExpired={onExpired}/>
   <Space wrap>
    <Button htmlType="button" disabled={locked||i===0} aria-label={'上移'+label+' '+(i+1)} onClick={()=>change({...form,mediaForm:{...m,[kind]:moveImage(rows,i,-1)}})}>上移</Button>
    <Button htmlType="button" disabled={locked||i===rows.length-1} aria-label={'下移'+label+' '+(i+1)} onClick={()=>change({...form,mediaForm:{...m,[kind]:moveImage(rows,i,1)}})}>下移</Button>
    <Button htmlType="button" disabled={locked} aria-label={'移除'+label+' '+(i+1)} onClick={()=>change({...form,mediaForm:{...m,[kind]:rows.filter((_,n)=>n!==i)}})}>移除</Button>
   </Space>
   <label className="editor-field">{label} {i+1} 替代文字<input aria-label={label+' '+(i+1)+' 替代文字'} value={row.alt_text??''} maxLength={255} disabled={locked} onChange={e=>change({...form,mediaForm:{...m,[kind]:rows.map((x,n)=>n===i?{...x,alt_text:e.target.value}:x)}})}/></label>
  </div>)}</div>
  </div></div>;
 }
 const showBasic=parts!=='sku',showSku=parts!=='basic';
 return <div className="editor-media editor-v7-media v3-product-media">
 {!merchant?<p className="product-detail-note">请先选择所属商家，再上传图片。</p>:!m?<p className="product-detail-note">{canEnable?'正在准备图片上传。':'已有正式商品的历史图片尚未预填，暂不开放此草稿图片编辑，以免覆盖原关联。'}</p>:<>
 {error&&<Alert type="error" message={error} showIcon/>}{notice&&<Alert type="success" message={notice} showIcon/>}
 {showBasic&&<div className="editor-cover-row">
  <span className="editor-label">商品封面图</span>
  <div className="catalog-image-tile catalog-cover-tile">
   <Preview merchant={merchant} product={form.product_id} token={token} objectKey={m.cover_key} onExpired={onExpired} cover/>
   <Space wrap>
    <Button htmlType="button" disabled={locked}
     onClick={()=>setLibrary({kind:'cover',max:1})}>
     {m.cover_key?'更换主图':'选择主图'}
    </Button>
<PickButton
  label="直接上传主图"
  disabled={locked}
  onFiles={setCover}
/>

    {m.cover_key&&<Button htmlType="button" disabled={locked} aria-label="移除主图" onClick={()=>change({...form,mediaForm:{...m,cover_key:''}})}>移除</Button>}
   </Space>
   <p className="product-detail-note">建议尺寸 800×800，支持 JPG/PNG，单张不超过 2MB，最多 1 张。</p>
  </div>
 </div>}
 {showBasic&&list('gallery','轮播图',20)}
 {showSku&&<div className="editor-skus"><strong>SKU 图片</strong><div className="catalog-image-grid">{form.skus.map((s,i)=><div className="catalog-image-tile" key={i}>
  <span>SKU {i+1}{s.sku_code?' · '+s.sku_code:''}</span>
  <Preview merchant={merchant} product={form.product_id} token={token} objectKey={s.imageKey} onExpired={onExpired}/>
  <Space wrap>
   <Button htmlType="button" disabled={locked}
     onClick={()=>setLibrary({kind:'sku',index:i,max:1})}>
     {s.imageKey?'更换图片':'选择图片'}
    </Button>
<PickButton
  label={'上传SKU '+(i+1)+' 图片'}
  disabled={locked}
  onFiles={files=>setSku(i,files)}
/>

   {s.imageKey&&<Button htmlType="button" disabled={locked} aria-label={'移除SKU '+(i+1)+' 图片'} onClick={()=>change({...form,skus:form.skus.map((x,n)=>n===i?{...x,imageKey:''}:x)})}>移除</Button>}
  </Space>
 </div>)}</div></div>}
 </>}

 {library&&merchant&&<ImageLibraryPicker
  open={true}
  portal="admin"
  merchant={merchant}
  token={token}
  onExpired={onExpired}
  max={library.max}
  excluded={library.excluded||[]}
  onClose={()=>setLibrary(null)}
  onSelect={applyLibrary}
 />}
 </div>;
}
