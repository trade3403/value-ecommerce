import RewardCampaignEditor from './reward-campaign-editor.jsx';
import RewardCampaignFundingPanel from './reward-campaign-funding.jsx';
import {
 VideoCategorySelect,useVideoCategories
} from './video-category-select.jsx';
import {businessDialog} from "./business-dialog.mjs";
import {VideoMaterialInput} from './video-material-picker.jsx';
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Descriptions,Empty,Input,Select,Progress,Space,Spin,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {parseVideoRoute,videoRoute} from './video-route.mjs';
import {mappedLabel} from './display-labels.mjs';

const labels={draft:'草稿',published:'已发布',unpublished:'已下架',pending_review:'待审核',approved:'已通过',rejected:'已拒绝',not_requested:'未申请审核'};
const label=v=>labels[v]??mappedLabel(v,'其他状态');
const messageFor=e=>{
 if(e.status===401)return '登录凭据错误或会话已失效';
 if(e.status===403)return '没有访问权限';
 if(e.status===404)return '视频版本不存在或不可见';
 if(e.status===409)return '当前状态不允许该操作';
 if(e.status===422)return '请核对输入信息';
 if(e.status===503){
  if(e.message==='MEDIA_UPLOAD_DISABLED')return '视频上传未开放';
  if(e.message==='VIDEO_OPERATION_DISABLED')return '视频审核提交未开放';
  return '视频服务暂不可用';
 }
 return '服务暂不可用，请稍后重试';
};

async function sha256Hex(file){
 const hash=await crypto.subtle.digest('SHA-256',await file.arrayBuffer());
 return [...new Uint8Array(hash)].map(b=>b.toString(16).padStart(2,'0')).join('');
}


