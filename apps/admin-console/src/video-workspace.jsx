import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState,useRef} from 'react';
import {Modal,Alert,Button,Card,Descriptions,Empty,Input,Space,Spin,Table,Tag,Pagination} from 'antd';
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
  if(e.message==='VIDEO_OPERATION_DISABLED')return '视频审核或发布未开放';
  if(e.message==='VIDEO_POLICY_UNAVAILABLE')return '当前环境未授权审核或发布';
  return '视频服务暂不可用';
 }
 return '服务暂不可用，请稍后重试';
};

export function VideoWorkspace({token,onExpired,onDirty}){
 const [route,setRoute]=useState(()=>parseVideoRoute(location.hash)||{id:null,page:1,size:10});
 const go=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);setRoute(parseVideoRoute(location.hash)||{id:null,page:1,size:10});},[]);
 useEffect(()=>{if(!parseVideoRoute(location.hash))go(videoRoute(null,1,10),true);const sync=()=>setRoute(parseVideoRoute(location.hash)||{id:null,page:1,size:10});window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[go]);
 if(route.invalid)return <Card title="视频审核"><Alert type="error" showIcon message="视频版本编号无效"/><Button aria-label="返回视频审核列表" onClick={()=>go(videoRoute(null,route.page,route.size))}>返回列表</Button></Card>;
 if(route.id)return <VideoDetail id={route.id} token={token} onExpired={onExpired} onDirty={onDirty} onBack={()=>go(videoRoute(null,route.page,route.size))}/>;
 return <VideoList route={route} token={token} onExpired={onExpired} onOpen={(id,page,size)=>go(videoRoute(id,page,size))} onPage={(page,size)=>go(videoRoute(null,page,size),true)}/>;
}

