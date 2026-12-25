import {businessDialog} from "./business-dialog.mjs";
import {formatUtcTime} from './datetime.mjs';
import React,{useEffect,useRef,useState} from 'react';
import {
  Alert,Button,Card,Descriptions,Empty,
  Input,Space,Spin,Table,Tag,Pagination
} from 'antd';
import {
  ArrowLeftOutlined,
  ReloadOutlined,
  MessageOutlined
} from '@ant-design/icons';
import {api} from './api.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>
  e.status===401?'登录凭据错误或会话已失效':
  e.status===403?'没有访问权限':
  e.status===404?'工单不存在':
  e.status===422?'请核对回复内容':
  e.status===503?'客服工单暂不可用':
  '服务暂不可用，请稍后重试';

function StateTag({value}){
  return value==='replied'
    ?<Tag color="green">已回复</Tag>
    :<Tag>{mappedLabel(value,value||'未知状态')}</Tag>;
}

export function SupportInquiryWorkspace({
  token,onExpired,onDirty
}){
  const [items,setItems]=useState([]);
  const [total,setTotal]=useState(null);
  const [page,setPage]=useState(1);
  const [revision,refresh]=useState(0);
  const [error,setError]=useState('');
  const [saved,setSaved]=useState('');
  const [busy,setBusy]=useState(false);
  const [loading,setLoading]=useState(true);
  const [detail,setDetail]=useState(null);
  const [reply,setReply]=useState('');

  const detailRequest=useRef(null);
  const sending=useRef(false);
  const alive=useRef(true);
  const replyKey=useRef(null);

  useEffect(()=>{
    alive.current=true;
    return()=>{
      alive.current=false;
      detailRequest.current?.abort();
      onDirty?.(false);
    };
  },[onDirty]);

  useEffect(()=>{
    onDirty?.(Boolean(reply.trim())||busy);
  },[reply,busy,onDirty]);

  useEffect(()=>{
    const ctrl=new AbortController();

    setLoading(true);
    setError('');
    setItems([]);
    setTotal(null);

    api(
      'admin/support-inquiries?page='+page+'&page_size=20',
      {token,signal:ctrl.signal}
    ).then(list=>{
      if(ctrl.signal.aborted)return;

      if(!Array.isArray(list?.items)||
         !Number.isSafeInteger(list.total)||
         list.total<0){
        throw Error('INVALID_SUPPORT_LIST');
      }

      setItems(list.items);
      setTotal(list.total);

      const last=Math.max(1,Math.ceil(list.total/20));
      if(page>last)setPage(last);

    }).catch(e=>{
      if(ctrl.signal.aborted)return;

      setError(messageFor(e));

      if(e.status===401||e.status===403){
        onExpired();
      }

    }).finally(()=>{
      if(!ctrl.signal.aborted)setLoading(false);
    });

    return()=>ctrl.abort();

  },[token,page,onExpired,revision]);

  async function openDetail(publicId){
    if(sending.current)return;

    if(reply.trim()&&!(await businessDialog.leave('当前回复尚未提交，确定离开？')))return;

    detailRequest.current?.abort();

    const ctrl=new AbortController();
    detailRequest.current=ctrl;

    setBusy(true);
    setError('');
    setSaved('');
    setDetail(null);
    setReply('');
    replyKey.current=null;

    try{
      const d=await api(
        'admin/support-inquiries/detail?public_id='+
        encodeURIComponent(publicId),
        {token,signal:ctrl.signal}
      );

      if(ctrl.signal.aborted)return;

      if(d?.public_id!==publicId){
        throw Error('INVALID_SUPPORT_DETAIL');
      }

      setDetail(d);

    }catch(e){
      if(ctrl.signal.aborted)return;

      setError(messageFor(e));

      if(e.status===401||e.status===403){
        onExpired();
      }

    }finally{
      if(!ctrl.signal.aborted)setBusy(false);
    }
  }

  async function backToList(){
    if(sending.current)return;

    if(reply.trim()&&!(await businessDialog.leave('回复尚未提交，确定返回工单列表？')))return;

    detailRequest.current?.abort();
    setDetail(null);
    setReply('');
    setError('');
    setSaved('');
    replyKey.current=null;
    onDirty?.(false);
    refresh(n=>n+1);
  }

  async function sendReply(){
    if(sending.current||busy||
       !detail?.public_id||!reply.trim())return;

    const publicId=detail.public_id;
    const bodyText=reply.trim();

    if(!replyKey.current||
       replyKey.current.bodyText!==bodyText||
       replyKey.current.publicId!==publicId){

      replyKey.current={
        publicId,
        bodyText,
        key:'admin_'+Date.now().toString(36)+'_'+
          Math.random().toString(36).slice(2,10)
      };
    }

    sending.current=true;
    setBusy(true);
    setError('');
    setSaved('');

    try{
      const d=await api(
        'admin/support-inquiries/reply',
        {
          token,
          body:{
            public_id:publicId,
            body_text:bodyText,
            message_key:replyKey.current.key
          }
        }
      );

      if(!alive.current)return;

      if(d?.public_id!==publicId){
        throw Error('INVALID_SUPPORT_REPLY');
      }

      setDetail(d);
      setReply('');
      replyKey.current=null;
      setSaved('已回复工单');

    }catch(e){
      if(!alive.current)return;

      setError(messageFor(e));

      if(e.status===401||e.status===403){
        onExpired();
      }

    }finally{
      sending.current=false;
      if(alive.current)setBusy(false);
    }
  }

  const notices=<>
    {error&&<Alert
      type="error"
      showIcon
      role="alert"
      message={error}
    />}
    {saved&&<Alert
      type="success"
      showIcon
      message={saved}
      closable
      onClose={()=>setSaved('')}
    />}
  </>;

  if(detail)return (
    <section className="v3-support-workspace">
      <div className="v3-support-heading">
        <div>
          <h1>工单详情</h1>
          <p>用户管理 / 客服工单</p>
        </div>
        <Space wrap>
          <Button
            icon={<ReloadOutlined/>}
            disabled={busy}
            onClick={()=>openDetail(detail.public_id)}
          >刷新详情</Button>
          <Button
            icon={<ArrowLeftOutlined/>}
            disabled={busy}
            onClick={backToList}
          >返回工单列表</Button>
        </Space>
      </div>

      {notices}

      <Card
        title={detail.subject||'工单详情'}
        extra={<StateTag value={detail.state}/>}
      >
        <Descriptions
          bordered
          size="small"
          column={{xs:1,sm:2,lg:3}}
          items={[
            {
              key:'id',
              label:'工单编号',
              children:detail.public_id
            },
            {
              key:'buyer',
              label:'用户编号',
              children:detail.buyer_public_id||'—'
            },
            {
              key:'category',
              label:'咨询分类',
              children:mappedLabel(
                detail.category_code,'其他咨询'
              )
            },
            {
              key:'order',
              label:'关联订单',
              children:detail.order_public_id||'无'
            },
            {
              key:'time',
              label:'创建时间',
              children:detail.created_at
                ?formatUtcTime(detail.created_at):'—'
            }
          ]}
        />
      </Card>

      <Card title="咨询内容">
        <div className="v3-support-message">
          {detail.body_text||'（无补充说明）'}
        </div>
      </Card>

      <Card
        title="沟通记录"
        extra={
          <span className="v3-record-count">
            共 {(detail.posts||[]).length} 条已读取记录
          </span>
        }
      >
        {(detail.posts||[]).length?
          <div className="v3-support-history">
            {(detail.posts||[]).map((p,i)=>
              <article
                className="v3-support-post"
                key={p.id||p.message_key||i}
              >
                <div className="v3-support-post-meta">
                  <MessageOutlined/>
                  <span>{formatUtcTime(p.created_at)}</span>
                </div>
                <div className="v3-support-message">
                  {p.body_text}
                </div>
              </article>
            )}
          </div>:
          <Empty description="暂无沟通记录"/>
        }
      </Card>

      <Card title="回复工单">
        <label htmlFor="cs-reply">回复内容</label>
        <Input.TextArea
          id="cs-reply"
          aria-label="客服回复内容"
          placeholder="请输入需要回复给消费者的内容"
          value={reply}
          disabled={busy}
          onChange={e=>setReply(e.target.value)}
          autoSize={{minRows:4,maxRows:10}}
          style={{margin:'8px 0 12px'}}
        />
        <div className="v3-support-reply-footer">
          <span className="v3-record-count">
            已输入 {reply.length} 个字符
          </span>
          <Button
            type="primary"
            aria-label="提交客服回复"
            loading={busy}
            disabled={!reply.trim()}
            onClick={sendReply}
          >提交回复</Button>
        </div>
      </Card>
    </section>
  );

  return (
    <section className="v3-support-workspace">
      <div className="v3-support-heading">
        <div>
          <h1>客服工单</h1>
          <p>处理消费者提交的站内咨询</p>
        </div>
        <Button
          icon={<ReloadOutlined/>}
          disabled={busy||loading}
          onClick={()=>refresh(n=>n+1)}
        >刷新列表</Button>
      </div>

      <Card>
        <p className="v3-user-note">
          消费者在客服中心提交的站内工单在此处理。
          常见问题走帮助中心，不依赖第三方在线客服 SDK。
        </p>
      </Card>

      {notices}

      <Card title="工单列表">
        <Table
          scroll={{x:'max-content'}}
          rowKey="public_id"
          size="small"
          loading={loading||busy}
          pagination={false}
          dataSource={items}
          locale={{
            emptyText:error?'工单读取失败':
              <Empty description="暂无工单"/>
          }}
          columns={[
            {title:'工单编号',dataIndex:'public_id'},
            {title:'咨询主题',dataIndex:'subject'},
            {title:'用户编号',dataIndex:'buyer_public_id'},
            {
              title:'分类',
              dataIndex:'category_code',
              render:v=>mappedLabel(v,'其他咨询')
            },
            {
              title:'状态',
              dataIndex:'state',
              render:v=><StateTag value={v}/>
            },
            {
              title:'提交时间',
              dataIndex:'created_at',
              render:formatUtcTime
            },
            {
              title:'操作',
              key:'ops',
              fixed:'right',
              render:(_,r)=><Button
                type="link"
                disabled={busy}
                aria-label={'查看工单 '+r.subject}
                onClick={()=>openDetail(r.public_id)}
              >查看并回复</Button>
            }
          ]}
        />

        <div className="v3-user-pagination">
          <span>
            {total===null?'总数未读取':'共 '+total+' 条记录'}
          </span>
          <Pagination
            aria-label="客服工单分页"
            current={page}
            pageSize={20}
            total={Math.min(total??0,200000)}
            showSizeChanger={false}
            showQuickJumper
            showLessItems
            disabled={loading||busy||total===null}
            onChange={setPage}
          />
        </div>
      </Card>
    </section>
  );
}