function VideoCreate({token,onExpired,onDirty,onBusy,onBack,onCreated}){
 const [title,setTitle]=useState('');
 // VE_VIDEO_CATEGORY_FORM
 const [categoryId,setCategoryId]=useState('');
 const [videoPurpose,setVideoPurpose]=useState('ordinary');

 const categoryCatalog=useVideoCategories(token,onExpired);

 const sourceVersion=useRef(
   new URLSearchParams(
     location.hash.split('?')[1]||''
   ).get('source_version_id')||''
 ).current;

 const [sourceInfo,setSourceInfo]=useState(null);

 useEffect(()=>{
   if(!sourceVersion)return;

   const ctrl=new AbortController();

   api(
     'merchant/video-lifecycle?version_id='+
     encodeURIComponent(sourceVersion),
     {token,signal:ctrl.signal}
   ).then(result=>{
     if(ctrl.signal.aborted)return;

     const item=result.item;

     if(!item||item.review_state!=='rejected'){
       setError('该视频当前不能重新提审');
       return;
     }

     setSourceInfo(item);
     setVideoPurpose(item.video_purpose||'ordinary');
     setCategoryId(previous=>
       previous||String(item.category_id||'')
     );

     setTitle(previous=>previous||item.title||'');
     setDescription(previous=>
       previous||item.description||''
     );

   }).catch(e=>{
     if(ctrl.signal.aborted)return;
     setError(messageFor(e));
     if(e.status===401)onExpired();
   });

   return()=>ctrl.abort();

 },[sourceVersion,token,onExpired]);


 const [description,setDescription]=useState('');
 const [cover,setCover]=useState(null);
 const [coverPreview,setCoverPreview]=useState('');
 const [videoPreview,setVideoPreview]=useState('');

 const [file,setFile]=useState(null);
 const [products,setProducts]=useState([]);
 const [options,setOptions]=useState([]);
 const [page,setPage]=useState(1);
 const [total,setTotal]=useState(0);
 const [productError,setProductError]=useState('');
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [progress,setProgress]=useState(0);
 const [stage,setStage]=useState('');
 const [draft,setDraft]=useState(null);
 const lock=useRef(false);

 useEffect(()=>{
   if(!file){
     setVideoPreview('');
     return;
   }

   const url=URL.createObjectURL(file);
   setVideoPreview(url);

   return()=>URL.revokeObjectURL(url);
 },[file]);

 useEffect(()=>{
   if(!cover){
     setCoverPreview('');
     return;
   }

   const url=URL.createObjectURL(cover);
   setCoverPreview(url);

   return()=>URL.revokeObjectURL(url);
 },[cover]);

 function chooseCover(e){
   const f=e.target.files?.[0];

   setError('');

   if(!f)return;

   if(!['image/jpeg','image/png','image/webp'].includes(f.type)
      ||f.size<1||f.size>5*1024*1024){
     setError('请选择5MB以内的JPG、PNG或WebP封面');
     e.target.value='';
     return;
   }

   setCover(f);
 }

 async function saveMetadata(id){
   const form=new FormData();

   form.append('version_id',id);
   form.append('category_id',categoryId);
    form.append('video_purpose',videoPurpose);
   form.append('description',description.trim());

   if(cover){
     form.append('cover',cover,cover.name);
   }

   const response=await fetch(
     '/api/v1/merchant/video-drafts/metadata',
     {
       method:'POST',
       headers:{
         Accept:'application/json',
         Authorization:'Bearer '+token
       },
       body:form,
       cache:'no-store',
       credentials:'same-origin'
     }
   );

   const payload=await response.json().catch(()=>null);

   if(!response.ok||!payload?.data){
     const e=new Error(payload?.code||'METADATA_FAILED');
     e.status=response.status;
     throw e;
   }

   if(payload.data.video_purpose!==videoPurpose
        ||String(payload.data.category_id)!==categoryId
       ||payload.data.description!==description.trim()
      ||(cover&&payload.data.cover_saved!==true)){
     throw new Error('METADATA_NOT_CONFIRMED');
   }

   return payload.data;
 }

 const key=useRef('');


 useEffect(()=>{
   onBusy?.(busy);
   return()=>onBusy?.(false);
 },[busy,onBusy]);

 useEffect(()=>{
   const ctrl=new AbortController();

   setProductError('');

   api('merchant/products?page='+page+'&page_size=50',
       {token,signal:ctrl.signal})
   .then(d=>{
     if(ctrl.signal.aborted)return;

     if(!Array.isArray(d.items)){
       throw new Error('INVALID_PRODUCT_LIST');
     }

     setOptions(d.items.map(p=>({
       value:String(p.id),
       label:p.name+'（'+p.id+'）'
     })));

     setTotal(Number(d.total)||0);
   })
   .catch(e=>{
     if(ctrl.signal.aborted)return;
     setProductError('商品列表加载失败');
     if(e.status===401)onExpired();
   });

   return()=>ctrl.abort();
 },[token,page,onExpired]);

 useEffect(()=>{
   onDirty?.(!!title||!!file||!!description||!!cover||!!categoryId||busy);
   return()=>onDirty?.(false);
 },[title,file,description,cover,categoryId,busy,onDirty]);

 function choose(e){
   const f=e.target.files?.[0];

   setError('');

   if(!f)return;

   if(f.size<1||f.size>64*1024*1024){
     setError('请选择64MB以内的视频文件');
     e.target.value='';
     return;
   }

   if(!/\.(mp4|webm)$/i.test(f.name)){
     setError('仅支持MP4或WebM文件');
     e.target.value='';
     return;
   }

   setFile(f);
 }

 function uploadFile(id,sha){
   return new Promise((resolve,reject)=>{
     const xhr=new XMLHttpRequest();
     const form=new FormData();

     form.append('version_id',id);
     form.append('content_sha256',sha);
     form.append('video',file,file.name);

     xhr.open('POST','/api/v1/merchant/video-assets/upload');
     xhr.setRequestHeader('Authorization','Bearer '+token);
     xhr.setRequestHeader('Accept','application/json');

     xhr.timeout=300000;

     xhr.upload.onprogress=e=>{
       if(e.lengthComputable){
         setProgress(Math.round(e.loaded/e.total*100));
       }
     };

     xhr.onload=()=>{
       let payload=null;

       try{payload=JSON.parse(xhr.responseText);}catch{}

       if(xhr.status>=200&&xhr.status<300&&payload?.data){
         resolve(payload.data);
       }else{
         const e=new Error(payload?.code||'UPLOAD_FAILED');
         e.status=xhr.status;
         reject(e);
       }
     };

     xhr.onerror=()=>reject(new Error('NETWORK_ERROR'));
     xhr.ontimeout=()=>reject(new Error('UPLOAD_TIMEOUT'));

     xhr.send(form);
   });
 }

 async function create(submitAfter=false){
   if(lock.current)return;

   
   if(categoryCatalog.loading
       ||!categoryCatalog.rows.some(
         row=>row.value===categoryId
       )){
     setError('请选择有效的视频分类');
     return;
   }
   if(!file||!title.trim()){
     setError('请填写标题并选择视频文件');
     return;
   }

   if([...title.trim()].length>160){
     setError('标题不能超过160个字符');
     return;
   }

   if([...description.trim()].length>1000){
     setError('视频简介不能超过1000个字符');
     return;
   }

   if(submitAfter&&!(await businessDialog.confirm('确认上传并提交平台审核？审核通过前不会发布。')))return;

   lock.current=true;
   setBusy(true);
   setError('');
   setProgress(0);

   try{
     setStage('正在计算文件校验值');

     const sha=await sha256Hex(file);

     let id=draft;

     if(!id){
       if(!key.current){
         key.current='video-'+crypto.randomUUID();
       }

       setStage('正在创建视频草稿');

       const result=await api(
         'merchant/video-drafts/create',
         {
           token,
           body:{
          ...(sourceVersion
            ?{source_version_id:sourceVersion}:{})
          ,

             request_key:key.current,
             title:title.trim(),
             content_sha256:sha,
             product_ids:products
           }
         }
       );

       if(result.state!=='draft'||!result.id){
         throw new Error('INVALID_DRAFT_RESPONSE');
       }

       id=String(result.id);
       setDraft(id);
     }

     setStage('正在检查草稿素材');

     const existing=await api(
       'merchant/video-lifecycle?version_id='+
       encodeURIComponent(id),{token}
     );

     if(existing.item?.review_state==='pending_review'){
       onDirty?.(false);
       onCreated(id);
       return;
     }

     if(String(existing.item?.asset_uploaded)!=='1'){
       setStage('正在上传真实视频文件');
       await uploadFile(id,sha);
     }

     setStage('正在保存视频简介及封面');
     await saveMetadata(id);

     const check=await api(
       'merchant/video-lifecycle?version_id='+
       encodeURIComponent(id),{token}
     );

     if(String(check.item?.asset_uploaded)!=='1'){
       throw new Error('ASSET_NOT_CONFIRMED');
     }

     if(submitAfter){
       setStage('正在提交平台审核');

       const result=await api(
         'merchant/video-reviews/submit',
         {
           token,
           body:{
             version_id:id,
             request_key:'ui-'+id+'-review'
           }
         }
       );

       if(result.state!=='pending_review'){
         throw new Error('REVIEW_NOT_CONFIRMED');
       }
     }

     onDirty?.(false);
     onCreated(id);

   }catch(e){
     const messages={
       CONTENT_HASH_MISMATCH:'文件与草稿校验值不一致',
       MEDIA_TOO_LARGE:'视频文件超过上传限制',
       PRODUCT_NOT_FOUND:'关联商品不存在或不属于本商家',
       IDEMPOTENCY_CONFLICT:'草稿参数已变化，请重新创建',
       INVALID_MEDIA:'视频文件格式不符合要求',
       UPLOAD_TIMEOUT:'上传超时，可重试同一草稿',
       INVALID_COVER:'封面格式、大小或尺寸不符合要求',
       METADATA_FAILED:'视频资料保存失败，请重试',
       METADATA_NOT_CONFIRMED:'视频资料尚未确认保存',
       REVIEW_NOT_CONFIRMED:'审核提交结果尚未确认'
     };

     setError(messages[e.message]||messageFor(e));

     if(e.status===401)onExpired();

   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 return <Card
   title="新增视频"
   extra={<Button
     disabled={busy}
     onClick={async ()=>{
       if((title||file||categoryId)&&!(await businessDialog.leave('确定离开新增视频页面？已创建的草稿会保留。')))return;
       onDirty?.(false);
       onBack();
     }}
   >返回列表</Button>}
 >
   <Alert
     type="info"
     showIcon
     message="请上传有权发布的视频。上传后需单独提交审核，不会自动发布。"
     style={{marginBottom:20}}
   />

   {error&&<Alert
     type="error"
     showIcon
     message={error}
     style={{marginBottom:16}}
   />}

   <div className="merchant-video-form" style={{
     maxWidth:'100%',
     display:'grid',
     gap:20,
     paddingBottom:24
   }}>
     
     {sourceVersion&&
       <Alert
         type="info"
         showIcon
         message="修改视频后重新提交审核"
         description={
           sourceInfo
             ?'原审核记录将保留。请重新选择视频文件、封面及需要关联的商品。'
             :'正在读取原视频资料'
         }
       />
     }
<h3 style={{margin:0}}>基本信息</h3>
     <label>
       视频标题
       <Input
         value={title}
         disabled={busy||!!draft||!!key.current}
         onChange={e=>setTitle(e.target.value)}
         placeholder="请输入视频标题"
         maxLength={160}
         showCount
         style={{marginTop:8}}
       />
     </label>

     
      <label>
        视频用途
        <Select
          aria-label="视频用途"
          value={videoPurpose}
          disabled={busy}
          onChange={setVideoPurpose}
          style={{width:'100%',marginTop:8}}
          options={[
            {value:'ordinary',label:'普通短视频'},
            {value:'reward',label:'激励视频'}
          ]}
        />
      </label>
      {videoPurpose==='reward'&&
        <Alert
          type="info"
          showIcon
          message="激励视频需经平台审核，奖励投放开放后方可进入激励专区。"
        />
      }
<VideoCategorySelect
       catalog={categoryCatalog}
       value={categoryId}
       onChange={setCategoryId}
       disabled={busy}
     />


     <label>
       视频简介（选填）
       <Input.TextArea
         value={description}
         disabled={busy}
         onChange={e=>setDescription(e.target.value)}
         placeholder="请输入视频介绍"
         rows={4}
         maxLength={1000}
         showCount
         style={{marginTop:8}}
       />
     </label>

     <h3 style={{
       margin:0,
       paddingTop:12,
       borderTop:'1px solid #f0f0f0'
     }}>视频素材</h3>

     <div style={{
       display:'grid',
       gridTemplateColumns:'repeat(auto-fit,minmax(240px,1fr))',
       gap:20
     }}>
       <div>
         <div style={{marginBottom:8}}>视频封面（选填）</div>

         <div style={{
           aspectRatio:'16 / 9',
           border:'1px dashed #bfbfbf',
           borderRadius:6,
           background:'#fafafa',
           display:'flex',
           alignItems:'center',
           justifyContent:'center',
           overflow:'hidden'
         }}>
           {coverPreview?
             <img
               src={coverPreview}
               alt="已选择的视频封面"
               style={{
                 width:'100%',
                 height:'100%',
                 objectFit:'contain'
               }}
             />:
             <span style={{color:'#595959'}}>请选择封面图片</span>
           }
         </div>

         <VideoMaterialInput token={token} onExpired={onExpired}
           aria-label="选择视频封面"
           accept="image/jpeg,image/png,image/webp"
           disabled={busy}
           onChange={chooseCover}
           style={{marginTop:12,maxWidth:'100%'}}
         />

         <div style={{
           color:'#595959',
           fontSize:12,
           marginTop:8
         }}>
           支持JPG、PNG，最大2MB
         </div>
       </div>

       <div>
         <div style={{marginBottom:8}}>视频预览</div>

         <div style={{
           aspectRatio:'16 / 9',
           borderRadius:6,
           background:'#111827',
           display:'flex',
           alignItems:'center',
           justifyContent:'center',
           overflow:'hidden'
         }}>
           {videoPreview?
             <video
               src={videoPreview}
               controls
               playsInline
               preload="metadata"
               style={{
                 width:'100%',
                 height:'100%',
                 objectFit:'contain'
               }}
             />:
             <span style={{color:'#fff'}}>选择视频后即可预览</span>
           }
         </div>
       
<div style={{marginTop:10}}><label>
       选择视频素材
       <div style={{marginTop:8}}>
         <VideoMaterialInput token={token} onExpired={onExpired}
           accept="video/mp4,video/webm,.mp4,.webm"
           disabled={busy||!!draft||!!key.current}
           onChange={choose}
         />
       </div>
     </label></div>
</div>
     </div>

     <h3 style={{
       margin:0,
       paddingTop:12,
       borderTop:'1px solid #f0f0f0'
     }}>商品关联</h3>

     <div>
       <div style={{marginBottom:8}}>关联商品（选填）</div>

       <Select
         mode="multiple"
         value={products}
         options={options}
         disabled={busy||!!draft||!!key.current}
         onChange={v=>{
           if(v.length<=50)setProducts(v);
         }}
         optionFilterProp="label"
         placeholder="请选择本商家商品"
         style={{width:'100%'}}
       />

       {productError&&<Alert
         type="warning"
         message={productError}
         style={{marginTop:8}}
       />}

       <Space style={{marginTop:8}}>
         <Button
           disabled={page===1||busy}
           onClick={()=>setPage(x=>x-1)}
         >上一页商品</Button>

         <span>第 {page} 页</span>

         <Button
           disabled={page*50>=total||busy}
           onClick={()=>setPage(x=>x+1)}
         >下一页商品</Button>
       </Space>
     </div>

     

     {file&&<div>
       文件大小：{(file.size/1024/1024).toFixed(2)} MB
     </div>}

     {busy&&<div>
       <div>{stage}</div>
       <Progress percent={progress}/>
     </div>}

     {draft&&<Alert
       type="info"
       message={'已创建草稿版本 '+draft+'，可重试上传'}
     />}

     <div style={{position:'sticky',bottom:0,zIndex:10,background:'#fff',boxShadow:'0 -4px 12px rgba(0,0,0,0.035)',
       position:'sticky',
       bottom:0,
       zIndex:5,
       background:'#fff',
       borderTop:'1px solid #e8e8e8',
       boxShadow:'0 -3px 12px rgba(0,0,0,.04)',
       padding:'16px 0',
       display:'flex',
       justifyContent:'space-between',
       alignItems:'center',
       flexWrap:'wrap',
       gap:12
     }}>
       <span style={{color:'#595959'}}>
         {busy?stage:draft?'已创建草稿':'当前状态：未保存'}
       </span>

       <Space wrap>
         <Button
           disabled={busy}
           onClick={async ()=>{
             if((title||file||description||cover)
               &&!(await businessDialog.leave('确定离开？已保存的草稿会保留。')))return;

             onDirty?.(false);
             onBack();
           }}
         >返回</Button>

         <Button
           loading={busy}
           disabled={!file||!title.trim()}
           onClick={()=>create(false)}
         >保存草稿</Button>

         <Button
           type="primary"
           loading={busy}
           disabled={!file||!title.trim()}
           onClick={()=>create(true)}
         >提交审核</Button>
       </Space>
     </div>
   </div>
 </Card>;
}

export function VideoWorkspace({token,onExpired,onDirty,onBusy,onRoute}){
 const [route,setRoute]=useState(()=>parseVideoRoute(location.hash)||{id:null,page:1,size:10});
 
const go=useCallback((next,replace=false,reset=false)=>{
 const current=parseVideoRoute(location.hash);
 const [path,query='']=next.split('?');
 const params=new URLSearchParams(query);

 if(!reset){
   for(const k of ['status','keyword','view']){
     if(current?.[k]&&!params.has(k)){
       params.set(k,current[k]);
     }
   }
 }

 const hash=path+'?'+params.toString();

 if(onRoute){
   onRoute(hash,replace);
 }else{
   history[replace?'replaceState':'pushState'](null,'',hash);
 }

 setRoute(parseVideoRoute(location.hash));

},[onRoute]);

 useEffect(()=>{if(!parseVideoRoute(location.hash))go(videoRoute(null,1,10),true);const sync=()=>setRoute(parseVideoRoute(location.hash)||{id:null,page:1,size:10});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 useEffect(()=>{
      const syncRoute=()=>{
        const next=parseVideoRoute(location.hash);
        if(next)setRoute(previous=>
          JSON.stringify(previous)===JSON.stringify(next)
            ?previous:next
        );
      };
      syncRoute();
    });
    if(route.create)return <VideoCreate onBusy={onBusy}
      token={token}
      onExpired={onExpired}
      onDirty={onDirty}
      onBack={()=>go(videoRoute(null,route.page,route.size))}
      onCreated={id=>go(videoRoute(id,route.page,route.size),true)}
    />;
    if(route.invalid)return <Card title="视频管理"><Alert type="error" showIcon message="视频版本编号无效"/><Button aria-label="返回视频列表" onClick={()=>go(videoRoute(null,route.page,route.size))}>返回列表</Button></Card>;
 if(route.id)return <VideoDetail onBusy={onBusy} id={route.id} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(videoRoute(null,route.page,route.size))}/>;
 return <VideoList
      onFilter={(status,keyword)=>{
        const params=new URLSearchParams({
          page:'1',
          size:String(route.size||10)
        });

        if(status!=='all'){
          params.set('status',status);
        }

        if(keyword){
          params.set('keyword',keyword);
        }

        if(route.view==='reviews'){
          params.set('view','reviews');
        }

        go('#/videos?'+params.toString(),true,true);
      }}
      onCreate={()=>go('#/videos/new?page='+route.page+'&size='+route.size)}
      route={route} token={token} onExpired={onExpired} onOpen={(id,page,size)=>go(videoRoute(id,page,size))} onPage={(page,size)=>go(videoRoute(null,page,size),true)}/>;
}


function MerchantRewardStatistics({data,loading}){
 const metrics=[
   ['total','激励视频总数'],
   ['uploaded','已上传素材'],
   ['draft','待提交审核'],
   ['pending_review','待平台审核'],
   ['rejected','审核未通过'],
   ['awaiting_configuration','待配置投放'],
   ['unavailable','当前不可投放']
 ];

 const valid=Boolean(
   data &&
   data.scope==='latest_reward_versions' &&
   metrics.every(([key])=>
     Number.isSafeInteger(data[key]) &&
     data[key]>=0
   ) &&
   data.uploaded<=data.total &&
   data.total===data.draft+
     data.pending_review+
     data.rejected+
     data.awaiting_configuration+
     data.unavailable
 );

 return <Card
   size="small"
   title="激励视频管理统计"
   style={{marginBottom:16}}
 >
   {loading?<Spin/>:
     !valid?<Alert
       type="warning"
       showIcon
       message="激励视频统计暂不可用"
       description="请刷新视频列表后重试。"
     />:
     <>
       <div style={{
         display:'grid',
         gridTemplateColumns:
           'repeat(auto-fit,minmax(145px,1fr))',
         gap:12
       }}>
         {metrics.map(([key,label])=>
           <div key={key} style={{
             border:'1px solid #f0f0f0',
             borderRadius:8,
             padding:16,
             background:'#fff',
             minWidth:0
           }}>
             <div style={{
               color:'#595959',
               fontSize:13,
               marginBottom:8
             }}>{label}</div>
             <div style={{
               fontSize:26,
               fontWeight:600,
               color:key==='awaiting_configuration'
                 ?'#ad6800':'#262626',
               overflowWrap:'anywhere'
             }}>
               {data[key]}
               <span style={{
                 fontSize:13,
                 fontWeight:400,
                 color:'#666',
                 marginLeft:6
               }}>条</span>
             </div>
           </div>
         )}
       </div>

       <div style={{
         display:'grid',
         gridTemplateColumns:
           'repeat(auto-fit,minmax(180px,1fr))',
         gap:12,
         marginTop:16
       }}>
         {[
           '消费者观看量',
           '消费值奖励发放量',
           '广告预算消耗'
         ].map(label=>
           <div key={label} style={{
             padding:12,
             background:'#fafafa',
             borderRadius:8
           }}>
             <div style={{
               color:'#595959',
               marginBottom:8
             }}>{label}</div>
             <Tag>暂未开放</Tag>
           </div>
         )}
       </div>

       <Alert
         type="info"
         showIcon
         style={{marginTop:16}}
         message="当前仅统计本商家激励视频准备状态"
         description="统计范围为每个视频的最新版本，不受下方列表分页及筛选影响。待配置投放不代表已通过媒体完整性核验。商家广告投放及奖励发放尚未开放。"
       />
     </>
   }
 </Card>;
}


function VideoList({
 route,token,onExpired,onOpen,onPage,onCreate,onFilter
}){
 const [rows,setRows]=useState([]);
 const [rewardStatistics,setRewardStatistics]=useState(null);
 const [busy,setBusy]=useState(true);
 const [error,setError]=useState('');
 const [total,setTotal]=useState(0);
 const [refresh,setRefresh]=useState(0);
 const [input,setInput]=useState(route.keyword||'');

 const page=route.page||1;
 const size=route.size||10;
 const status=route.status||'all';
 const keyword=route.keyword||'';
 const audit=route.view==='reviews';

 const statuses=[
   ['all','全部'],
   ['draft','草稿'],
   ['pending_review','待审核'],
   ['approved','已通过'],
   ['published','已发布'],
   ['rejected','已拒绝'],
   ['unpublished','已下架']
 ];

 useEffect(()=>{
   setInput(keyword);
 },[keyword]);

 useEffect(()=>{
   const ctrl=new AbortController();

   setBusy(true);
   setError('');
   setRows([]);
    setRewardStatistics(null);
   setTotal(0);

   const q=new URLSearchParams({
     page:String(page),
     page_size:String(size),
     status,
     keyword,
     view:audit?'reviews':'all'
   });

   api('merchant/video-lifecycle?'+q.toString(),{
     token,signal:ctrl.signal
   }).then(d=>{
     if(ctrl.signal.aborted)return;

     if(!Array.isArray(d.items)
       ||!Number.isSafeInteger(d.total)
       ||d.total<0){
       throw new Error('INVALID_LIST');
     }

     setRows(d.items);
      setRewardStatistics(d.reward_statistics??null);
     setTotal(d.total);

   }).catch(e=>{
     if(ctrl.signal.aborted)return;

     setError(messageFor(e));

     if(e.status===401)onExpired();

   }).finally(()=>{
     if(!ctrl.signal.aborted)setBusy(false);
   });

   return()=>ctrl.abort();

 },[token,page,size,status,keyword,audit,refresh,onExpired]);

 function businessStatus(row){
   if(row.version_state==='published')return 'published';
   if(row.version_state==='unpublished')return 'unpublished';

   return row.review_state==='not_requested'
     ?'draft':row.review_state;
 }

 function statusTag(value){
   const colors={
     draft:'default',
     pending_review:'orange',
     approved:'green',
     published:'green',
     rejected:'red',
     unpublished:'default'
   };

   return <Tag color={colors[value]||'default'}>
     {label(value)}
   </Tag>;
 }

 const columns=[
   {
     title:'视频信息',
     dataIndex:'title',
     width:260,
     render:(title,row)=><div>
       <div style={{
         fontWeight:500,
         overflowWrap:'anywhere'
       }}>{title}</div>

       <div style={{
         fontSize:12,
         color:'#595959',
         marginTop:6
       }}>
         {String(row.asset_uploaded)==='1'
           ?'已上传视频':'尚未上传视频'}
       </div>
     </div>
   },
   {
     title:'关联商品',
     dataIndex:'product_count',
     width:110,
     render:v=>v==null?'—':String(v)+' 件'
   },
   {
     title:'视频状态',
     key:'status',
     width:110,
     render:(_,row)=>statusTag(businessStatus(row))
   },
   {
      title:'视频用途',
      dataIndex:'video_purpose',
      width:110,
      render:value=>value==='reward'
        ?<Tag color="orange">激励视频</Tag>
        :value==='ordinary'
          ?'普通短视频':'未知'
    },
    {
      title:'投放状态',
      dataIndex:'delivery_label',
      width:190,
      render:(value,row)=>row.video_purpose==='reward'
        ?<Tag color={
          row.delivery_state==='awaiting_configuration'
            ?'orange':'default'
        }>{value||'待核查'}</Tag>
        :'—'
    },
    {
     title:'审核状态',
     dataIndex:'review_state',
     width:120,
     render:statusTag
   },
   {
     title:audit?'提交审核时间':'创建时间',
     dataIndex:audit?'submitted_at':'created_at',
     width:180,
     render:v=>v?formatUtcTime(v):'—'
   },
   {
     title:'操作',
     key:'detail',
     width:130,
     render:(_,row)=><Button
       type="link"
       aria-label={'管理视频版本 '+row.id}
       onClick={()=>onOpen(row.id,page,size)}
     >
       {audit?'查看详情':'管理视频'}
     </Button>
   }
 ];

 return <>
 {!audit&&<RewardCampaignFundingPanel
   token={token}
   onExpired={onExpired}
   request={api}
   confirmAction={message=>businessDialog.confirm(message)}
 />}
 <Card
   title={audit?'审核记录':'视频管理'}
   extra={<Space>
     {!audit&&<Button
       type="primary"
       onClick={onCreate}
     >新增视频</Button>}

     <Button
       aria-label="刷新"
       disabled={busy}
       onClick={()=>setRefresh(x=>x+1)}
     >刷新</Button>
   </Space>}
 >
   <Space
     wrap
     style={{marginBottom:18}}
     aria-label="视频状态筛选"
   >
     {statuses
       .filter(([k])=>!audit||k!=='draft')
       .map(([value,name])=><Button
         key={value}
         type={status===value?'primary':'default'}
         aria-pressed={status===value}
         onClick={()=>onFilter(value,keyword)}
       >{name}</Button>)}
   </Space>

   <div style={{marginBottom:20}}>
     <Space wrap>
       <Input
         aria-label="视频标题"
         placeholder="请输入视频标题"
         value={input}
         allowClear
         maxLength={160}
         onChange={e=>setInput(e.target.value)}
         onPressEnter={()=>onFilter(status,input.trim())}
         style={{width:280,maxWidth:'100%'}}
       />

       <Button
         type="primary"
         onClick={()=>onFilter(status,input.trim())}
       >搜索</Button>

       <Button onClick={()=>{
         setInput('');
         onFilter('all','');
       }}>重置</Button>
     </Space>
   </div>

   {error&&<Alert
     type="error"
     showIcon
     style={{marginBottom:12}}
     message={error}
     action={<Button
       size="small"
       onClick={()=>setRefresh(x=>x+1)}
     >重试</Button>}
   />}

   {!audit&&<MerchantRewardStatistics
      data={rewardStatistics}
      loading={busy}
    />}

    <Table
     scroll={{x:950}}
     rowKey="id"
     loading={busy}
     columns={columns}
     dataSource={rows}
     pagination={false}
     locale={{
       emptyText:busy?'加载中':
         error?'视频列表加载失败':
         <Empty description={
           audit?'暂无审核记录':
           keyword||status!=='all'
             ?'没有符合条件的视频'
             :'暂无视频'
         }>
           {!audit&&!keyword&&status==='all'&&
             <Button type="primary" onClick={onCreate}>
               新增视频
             </Button>
           }
         </Empty>
     }}
   />

   <Space wrap style={{marginTop:20}}>
     <span data-testid="page-summary">
       第 {page} 页 · 共 {total} 条
     </span>

     <Button
       aria-label="上一页"
       disabled={busy||page===1}
       onClick={()=>onPage(page-1,size)}
     >上一页</Button>

     <Button
       aria-label="下一页"
       disabled={
         busy||page>=Math.min(
           10000,Math.ceil(total/size)||1
         )
       }
       onClick={()=>onPage(page+1,size)}
     >下一页</Button>

     <label>
       每页 <select
         aria-label="每页条数"
         value={size}
         disabled={busy}
         onChange={e=>onPage(1,Number(e.target.value))}
       >
         {[10,20,50,100].map(n=>
           <option key={n} value={n}>{n}</option>
         )}
       </select> 条
     </label>
   </Space>
 </Card>
 </>;
}


function SavedVideoMedia({data,token,onExpired}){
 const [video,setVideo]=useState('');
 const [cover,setCover]=useState('');
 const [videoError,setVideoError]=useState('');
 const [coverError,setCoverError]=useState('');
 const [loading,setLoading]=useState(false);
 const [retry,setRetry]=useState(0);
 const [playRequested,setPlayRequested]=useState(false);

 const hasVideo=String(data.asset_uploaded)==='1';
 const hasCover=data.cover_saved===true;

 useEffect(()=>{
   setPlayRequested(false);
 },[data.id]);

 useEffect(()=>{
   const ctrl=new AbortController();

   let url='';

   setCover('');
   setCoverError('');

   if(!hasCover)return;

   async function load(){
     try{
       const response=await fetch(
         '/api/v1/merchant/video-media/cover?version_id='+
         encodeURIComponent(data.id),
         {
           headers:{Authorization:'Bearer '+token},
           signal:ctrl.signal,
           cache:'no-store'
         }
       );

       if(!response.ok){
         const e=new Error('COVER_FAILED');
         e.status=response.status;
         throw e;
       }

       const blob=await response.blob();

       if(!['image/jpeg','image/png','image/webp'].includes(blob.type)
          ||blob.size<1||blob.size>5*1024*1024){
         throw new Error('INVALID_COVER');
       }

       if(ctrl.signal.aborted)return;

       url=URL.createObjectURL(blob);
       setCover(url);

     }catch(e){
       if(ctrl.signal.aborted)return;

       setCoverError('封面加载失败');

       if(e.status===401)onExpired();
     }
   }

   load();

   return()=>{
     ctrl.abort();
     if(url)URL.revokeObjectURL(url);
   };

 },[data.id,hasCover,token,onExpired,retry]);

 useEffect(()=>{
   const ctrl=new AbortController();

   let url='';

   setVideo('');
   setVideoError('');
   setLoading(false);

   if(!hasVideo||!playRequested)return;

   setLoading(true);

   async function load(){
     try{
       const response=await fetch(
         '/api/v1/merchant/video-media/preview?version_id='+
         encodeURIComponent(data.id),
         {
           headers:{Authorization:'Bearer '+token},
           signal:ctrl.signal,
           cache:'no-store'
         }
       );

       if(!response.ok){
         const e=new Error('VIDEO_FAILED');
         e.status=response.status;
         throw e;
       }

       const blob=await response.blob();

       if(!['video/mp4','video/webm'].includes(blob.type)
          ||blob.size<1||blob.size>64*1024*1024){
         throw new Error('INVALID_VIDEO');
       }

       if(ctrl.signal.aborted)return;

       url=URL.createObjectURL(blob);
       setVideo(url);

     }catch(e){
       if(ctrl.signal.aborted)return;

       setVideoError(
         e.status===404?'视频文件不存在或不可见':
         e.status===409?'视频文件完整性校验失败':
         '视频加载失败，请重试'
       );

       if(e.status===401)onExpired();

     }finally{
       if(!ctrl.signal.aborted)setLoading(false);
     }
   }

   load();

   return()=>{
     ctrl.abort();
     if(url)URL.revokeObjectURL(url);
   };

 },[
   data.id,hasVideo,token,onExpired,
   retry,playRequested
 ]);

 const frame={
   aspectRatio:'16 / 9',
   borderRadius:6,
   overflow:'hidden',
   display:'flex',
   alignItems:'center',
   justifyContent:'center'
 };

 return <section
   aria-label="视频素材"
   style={{marginBottom:24}}
 >
   <h3 style={{marginBottom:12}}>视频素材</h3>

   <div style={{
     display:'grid',
     gridTemplateColumns:
       'repeat(auto-fit,minmax(min(100%,280px),1fr))',
     gap:20,
     maxWidth:1100
   }}>
     <div>
       <div style={{marginBottom:8}}>视频预览</div>

       <div style={{
         ...frame,
         background:'#111827'
       }}>
         {video?
           <video
             src={video}
             controls
             playsInline
             preload="metadata"
             onError={()=>setVideoError(
               '浏览器无法播放当前视频编码'
             )}
             style={{
               width:'100%',
               height:'100%',
               objectFit:'contain'
             }}
           />:
           loading?<Spin/>:
           hasVideo?
             <Button
               type="primary"
               onClick={()=>{
                 setPlayRequested(true);
                 setRetry(x=>x+1);
               }}
             >加载视频并播放</Button>:
             <span style={{color:'#fff'}}>
               尚未上传视频
             </span>
         }
       </div>

       {videoError&&
         <Alert
           type="error"
           showIcon
           message={videoError}
           style={{marginTop:8}}
           action={<Button
             size="small"
             onClick={()=>setRetry(x=>x+1)}
           >重试</Button>}
         />
       }
     </div>

     <div>
       <div style={{marginBottom:8}}>视频封面</div>

       <div style={{
         ...frame,
         background:'#fafafa',
         border:'1px solid #e8e8e8'
       }}>
         {cover?
           <img
             src={cover}
             alt="视频封面"
             onError={()=>setCoverError('封面无法显示')}
             style={{
               width:'100%',
               height:'100%',
               objectFit:'contain'
             }}
           />:
           <span style={{color:'#595959'}}>
             {coverError||
               (hasCover?'正在加载封面':'尚未上传封面')}
           </span>
         }
       </div>

       {coverError&&
         <Button
           style={{marginTop:8}}
           onClick={()=>setRetry(x=>x+1)}
         >重新加载</Button>
       }
     </div>
   </div>
 </section>;
}


function DraftMetadataEditor({
 data,token,onExpired,onDirty,onBusy,onSaved
}){
 const [editing,setEditing]=useState(false);
 const [categoryId,setCategoryId]=useState(
   String(data.category_id||'')
 );
 const [videoPurpose,setVideoPurpose]=useState(data.video_purpose||'ordinary');

 const categoryCatalog=useVideoCategories(token,onExpired);
 const [title,setTitle]=useState(data.title||'');
 const [description,setDescription]=useState(data.description||'');
 const [cover,setCover]=useState(null);
 const [preview,setPreview]=useState('');
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');

 const lock=useRef(false);

 const initialProducts=(data.linked_products||[])
   .map(p=>String(p.id));

 const [productIds,setProductIds]=useState(initialProducts);
 const [productOptions,setProductOptions]=useState([]);
 const [productPage,setProductPage]=useState(1);
 const [productLoading,setProductLoading]=useState(false);
 const [productError,setProductError]=useState('');
 const [videoFile,setVideoFile]=useState(null);
 const [videoPreview,setVideoPreview]=useState('');

 const productsChanged=
   JSON.stringify([...productIds].sort())!==
   JSON.stringify([...initialProducts].sort());

 useEffect(()=>{
   setVideoPreview('');

   if(!videoFile)return;

   const url=URL.createObjectURL(videoFile);

   setVideoPreview(url);

   return()=>URL.revokeObjectURL(url);
 },[videoFile]);

 useEffect(()=>{
   if(!editing)return;

   const ctrl=new AbortController();

   setProductLoading(true);
   setProductError('');

   api(
     'merchant/products?page='+productPage+'&page_size=50',
     {token,signal:ctrl.signal}
   ).then(result=>{
     if(ctrl.signal.aborted)return;

     const rows=Array.isArray(result.items)
       ?result.items:[];

     setProductOptions(previous=>{
       const map=new Map(
         previous.map(p=>[p.value,p])
       );

       for(const p of rows){
         map.set(String(p.id),{
           value:String(p.id),
           label:p.name
         });
       }

       return [...map.values()];
     });

   }).catch(e=>{
     if(ctrl.signal.aborted)return;

     setProductError('商品列表加载失败');

     if(e.status===401)onExpired();

   }).finally(()=>{
     if(!ctrl.signal.aborted)setProductLoading(false);
   });

   return()=>ctrl.abort();

 },[editing,productPage,token,onExpired]);

 async function replaceVideo(){
   if(lock.current||!videoFile)return;

   if(!(await businessDialog.confirm('确定更换当前草稿的视频文件？')))return;

   lock.current=true;
   setBusy(true);
   setError('');

   try{
     const sha=await sha256Hex(videoFile);

     const body=new FormData();

     body.append('version_id',String(data.id));
     body.append('content_sha256',sha);
     body.append('replace','1');
     body.append('video',videoFile,videoFile.name);

     const response=await fetch(
       '/api/v1/merchant/video-assets/upload',
       {
         method:'POST',
         headers:{
           Authorization:'Bearer '+token
         },
         body,
         cache:'no-store'
       }
     );

     const result=await response.json().catch(()=>null);

     if(!response.ok){
       const e=new Error('REPLACE_FAILED');
       e.status=response.status;
       throw e;
     }

     if(result?.data?.content_sha256!==sha){
       throw new Error('REPLACE_NOT_CONFIRMED');
     }

     setVideoFile(null);

     onSaved();

   }catch(e){
     setError(
       e.status===409
         ?'视频状态或素材已变化，请刷新后重试'
         :messageFor(e)
     );

     if(e.status===401)onExpired();

   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 const changed=
   videoPurpose!==(data.video_purpose||'ordinary')||
   categoryId!==String(data.category_id||'')||
   title!==(data.title||'')||
   description!==(data.description||'')||
   !!cover||productsChanged||!!videoFile;

 useEffect(()=>{
   onDirty?.(editing&&changed);
   return()=>onDirty?.(false);
 },[editing,changed,onDirty]);

 useEffect(()=>{
   onBusy?.(busy);
   return()=>onBusy?.(false);
 },[busy,onBusy]);

 useEffect(()=>{
   setPreview('');

   if(!cover)return;

   const url=URL.createObjectURL(cover);

   setPreview(url);

   return()=>URL.revokeObjectURL(url);
 },[cover]);

 function open(){
   setCategoryId(String(data.category_id||''));
   setVideoPurpose(data.video_purpose||'ordinary');
   setProductIds(initialProducts);
   setProductOptions(
     (data.linked_products||[]).map(p=>({
       value:String(p.id),
       label:p.name
     }))
   );
   setProductPage(1);
   setVideoFile(null);
   setTitle(data.title||'');
   setDescription(data.description||'');
   setCover(null);
   setError('');
   setEditing(true);
 }

 async function cancel(){
   if(busy)return;

   if(changed&&!(await businessDialog.leave('确定放弃本次修改？')))return;

   setEditing(false);
   setCover(null);
   setVideoFile(null);
   setError('');
   onDirty?.(false);
 }

 function chooseCover(e){
   const file=e.target.files?.[0];

   if(!file)return;

   if(!['image/jpeg','image/png','image/webp']
      .includes(file.type)
      ||file.size<1
      ||file.size>5*1024*1024){
     setError('请选择5MB以内的JPG、PNG或WebP图片');
     e.target.value='';
     return;
   }

   setError('');
   setCover(file);
 }

 async function save(){
   if(lock.current)return;

   if(categoryCatalog.loading
       ||!categoryCatalog.rows.some(
         row=>row.value===categoryId
       )){
     setError('请选择有效的视频分类');
     return;
   }


   const name=title.trim();
   const intro=description.trim();

   if(!name||[...name].length>160){
     setError('请输入1至160个字符的视频标题');
     return;
   }

   if([...intro].length>1000){
     setError('视频简介不能超过1000个字符');
     return;
   }

   lock.current=true;

   setBusy(true);
   setError('');

   try{
     const body=new FormData();

     body.append('version_id',String(data.id));
   body.append('category_id',categoryId);
    body.append('video_purpose',videoPurpose);
     body.append('title',name);
     body.append('description',intro);

     if(productsChanged){
       body.append(
         'product_ids',JSON.stringify(productIds)
       );
     }

     if(cover){
       body.append('cover',cover,cover.name);
     }

     const response=await fetch(
       '/api/v1/merchant/video-drafts/metadata',
       {
         method:'POST',
         headers:{
           Authorization:'Bearer '+token,
           Accept:'application/json'
         },
         body,
         cache:'no-store',
         credentials:'same-origin'
       }
     );

     const result=await response.json().catch(()=>null);

     if(!response.ok){
       const e=new Error(result?.code||'SAVE_FAILED');
       e.status=response.status;
       throw e;
     }

     if(productsChanged
        && JSON.stringify(
          [...(result?.data?.product_ids||[])].sort()
        )!==JSON.stringify([...productIds].sort())){
       throw new Error('SAVE_NOT_CONFIRMED');
     }

     if(result?.data?.video_purpose!==videoPurpose
          ||String(result?.data?.category_id)!==categoryId
         ||result?.data?.title!==name
        ||result?.data?.description!==intro
        ||(cover&&result?.data?.cover_saved!==true)){
       throw new Error('SAVE_NOT_CONFIRMED');
     }

     onDirty?.(false);

     setEditing(false);
     setCover(null);

     onSaved();

   }catch(e){
     setError(
       e.status===409
         ?'视频状态已变化，当前不能修改':
       e.status===422
         ?'请检查标题、简介及封面格式':
       e.message==='SAVE_NOT_CONFIRMED'
         ?'保存结果尚未确认，请重试':
       messageFor(e)
     );

     if(e.status===401)onExpired();

   }finally{
     lock.current=false;
     setBusy(false);
   }
 }

 if(!editing){
   return <div style={{margin:'16px 0'}}>
     <Button onClick={open}>编辑视频资料</Button>
   </div>;
 }

 return <Card
   title="编辑视频资料"
   size="small"
   style={{margin:'16px 0'}}
 >
   <div style={{
     maxWidth:760,
     display:'grid',
     gap:16
   }}>
     {error&&
       <Alert type="error" showIcon message={error}/>
     }

     <label>
       视频标题
       <Input
         value={title}
         maxLength={160}
         disabled={busy}
         onChange={e=>setTitle(e.target.value)}
         style={{marginTop:8}}
       />
     </label>

     
      <label>
        视频用途
        <Select
          aria-label="视频用途"
          value={videoPurpose}
          disabled={busy}
          onChange={setVideoPurpose}
          style={{width:'100%',marginTop:8}}
          options={[
            {value:'ordinary',label:'普通短视频'},
            {value:'reward',label:'激励视频'}
          ]}
        />
      </label>
      {videoPurpose==='reward'&&
        <Alert
          type="info"
          showIcon
          message="激励视频需经平台审核，奖励投放开放后方可进入激励专区。"
        />
      }
<VideoCategorySelect
       catalog={categoryCatalog}
       value={categoryId}
       onChange={setCategoryId}
       disabled={busy}
     />


     <label>
       视频简介
       <Input.TextArea
         value={description}
         maxLength={1000}
         showCount
         rows={4}
         disabled={busy}
         onChange={e=>setDescription(e.target.value)}
         style={{marginTop:8}}
       />
     </label>

     <div>
       <div style={{marginBottom:8}}>更换视频封面</div>

       {preview&&
         <div style={{
           width:'100%',
           maxWidth:360,
           aspectRatio:'16 / 9',
           background:'#fafafa',
           marginBottom:12
         }}>
           <img
             src={preview}
             alt="新封面预览"
             style={{
               width:'100%',
               height:'100%',
               objectFit:'contain'
             }}
           />
         </div>
       }

       <VideoMaterialInput token={token} onExpired={onExpired}
         aria-label="更换视频封面"
         accept="image/jpeg,image/png,image/webp"
         disabled={busy}
         onChange={chooseCover}
       />

       <p style={{color:'#595959',fontSize:12}}>
         不选择新图片则保留原有封面。
       </p>
     </div>

     <div>
       <div style={{marginBottom:8}}>关联商品</div>

       <Select
         mode="multiple"
         allowClear
         showSearch
         optionFilterProp="label"
         style={{width:'100%'}}
         options={productOptions}
         value={productIds}
         loading={productLoading}
         disabled={busy}
         placeholder="请选择需要关联的商品"
         onChange={values=>{
           if(values.length>50){
             setError('最多关联50件商品');
             return;
           }

           setProductIds(values);
           setError('');
         }}
       />

       <Space style={{marginTop:8}}>
         <Button
           disabled={busy||productLoading||productPage<=1}
           onClick={()=>setProductPage(x=>x-1)}
         >上一页商品</Button>

         <span>第 {productPage} 页</span>

         <Button
           disabled={busy||productLoading}
           onClick={()=>setProductPage(x=>x+1)}
         >下一页商品</Button>
       </Space>

       {productError&&
         <Alert
           type="warning"
           message={productError}
           style={{marginTop:8}}
         />
       }
     </div>

     <div>
       <div style={{marginBottom:8}}>更换视频文件</div>

       <VideoMaterialInput token={token} onExpired={onExpired}
         aria-label="更换视频文件"
         accept="video/mp4,video/webm"
         disabled={busy}
         onChange={e=>{
           const file=e.target.files?.[0];

           if(!file)return;

           if(!['video/mp4','video/webm'].includes(file.type)
             ||file.size<1||file.size>64*1024*1024){
             setError('请选择64MB以内的MP4或WebM视频');
             e.target.value='';
             return;
           }

           setVideoFile(file);
           setError('');
         }}
       />

       {videoPreview&&
         <video
           src={videoPreview}
           controls
           playsInline
           style={{
             display:'block',
             width:'100%',
             maxWidth:480,
             aspectRatio:'16 / 9',
             background:'#111827',
             objectFit:'contain',
             marginTop:12
           }}
         />
       }

       <Button
         style={{marginTop:12}}
         loading={busy}
         disabled={!videoFile||productsChanged
            ||videoPurpose!==(data.video_purpose||'ordinary')
           ||title!==(data.title||'')
           ||description!==(data.description||'')
           ||!!cover}
         onClick={replaceVideo}
       >确认更换视频</Button>

       <p style={{color:'#595959',fontSize:12}}>
         视频文件独立保存。请先完成或取消其他资料修改。
       </p>
     </div>

     <Space wrap>
       <Button
         disabled={busy}
         onClick={cancel}
       >取消</Button>

       <Button
         type="primary"
         loading={busy}
         disabled={!changed||!!videoFile}
         onClick={save}
       >保存修改</Button>
     </Space>
   </div>
 </Card>;
}

function VideoDetail({id,token,onExpired,onDirty,onBusy,onBack}){
 const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[notice,setNotice]=useState(''),[file,setFile]=useState(null),[tick,setTick]=useState(0);

 useEffect(()=>{
   onBusy?.(busy);
   return()=>onBusy?.(false);
 },[busy,onBusy]);

 useEffect(()=>{const ctrl=new AbortController();setData(null);setError('');api('merchant/video-lifecycle?version_id='+encodeURIComponent(id),{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setData(d.item);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}});return()=>ctrl.abort();},[id,token,onExpired,tick]);
 useEffect(()=>{onDirty?.(!!file);return()=>onDirty?.(false);},[file,onDirty]);
 useEffect(()=>{const unload=e=>{if(file){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);return()=>window.removeEventListener('beforeunload',unload);},[file]);
 async function upload(){
  if(!file||!data)return;
  setBusy(true);setError('');setNotice('');
  try{
   const sha=await sha256Hex(file);
   const body=new FormData();
   body.append('version_id',data.id);
   body.append('content_sha256',sha);
   body.append('video',file,file.name);
   const response=await fetch('/api/v1/merchant/video-assets/upload',{method:'POST',headers:{Accept:'application/json',Authorization:'Bearer '+token},body,cache:'no-store',credentials:'same-origin'});
   const payload=await response.json().catch(()=>null);
   if(!response.ok){const err=new Error(payload?.code||'REQUEST_FAILED');err.status=response.status;throw err;}
   setNotice('素材已上传到私有草稿库，尚未提交审核或发布');
   setFile(null);onDirty?.(false);setTick(x=>x+1);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function submit(){
  if(!data)return;
  if(!(await businessDialog.confirm('确认提交该版本审核？提交后不会自动发布。')))return;
  setBusy(true);setError('');setNotice('');
  try{
   const result=await api('merchant/video-reviews/submit',{token,body:{version_id:data.id,request_key:'ui-'+data.id+'-review'}});
   setNotice(result.state==='pending_review'?'已提交审核，等待平台处理':'提交结果已记录');
   setTick(x=>x+1);
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 const leave=async ()=>{if(file&&!(await businessDialog.leave('有未保存的视频文件，确定离开？')))return;onDirty?.(false);onBack();};
 const canUpload=data?.is_latest_version!==false&&data?.version_state==='draft'&&data?.review_state==='not_requested'&&data?.asset_uploaded!=='1';
 const canSubmit=data?.is_latest_version!==false&&data?.version_state==='draft'&&data?.asset_uploaded==='1'&&data?.review_state==='not_requested';
 return <Card title="视频详情" extra={<Space>{canSubmit&&<Button type="primary" aria-label="提交视频审核" loading={busy} onClick={submit}>提交审核</Button>}<Button aria-label="返回视频列表" onClick={leave}>返回列表</Button></Space>} data-testid="video-detail">
  <Alert type="info" showIcon style={{marginBottom:12}} message="视频提交审核后，须经平台审核及发布才能向消费者展示。"/>
  {notice&&<Alert type="success" showIcon style={{marginBottom:12}} message={notice}/>}
  {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error}/>}
  
   {data?.video_purpose==='reward'&&
     <div style={{marginBottom:16}}>
       <RewardCampaignEditor
         key={String(id)}
         versionId={id}
         title={data.title}
         token={token}
         onExpired={onExpired}
         request={api}
         confirmAction={message=>businessDialog.confirm(message)}
       />
     </div>
   }
   {data?.video_purpose==='reward'&&
     <Alert
       type="info"
       showIcon
       style={{marginBottom:16}}
       message={data.delivery_label||'激励视频待核查'}
       description="审核通过不等于已投放。广告预算及奖励规则开放前，不会发放商家激励视频奖励。"
     />
   }
   {!data&&!error?<Spin/>:data&&<>
   <SavedVideoMedia
      key={data.id}
      data={data}
      token={token}
      onExpired={onExpired}
    />

    {data.is_latest_version===false&&
      <Alert
        type="info"
        showIcon
        style={{marginBottom:16}}
        message="当前查看的是历史提交记录"
        description="历史资料仅供查看，请返回视频管理操作最新记录。"
      />
    }

    <div style={{marginTop:24,marginBottom:24}}>
      <h3>历次提交记录</h3>

      <Table
        rowKey="id"
        size="middle"
        pagination={false}
        scroll={{x:650}}
        dataSource={data.version_history||[]}
        columns={[
          {
            title:'视频标题',
            dataIndex:'title',
            render:v=><span style={{
              overflowWrap:'anywhere'
            }}>{v}</span>
          },
          {
            title:'审核状态',
            dataIndex:'review_state',
            width:120,
            render:label
          },
          {
            title:'创建时间',
            dataIndex:'created_at',
            width:180,
            render:formatUtcTime
          },
          {
            title:'操作',
            key:'action',
            width:130,
            render:(_,row)=>
              String(row.id)===String(data.id)
                ?<Tag color="blue">当前查看</Tag>
                :<Button
                  type="link"
                  disabled={busy}
                  onClick={()=>{
                    const params=new URLSearchParams(
                      location.hash.split('?')[1]||''
                    );

                    params.delete('source_version_id');

                    location.hash=
                      '#/videos/'+encodeURIComponent(row.id)
                      +'?'+params.toString();
                  }}
                >查看记录</Button>
          }
        ]}
        locale={{
          emptyText:<Empty description="暂无历史记录"/>
        }}
      />

      {data.version_history_truncated&&
        <Alert
          type="info"
          message="当前展示最近100条记录"
          style={{marginTop:12}}
        />
      }
    </div>



    {data.is_latest_version!==false
      &&data.review_state==='rejected'
      &&data.version_state==='draft'
      &&data.creator_kind==='merchant'
      &&<Alert
        type="warning"
        showIcon
        style={{marginBottom:16}}
        message="该视频可以修改后重新提交审核"
        description="原审核意见和视频记录将继续保留。"
        action={<Button
          type="primary"
          disabled={busy}
          onClick={()=>{
            const params=new URLSearchParams({
              page:'1',
              size:'10',
              source_version_id:String(data.id)
            });

            location.hash='#/videos/new?'+params.toString();
          }}
        >修改后重新提审</Button>}
      />
    }



    {data.is_latest_version!==false
      &&data.version_state==='draft'
      &&data.review_state==='not_requested'
      &&<DraftMetadataEditor
        key={data.id}
        data={data}
        token={token}
        onExpired={onExpired}
        onDirty={onDirty}
        onBusy={onBusy}
        onSaved={()=>{
          setNotice('视频资料已保存');
          setTick(x=>x+1);
        }}
      />
    }


    <Descriptions bordered size="small" column={2} items={[
    {key:'id',label:'视频编号',children:data.video_id||data.id},
    {key:'title',label:'标题',children:data.title},
     {key:'description',label:'视频简介',
      children:data.description||'未填写'},
     {key:'cover',label:'视频封面',
      children:data.cover_saved?'已上传':'未上传'},

    {key:'version_state',label:'视频状态',children:label(data.version_state)},
    {key:'purpose',label:'视频用途',
      children:data.video_purpose==='reward'
        ?'激励视频':data.video_purpose==='ordinary'
        ?'普通短视频':'未知'},
     {key:'rewardDelivery',label:'激励视频投放状态',
      children:data.video_purpose==='reward'
        ?(data.delivery_label||'待核查')
        :'不适用'},
     {key:'rewardMedia',label:'激励媒体核验',
      children:data.video_purpose!=='reward'
        ?'不适用'
        :data.reward_media?.media_verified===true
          ?'已核验，实际时长 '+(
            data.reward_media.duration_ms/1000
          ).toFixed(2)+' 秒'
          :data.reward_media?.inspection_state==='unavailable'
            ?'媒体暂不可用'
            :'尚未完成核验'},
     {key:'review_state',label:'审核状态',children:label(data.review_state)},
    {key:'asset',label:'已上传素材',children:data.asset_uploaded==='1'?'是':'否'},
    {key:'created',label:'创建时间',children:formatUtcTime(data.created_at)}
   ]}/>
   
    <div style={{marginTop:24}}>
      <h3>关联商品</h3>
      <Table
        size="middle"
        rowKey="id"
        pagination={false}
        dataSource={data.linked_products||[]}
        columns={[
          {
            title:'商品名称',
            dataIndex:'name',
            render:v=><span style={{
              overflowWrap:'anywhere'
            }}>{v}</span>
          },
          {
            title:'商品编号',
            dataIndex:'id',
            width:150
          }
        ]}
        locale={{
          emptyText:<Empty description="暂无关联商品"/>
        }}
      />
      {data.linked_products_truncated&&
        <Alert
          type="info"
          message="当前展示前100件关联商品"
        />
      }
    </div>

    <div style={{marginTop:24}}>
      <h3>审核记录</h3>

      {data.review_state==='rejected'&&
        <Alert
          type="error"
          showIcon
          style={{marginBottom:16}}
          message="视频审核未通过"
          description={
            data.review_history?.find(
              x=>['reject','rejected'].includes(x.decision)
            )?.reason||'暂无已记录的拒绝原因'
          }
        />
      }

      {data.submitted_at&&
        <p>
          提交审核时间：
          {formatUtcTime(data.submitted_at)}
        </p>
      }

      {data.review_history_available===false?
        <Alert
          type="warning"
          message="审核历史暂不可查询"
        />:
        <Table
          size="middle"
          rowKey="id"
          pagination={false}
          dataSource={data.review_history||[]}
          columns={[
            {
              title:'审核结果',
              dataIndex:'decision',
              width:120,
              render:v=>
                ['approve','approved'].includes(v)
                  ?<Tag color="green">审核通过</Tag>
                  :['reject','rejected'].includes(v)
                    ?<Tag color="red">审核拒绝</Tag>
                    :label(v)
            },
            {
              title:'审核意见',
              dataIndex:'reason',
              render:v=><div style={{
                whiteSpace:'pre-wrap',
                overflowWrap:'anywhere'
              }}>{v||'—'}</div>
            },
            {
              title:'审核时间',
              dataIndex:'created_at',
              width:180,
              render:formatUtcTime
            }
          ]}
          locale={{
            emptyText:<Empty description={
              data.review_state==='pending_review'
                ?'等待平台审核'
                :'暂无审核决定'
            }/>
          }}
        />
      }
    </div>

    <div style={{marginTop:24}}>
      <h3>发布记录</h3>

      {data.publication_history_available===false?
        <Alert
          type="warning"
          message="发布历史暂不可查询"
        />:
        <Table
          size="middle"
          rowKey="id"
          pagination={false}
          dataSource={data.publication_history||[]}
          columns={[
            {
              title:'操作',
              dataIndex:'action',
              width:120,
              render:v=>({
                publish:'发布视频',
                unpublish:'下架视频'
              })[v]||label(v)
            },
            {
              title:'操作前状态',
              dataIndex:'previous_state',
              render:label
            },
            {
              title:'操作后状态',
              dataIndex:'new_state',
              render:label
            },
            {
              title:'操作时间',
              dataIndex:'created_at',
              width:180,
              render:formatUtcTime
            }
          ]}
          locale={{
            emptyText:<Empty description="暂无发布记录"/>
          }}
        />
      }
    </div>

{canUpload&&<div style={{marginTop:16}}>
    <label className="editor-field">选择视频文件 <VideoMaterialInput token={token} onExpired={onExpired} aria-label="选择视频文件" accept="video/mp4,video/webm,.mp4,.webm" disabled={busy} onChange={e=>setFile(e.target.files?.[0]||null)}/></label>
    <div style={{marginTop:12}}><Button type="primary" aria-label="上传视频素材" disabled={!file||busy} loading={busy} onClick={upload}>上传素材</Button></div>
   </div>}
  </>}
 </Card>;
}

// VE_REWARD_DELIVERY_UI

// VE_MERCHANT_REWARD_STATISTICS_UI