function VideoList({route,token,onExpired,onOpen,onPage}){
 const [rows,setRows]=useState([]),[busy,setBusy]=useState(true),[error,setError]=useState(''),[total,setTotal]=useState(0),[refresh,setRefresh]=useState(0);
 const page=route?.page||1,size=route?.size||10;
 useEffect(()=>{const ctrl=new AbortController();setBusy(true);setError('');
  api('admin/video-lifecycle?page='+page+'&page_size='+size,{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw new Error('INVALID_LIST');setTotal(d.total);setRows(d.items);}).catch(e=>{if(!ctrl.signal.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();},[token,page,size,refresh,onExpired]);
 const columns=[
  {title:'版本编号',dataIndex:'id'},
  {title:'商家编号',dataIndex:'merchant_public_id'},
  {title:'内容编号',dataIndex:'content_key'},
  {title:'版本',dataIndex:'version_key'},
  {title:'标题',dataIndex:'title'},
  {title:'视频用途',dataIndex:'video_purpose',
    render:v=><Tag color={v==='reward'?'orange':'default'}>
      {v==='reward'?'激励视频':v==='ordinary'?'普通短视频':'未知'}
    </Tag>},

   {title:'所属分类',dataIndex:'category_name',
    render:value=>value||'未分类'},
   {title:'推荐状态',dataIndex:'is_recommended',
    render:value=>Number(value)===1
      ?<Tag color="success">已推荐</Tag>
      :<Tag>未推荐</Tag>},

  {title:'版本状态',dataIndex:'version_state',render:v=><Tag color={v==='approved'||v==='published'?'green':v==='pending_review'?'orange':v==='rejected'?'red':'default'}>{label(v)}</Tag>},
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
  {title:'审核状态',dataIndex:'review_state',render:v=><Tag color={v==='approved'||v==='published'?'green':v==='pending_review'?'orange':v==='rejected'?'red':'default'}>{label(v)}</Tag>},
  {title:'操作',key:'detail',render:(_,r)=><Button type="link" aria-label={'审核视频版本 '+r.id} onClick={()=>onOpen(r.id,page,size)}>审核</Button>}
 ];
 return <Card className="v3-video-list" title="视频待审核" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新" autoInsertSpace={false} disabled={busy} onClick={()=>setRefresh(x=>x+1)}>刷新</Button></Space>}>
  <Alert type="info" showIcon style={{marginBottom:12}} message="审核通过不会自动发布。发布与紧急下架需单独操作，不执行奖励，也不签发消费者播放地址。"/>
  {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error} action={<Button size="small" aria-label="重试加载视频审核列表" onClick={()=>setRefresh(x=>x+1)}>重试</Button>}/>}
  <Table size="small" scroll={{x:'max-content'}} rowKey="id" loading={busy} columns={columns} dataSource={rows} pagination={false} locale={{emptyText:busy?'加载中':error?'视频审核列表加载失败':<Empty description="暂无视频版本"/>}}/>
  
<div className="v3-user-pagination">
 <span data-testid="page-summary">
  {error?'总数未读取':'共 '+total+' 条视频版本'}
 </span>
 <Pagination
  aria-label="视频审核分页"
  current={page}
  pageSize={size}
  total={error?0:Math.min(total,10000*size)}
  pageSizeOptions={[10,20,50,100]}
  showSizeChanger
  showQuickJumper
  showLessItems
  disabled={busy||Boolean(error)}
  onChange={(p,s)=>onPage(s===size?p:1,s)}
 />
</div>

 </Card>;
}



function ReviewVideoPreview({id,token,hasAsset,onExpired}){
 const [url,setUrl]=useState('');
 const [loading,setLoading]=useState(false);
 const [error,setError]=useState('');
 const [meta,setMeta]=useState(null);

 const requestRef=useRef(null);
 const objectRef=useRef('');

 useEffect(()=>{
   setUrl('');
   setError('');
   setMeta(null);
   setLoading(false);

   return()=>{
     requestRef.current?.abort();
     requestRef.current=null;

     if(objectRef.current){
       URL.revokeObjectURL(objectRef.current);
       objectRef.current='';
     }
   };
 },[id,token,hasAsset]);

 async function load(){
   if(!hasAsset||requestRef.current)return;

   const ctrl=new AbortController();
   requestRef.current=ctrl;

   setLoading(true);
   setError('');
   setMeta(null);

   try{
     const response=await fetch(
       '/api/v1/admin/video-review-preview?version_id='+
       encodeURIComponent(id),
       {
         method:'GET',
         headers:{Authorization:'Bearer '+token},
         signal:ctrl.signal,
         cache:'no-store'
       }
     );

     if(!response.ok){
       if(response.status===401)onExpired();

       const errors={
         401:'登录已失效，请重新登录',
         403:'没有视频素材预览权限',
         404:'视频文件不存在或尚未上传',
         409:'视频文件完整性校验失败',
         503:'视频存储服务暂不可用'
       };

       throw new Error(
         errors[response.status]||'视频读取失败'
       );
     }

     const mime=(response.headers.get('content-type')||'')
       .split(';')[0].trim();

     if(!['video/mp4','video/webm'].includes(mime)){
       throw new Error('不支持的视频格式');
     }

     const maxBytes=64*1024*1024;

     const declared=Number(
       response.headers.get('content-length')||0
     );

     if(declared>maxBytes){
       throw new Error(
         '当前审核播放器暂支持64MB以内的视频'
       );
     }

     if(!response.body){
       throw new Error('当前浏览器不支持视频读取');
     }

     const reader=response.body.getReader();
     const chunks=[];
     let bytes=0;

     try{
       while(true){
         const {done,value}=await reader.read();
         if(done)break;

         bytes+=value.byteLength;

         if(bytes>maxBytes){
           await reader.cancel();

           throw new Error(
             '视频超过当前64MB预览限制'
           );
         }

         chunks.push(value);
       }
     }finally{
       reader.releaseLock();
     }

     if(!bytes||(declared&&bytes!==declared)){
       throw new Error('视频文件读取不完整');
     }

     if(ctrl.signal.aborted)return;

     const next=URL.createObjectURL(
       new Blob(chunks,{type:mime})
     );

     if(objectRef.current){
       URL.revokeObjectURL(objectRef.current);
     }

     objectRef.current=next;
     setUrl(next);
     setMeta({bytes});

   }catch(e){
     if(!ctrl.signal.aborted){
       setError(e.message||'视频预览失败');
     }
   }finally{
     if(requestRef.current===ctrl){
       requestRef.current=null;
       setLoading(false);
     }
   }
 }

 return <>
   <div className="v4-video-stage">
     {url
       ?<video
          key={url}
          src={url}
          controls
          playsInline
          preload="metadata"
          onLoadedMetadata={e=>{
            const v=e.currentTarget;
            setMeta(m=>({
              ...m,
              width:v.videoWidth,
              height:v.videoHeight,
              duration:v.duration
            }));
          }}
          onError={()=>setError(
            '当前浏览器无法解码此视频'
          )}
        />
       :<div>
          <strong>{hasAsset
            ?'视频素材预览'
            :'尚未上传视频素材'}</strong>
          <p>{hasAsset
            ?'按原始比例完整播放'
            :'当前没有可审核的视频文件'}</p>

          {hasAsset&&<Button
            type="primary"
            loading={loading}
            onClick={load}
            style={{marginTop:16}}
          >加载视频</Button>}
        </div>}
   </div>

   {error&&<Alert
     type="error"
     showIcon
     message={error}
   />}

   {meta&&<Descriptions
     size="small"
     column={2}
     items={[
       {
         key:'resolution',
         label:'实际分辨率',
         children:meta.width&&meta.height
           ?meta.width+' × '+meta.height:'—'
       },
       {
         key:'duration',
         label:'视频时长',
         children:Number.isFinite(meta.duration)
           ?meta.duration.toFixed(1)+' 秒':'—'
       },
       {
         key:'size',
         label:'文件大小',
         children:(meta.bytes/1024/1024).toFixed(2)+' MB'
       }
     ]}
   />}
 </>;
}

function VideoDetail({id,token,onExpired,onDirty,onBack}){
 const actionLock=useRef(false);
 const [data,setData]=useState(null);
 const [error,setError]=useState('');
 const [busy,setBusy]=useState(false);
 const [notice,setNotice]=useState('');
 const [reason,setReason]=useState('');
 const [rejectOpen,setRejectOpen]=useState(false);
 const [tick,setTick]=useState(0);

 useEffect(()=>{
   const ctrl=new AbortController();
   setData(null);
   setError('');

   api('admin/video-lifecycle?version_id='+encodeURIComponent(id),
       {token,signal:ctrl.signal})
     .then(d=>{
       if(!ctrl.signal.aborted)setData(d.item);
     })
     .catch(e=>{
       if(ctrl.signal.aborted)return;
       setError(messageFor(e));
       if(e.status===401||e.status===403)onExpired();
     });

   return()=>ctrl.abort();
 },[id,token,onExpired,tick]);

 useEffect(()=>{
   onDirty?.(Boolean(reason.trim())||busy);
   return()=>onDirty?.(false);
 },[reason,busy,onDirty]);

 const pending=data?.review_state==='pending_review'
     &&Boolean(data?.review_id);

 const hasAsset=String(data?.asset_uploaded)==='1';

 const reviewEnabled=data?.review_operations_enabled===true;
 const publicationEnabled=data?.publication_operations_enabled===true;

 const canDecide=pending&&reviewEnabled&&hasAsset;

 const canPublish=data?.video_purpose==='ordinary'
     &&data?.review_state==='approved'
     &&data?.version_state!=='published'
     &&Boolean(data?.review_id)
     &&hasAsset&&publicationEnabled;

 const canUnpublish=data?.version_state==='published'
     &&Boolean(data?.review_id)&&publicationEnabled;

 async function decide(decision){
   if(actionLock.current||busy||!canDecide)return;
   if(!['approved','rejected'].includes(decision))return;

   const text=decision==='approved'?'':reason.trim();

   if(decision==='rejected'&&!text){
     setError('请填写拒绝原因');
     return;
   }

   actionLock.current=true;
   setBusy(true);
   setError('');
   setNotice('');

   try{
     const result=await api('admin/video-reviews/decide',{
       token,
       body:{
         review_id:data.review_id,
         decision,
         reason:text
       }
     });

     setNotice(result.state==='approved'
       ?(data.video_purpose==='reward'
          ?'审核通过，待配置投放'
          :'审核通过，尚未发布')
       :'已拒绝审核');

     setRejectOpen(false);
     setReason('');
     setData(null);
     setTick(n=>n+1);

   }catch(e){
     setError(messageFor(e));
     if(e.status===401||e.status===403)onExpired();
   }finally{
     actionLock.current=false;
     setBusy(false);
   }
 }

 async function publish(action){
   // VE_REWARD_PUBLICATION_NOTICE
   if(action==='publish'&&data?.video_purpose!=='ordinary'){
     return;
   }

   if(actionLock.current||busy)return;
   if(action==='publish'&&!canPublish)return;
   if(action==='unpublish'&&!canUnpublish)return;
   if(!['publish','unpublish'].includes(action))return;

   actionLock.current=true;
   setBusy(true);
   setError('');
   setNotice('');

   try{
     const result=await api('admin/video-publication/'+action,{
       token,body:{review_id:data.review_id}
     });

     setNotice(result.state==='published'
       ?'已发布':'已下架');

     setData(null);
     setTick(n=>n+1);

   }catch(e){
     setError(messageFor(e));
     if(e.status===401||e.status===403)onExpired();
   }finally{
     actionLock.current=false;
     setBusy(false);
   }
 }

 function confirmApprove(){
   Modal.confirm({
     title:'审核通过',
     content:data?.video_purpose==='reward'
        ?'确认通过审核？通过后进入待配置投放状态，不会自动发放奖励。'
        :'确认通过该视频审核？审核通过后仍需单独发布。',
     okText:'确认通过',
     cancelText:'取消',
     onOk:()=>decide('approved')
   });
 }

 function confirmPublish(action){
   Modal.confirm({
     title:action==='publish'?'发布视频':'紧急下架',
     content:action==='publish'
       ?'确认发布该视频？'
       :'确认下架该视频？',
     okText:'确认',
     cancelText:'取消',
     onOk:()=>publish(action)
   });
 }

 async function leave(){
   if(actionLock.current||busy)return;
   if(reason.trim()&&!(await businessDialog.leave('拒绝原因尚未提交，确定返回？')))return;
   onDirty?.(false);
   onBack();
 }

 return <div className="v4-video-review">
   <Card title="视频审核详情"
     extra={<Space>
       <Button disabled={busy} onClick={async ()=>{
         if(reason.trim()&&!(await businessDialog.danger('拒绝原因尚未提交，确定刷新？')))return;
         setReason('');
         setRejectOpen(false);
         setTick(n=>n+1);
       }}>刷新详情</Button>
       <Button disabled={busy} onClick={leave}>返回列表</Button>
     </Space>}>

     {notice&&<Alert type="success" showIcon message={notice}/>}
     {error&&<Alert type="error" showIcon message={error}/>}

     {!data&&!error&&<Spin/>}

     {data&&<>
       <div className="v4-video-overview">
         <section>
           <h3>视频素材</h3>

           
           <ReviewVideoWithMetadata
             key={id}
             id={id}
             token={token}
             hasAsset={hasAsset}
             onExpired={onExpired}
           />

           {!hasAsset&&<Alert
             type="warning"
             showIcon
             message="缺少视频素材，不能审核通过"
           />}
         </section>

         <section>
           <h3>基本信息</h3>
           <Descriptions bordered size="small" column={1}
             items={[
               {key:'title',label:'视频标题',children:data.title},
               {key:'merchant',label:'所属商家',children:data.merchant_name||data.merchant_public_id},
               {key:'purpose',label:'视频用途',
                children:data.video_purpose==='reward'
                  ?'激励视频':data.video_purpose==='ordinary'
                  ?'普通短视频':'未知'},
               {key:'creator',label:'发布人编号',children:data.creator_public_id||'—'},
               {key:'creator_kind',label:'发布主体类型',children:({
                 merchant:'商家',
                 talent:'达人',
                 creator:'创作者'
               })[data.creator_kind]||data.creator_kind||'—'},
               {key:'submitted',label:'提交审核时间',children:data.submitted_at?formatUtcTime(data.submitted_at):'尚未提交'},
               {key:'content',label:'内容编号',children:data.content_key},
               {key:'version',label:'版本编号',children:data.version_key},
               {key:'state',label:'版本状态',children:label(data.version_state)},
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
     {key:'review',label:'审核状态',children:label(data.review_state)},
               {key:'created',label:'创建时间',children:formatUtcTime(data.created_at)}
             ]}
           />
         </section>
       </div>
     </>}
   </Card>

   
   {data&&<Card
     className="v4-video-products"
     title="关联商品"
     extra={<span className="v4-video-count">
       {Array.isArray(data.linked_products)
         ?'共 '+data.linked_products.length+
           (data.linked_products_truncated?'+':'')+' 件'
         :'暂不可查询'}
     </span>}>

     {Array.isArray(data.linked_products)
       ?<Table
          size="small"
          rowKey="id"
          pagination={data.linked_products.length>10
            ?{pageSize:10,showSizeChanger:false}
            :false}
          scroll={{x:'max-content'}}
          dataSource={data.linked_products}
          locale={{emptyText:'暂无关联商品'}}
          columns={[
            {
              title:'商品编号',
              dataIndex:'id',
              width:130
            },
            {
              title:'商品名称',
              dataIndex:'name'
            },
            {
              title:'商品状态',
              dataIndex:'status',
              render:v=><Tag color={
                String(v)==='1'?'green':'default'
              }>{String(v)==='1'
                ?'启用'
                :String(v)==='0'?'停用':String(v??'—')
              }</Tag>
            },
            {
              title:'商品审核状态',
              dataIndex:'review_status',
              render:v=>label(v)
            },
            {
              title:'发布时间',
              dataIndex:'published_at',
              render:v=>v?formatUtcTime(v):'—'
            }
          ]}
        />
       :<Alert
          type="warning"
          showIcon
          message="关联商品数据暂不可查询"
        />}

     {data.linked_products_truncated&&<Alert
       type="info"
       showIcon
       message="当前仅展示前100件关联商品"
     />}
   </Card>}

{data?.video_purpose==='reward'&&
      <Alert
        type="warning"
        showIcon
        style={{marginBottom:16}}
        message="商家激励视频投放尚未开放"
        description="当前可以审核视频素材。奖励投放开放后，才能发布至消费者激励专区。"
      />
   }

   {data&&<Card title="审核记录">
     {data.review_history_available===true
       ?<Table
         size="small"
         rowKey="id"
         pagination={false}
         scroll={{x:'max-content'}}
         dataSource={data.review_history||[]}
         locale={{emptyText:'暂无审核决定记录'}}
         columns={[
           {title:'审核时间',dataIndex:'created_at',render:formatUtcTime},
           {title:'审核人编号',dataIndex:'reviewer_public_id'},
           {title:'审核结果',dataIndex:'decision',
            render:v=><Tag color={v==='approved'?'green':'red'}>{label(v)}</Tag>},
           {title:'审核说明',dataIndex:'reason',render:v=>v||'—'}
         ]}
       />
       :<Alert type="warning" showIcon message="审核记录暂不可查询"/>}
   </Card>}

   
   {data&&<Card title="发布及下架记录">
     {data.publication_history_available===true
       ?<Table
          size="small"
          rowKey="id"
          pagination={(data.publication_history||[]).length>10
            ?{pageSize:10,showSizeChanger:false}
            :false}
          scroll={{x:'max-content'}}
          dataSource={data.publication_history||[]}
          locale={{emptyText:'暂无发布及下架记录'}}
          columns={[
            {
              title:'操作时间',
              dataIndex:'created_at',
              render:formatUtcTime
            },
            {
              title:'操作人编号',
              dataIndex:'actor_public_id'
            },
            {
              title:'操作类型',
              dataIndex:'action',
              render:v=>v==='publish'
                ?'发布'
                :v==='unpublish'?'下架':v
            },
            {
              title:'操作前状态',
              dataIndex:'previous_state',
              render:v=>label(v)
            },
            {
              title:'操作后状态',
              dataIndex:'new_state',
              render:v=><Tag color={
                v==='published'?'green':'default'
              }>{label(v)}</Tag>
            }
          ]}
        />
       :<Alert
          type="warning"
          showIcon
          message="发布记录暂不可查询"
        />}
   </Card>}

{data&&<div className="v4-video-actions">
     <div className="v4-video-action-state">
       <Tag color={pending?'orange':'default'}>
         {label(data.review_state)}
       </Tag>
       <span>{pending&&!reviewEnabled
         ?'当前环境尚未授权审核操作'
         :pending&&!hasAsset
           ?'缺少真实视频素材'
           :'请核对视频内容及业务状态'}</span>
     </div>

     <Space wrap size={12}>
       <Button disabled={busy} onClick={leave}>返回列表</Button>

       {pending&&<>
         <Button danger
           disabled={!canDecide||busy}
           onClick={()=>setRejectOpen(true)}>拒绝审核</Button>

         <Button type="primary"
           disabled={!canDecide||busy}
           onClick={confirmApprove}>审核通过</Button>
       </>}

       {canPublish&&<Button disabled={(!canPublish)||(busy)||(!publicationEnabled)||(data?.video_purpose!=='ordinary')} type="primary"
         loading={busy}
         title={data?.video_purpose==='reward'
           ?'商家激励视频奖励投放尚未开放'
           :undefined}
         onClick={()=>confirmPublish('publish')}>发布视频</Button>}

       {canUnpublish&&<Button danger
         loading={busy}
         onClick={()=>confirmPublish('unpublish')}>紧急下架</Button>}
     </Space>
   </div>}

   <Modal title="拒绝审核"
     open={rejectOpen}
     okText="确认拒绝"
     cancelText="取消"
     confirmLoading={busy}
     okButtonProps={{danger:true,disabled:!reason.trim()}}
     closable={!busy}
     maskClosable={!busy}
     onCancel={()=>{
       if(busy)return;
       setRejectOpen(false);
       setReason('');
     }}
     onOk={()=>decide('rejected')} centered={true}>
     <p>拒绝原因（必填）</p>
     <Input.TextArea
       aria-label="拒绝原因"
       placeholder="请说明不符合审核要求的具体原因"
       maxLength={500}
       rows={4}
       showCount
       disabled={busy}
       value={reason}
       onChange={e=>setReason(e.target.value)}
     />
   </Modal>
 </div>;
}



function ReviewVideoWithMetadata(props){
 const ReactModule=React;

 const token=props.token;

 const item=props.data||props.item||
   props.record||props.detail||props.row||null;

 const rawId=props.versionId??props.version_id??
   props.id??item?.id;

 const id=rawId==null?'':String(rawId);

 const [metadata,setMetadata]=ReactModule.useState(null);
 const [cover,setCover]=ReactModule.useState('');
 const [error,setError]=ReactModule.useState('');
 const [loading,setLoading]=ReactModule.useState(false);
 const [retry,setRetry]=ReactModule.useState(0);

 ReactModule.useEffect(()=>{
   const ctrl=new AbortController();

   let objectUrl='';

   setMetadata(null);
   setCover('');
   setError('');
   setLoading(false);

   if(!token||!/^[1-9][0-9]{0,19}$/.test(id)){
     setError('未能识别当前视频资料');
     return;
   }

   setLoading(true);

   const headers={
     Authorization:'Bearer '+token,
     Accept:'application/json'
   };

   async function load(){
     try{
       const response=await fetch(
         '/api/v1/admin/video-lifecycle?version_id='+
         encodeURIComponent(id),
         {
           headers,
           signal:ctrl.signal,
           cache:'no-store'
         }
       );

       if(!response.ok){
         throw new Error('DETAIL_FAILED');
       }

       const result=await response.json();

       const detail=result?.data?.item;

       if(!detail||String(detail.id)!==id){
         throw new Error('INVALID_DETAIL');
       }

       if(ctrl.signal.aborted)return;

       setMetadata(detail);

       if(!detail.cover_saved)return;

       const imageResponse=await fetch(
         '/api/v1/admin/video-media/cover?version_id='+
         encodeURIComponent(id),
         {
           headers:{
             Authorization:'Bearer '+token
           },
           signal:ctrl.signal,
           cache:'no-store'
         }
       );

       if(!imageResponse.ok){
         throw new Error('COVER_FAILED');
       }

       const blob=await imageResponse.blob();

       if(![
         'image/jpeg','image/png','image/webp'
       ].includes(blob.type)
         ||blob.size<1
         ||blob.size>5*1024*1024){
         throw new Error('INVALID_COVER');
       }

       if(ctrl.signal.aborted)return;

       objectUrl=URL.createObjectURL(blob);

       setCover(objectUrl);

     }catch(e){
       if(ctrl.signal.aborted)return;

       setError(
         e.message==='COVER_FAILED'||
         e.message==='INVALID_COVER'
           ?'视频封面加载失败'
           :'视频资料加载失败'
       );

     }finally{
       if(!ctrl.signal.aborted){
         setLoading(false);
       }
     }
   }

   load();

   return()=>{
     ctrl.abort();

     if(objectUrl){
       URL.revokeObjectURL(objectUrl);
     }
   };

 },[id,token,retry]);

 return <>
   <section
     aria-label="视频审核资料"
     style={{marginBottom:20}}
   >
     <h3 style={{marginBottom:16}}>视频资料</h3>

     <div style={{
       display:'grid',
       gridTemplateColumns:
         'repeat(auto-fit,minmax(min(100%,260px),1fr))',
       gap:20,
       alignItems:'start'
     }}>
       <div>
         <div style={{marginBottom:8}}>视频封面</div>

         <div style={{
           aspectRatio:'16 / 9',
           background:'#fafafa',
           border:'1px solid #e8e8e8',
           borderRadius:6,
           overflow:'hidden',
           display:'flex',
           alignItems:'center',
           justifyContent:'center'
         }}>
           {cover?
             <img
               src={cover}
               alt="商家上传的视频封面"
               style={{
                 width:'100%',
                 height:'100%',
                 objectFit:'contain'
               }}
             />:
             <span style={{color:'#595959'}}>
               {loading?'正在加载':
                 error?'封面暂不可显示':
                 metadata?.cover_saved
                   ?'封面暂不可显示'
                   :'商家未上传封面'}
             </span>
           }
         </div>
       </div>

       <div>
         <div style={{marginBottom:8}}>视频简介</div>

         <div style={{
           minHeight:100,
           padding:16,
           background:'#fafafa',
           border:'1px solid #e8e8e8',
           borderRadius:6,
           whiteSpace:'pre-wrap',
           overflowWrap:'anywhere',
           lineHeight:1.8
         }}>
           {loading&&!metadata?'正在加载':
             metadata
               ?metadata.description||'商家未填写简介'
               :'视频简介暂不可查询'}
         </div>
       </div>
     </div>

     {error&&
       <div
         role="alert"
         style={{
           marginTop:12,
           color:'#a8071a'
         }}
       >
         {error}

         <button
           type="button"
           onClick={()=>setRetry(x=>x+1)}
           style={{marginLeft:12}}
         >
           重新加载
         </button>
       </div>
     }
   </section>

   <ReviewVideoPreview {...props}/>
 </>;
}


// VE_REWARD_DELIVERY_UI
