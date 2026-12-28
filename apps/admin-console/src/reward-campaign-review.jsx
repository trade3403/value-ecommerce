import React,{useState,useEffect,useRef} from 'react';
import {
  Alert,Button,Descriptions,Form,Input,
  Modal,Select,Space,Table,Tag
} from 'antd';
import {formatUtcTime} from './datetime.mjs';

const states={
  pending_review:'待审核',
  approved:'审核通过',
  rejected:'审核拒绝'
};

const parties={
  merchant:'商家承担',
  platform:'平台承担'
};

const units={
  reward_units:'消费值',
  cny_fen:'人民币（分）'
};

export default function RewardCampaignReviewEditor({
  token,onExpired,request,confirmAction
}){
  const [open,setOpen]=useState(false);
  const [state,setState]=useState('pending_review');
  const [page,setPage]=useState(1);
  const [size,setSize]=useState(20);
  const [items,setItems]=useState([]);
  const [total,setTotal]=useState(0);
  const [busy,setBusy]=useState(false);
  const [saving,setSaving]=useState(false);
  const [error,setError]=useState('');
  const [selected,setSelected]=useState(null);
  const [reason,setReason]=useState('');
  const [tick,setTick]=useState(0);

  const lock=useRef(false);
  const mounted=useRef(true);

  useEffect(()=>{
    mounted.current=true;
    return ()=>{mounted.current=false;};
  },[]);

  useEffect(()=>{
    if(!open)return;

    const ctrl=new AbortController();

    setBusy(true);
    setError('');
    setItems([]);
    setTotal(0);
    setSelected(null);
    setReason('');

    const query=new URLSearchParams({
      page:String(page),
      page_size:String(size),
      state
    });

    request(
      'admin/reward-campaign-reviews?'+query,
      {token,signal:ctrl.signal}
    ).then(result=>{
      if(ctrl.signal.aborted)return;

      const count=Number(result.total);

      if(
        !Array.isArray(result.items)||
        !Number.isSafeInteger(count)||
        count<0||
        result.page!==page||
        result.page_size!==size||
        result.delivery_enabled!==false
      ){
        throw new Error('INVALID_REVIEW_LIST');
      }

      for(const item of result.items){
        if(
          typeof item.id!=='string'||
          typeof item.merchant_id!=='string'||
          typeof item.campaign_id!=='string'||
          !Number.isSafeInteger(item.config_revision)||
          !states[item.state]||
          !item.config||
          item.delivery_enabled!==false||
          item.reward_enabled!==false
        ){
          throw new Error('INVALID_REVIEW_ITEM');
        }
      }

      setItems(result.items);
      setTotal(count);

    }).catch(e=>{
      if(ctrl.signal.aborted)return;

      setError('广告审核列表读取失败，请重试');

      if(e.status===401)onExpired?.();

    }).finally(()=>{
      if(!ctrl.signal.aborted)setBusy(false);
    });

    return ()=>ctrl.abort();

  },[open,state,page,size,tick,token]);

  async function decide(decision){
    if(
      lock.current||
      selected?.state!=='pending_review'
    )return;

    const message=reason.trim();

    if(decision==='rejected'&&!message){
      setError('请填写审核拒绝原因');
      return;
    }

    lock.current=true;
    setSaving(true);

    try{
      if(!(await confirmAction(
        decision==='approved'
          ?'确认通过本次广告投放审核？通过后不会自动启动投放。'
          :'确认拒绝本次广告投放申请？'
      )))return;

      setError('');

      const result=await request(
        'admin/reward-campaign-reviews/decide',
        {
          token,
          body:{
            merchant_id:selected.merchant_id,
            campaign_id:selected.campaign_id,
            config_revision:selected.config_revision,
            decision,
            reason:message
          }
        }
      );

      if(!mounted.current)return;

      if(
        result.item?.id!==selected.id||
        result.item?.state!==decision||
        result.delivery_enabled!==false||
        result.reward_enabled!==false||
        result.budget_reserved!==false
      ){
        throw new Error('INVALID_REVIEW_RESULT');
      }

      setSelected(null);
      setReason('');
      setTick(value=>value+1);

    }catch(e){
      if(!mounted.current)return;

      setError('审核结果未确认，请重新查询最新状态后操作。');

      // Prevent retry against a stale review.
      setSelected(null);

      if(e.status===401)onExpired?.();

    }finally{
      lock.current=false;
      if(mounted.current)setSaving(false);
    }
  }

  async function close(){
    if(lock.current)return;

    lock.current=true;

    try{
      if(
        reason.trim()&&
        !(await confirmAction('审核意见尚未保存，确定关闭？'))
      )return;

      setOpen(false);
      setSelected(null);
      setReason('');
      setError('');

    }finally{
      lock.current=false;
    }
  }

  const columns=[
    {
      title:'商家编号',
      dataIndex:'merchant_public_id'
    },
    {
      title:'广告当前名称',
      dataIndex:'campaign_name',
      ellipsis:true
    },
    {
      title:'配置版本',
      dataIndex:'config_revision',
      width:100
    },
    {
      title:'审核状态',
      dataIndex:'state',
      width:110,
      render:value=><Tag color={
        value==='approved'?'green':
        value==='rejected'?'red':'gold'
      }>{states[value]}</Tag>
    },
    {
      title:'提交时间',
      dataIndex:'created_at',
      width:175,
      render:formatUtcTime
    },
    {
      title:'操作',
      width:100,
      render:(_,item)=><Button
        type="link"
        disabled={saving}
        onClick={async ()=>{
          if(
            reason.trim()&&
            !(await confirmAction('放弃当前未保存的审核意见？'))
          )return;

          setSelected(item);
          setReason('');
          setError('');
        }}
      >
        {item.state==='pending_review'?'审核':'查看'}
      </Button>
    }
  ];

  const config=selected?.config;

  return <>
    <Button onClick={()=>setOpen(true)}>
      广告投放审核
    </Button>

    <Modal
      title="商家广告投放审核"
      open={open}
      centered
      width={1100}
      maskClosable={false}
      closable={!saving}
      keyboard={!saving}
      onCancel={close}
      footer={[
        <Button
          key="close"
          disabled={saving}
          onClick={close}
        >关闭</Button>
      ]}
    >
      <div style={{
        maxHeight:'70vh',
        overflowY:'auto',
        paddingRight:8
      }}>
        <Alert
          type="info"
          showIcon
          message="审核广告投放配置，不等于启动广告投放"
          style={{marginBottom:16}}
        />

        <Space wrap style={{marginBottom:16}}>
          <Select
            aria-label="广告审核状态"
            value={state}
            disabled={saving}
            style={{width:160}}
            options={[
              {value:'pending_review',label:'待审核'},
              {value:'approved',label:'审核通过'},
              {value:'rejected',label:'审核拒绝'},
              {value:'all',label:'全部记录'}
            ]}
            onChange={async value=>{
              if(
                reason.trim()&&
                !(await confirmAction('放弃未保存的审核意见？'))
              )return;

              setState(value);
              setPage(1);
            }}
          />

          <Button
            disabled={saving}
            loading={busy}
            onClick={async ()=>{
              if(
                reason.trim()&&
                !(await confirmAction('放弃未保存的审核意见？'))
              )return;

              setTick(value=>value+1);
            }}
          >刷新</Button>
        </Space>

        {error&&<Alert
          type="error"
          showIcon
          message={error}
          style={{marginBottom:16}}
        />}

        <Table
          rowKey="id"
          size="middle"
          loading={busy}
          columns={columns}
          dataSource={items}
          scroll={{x:850}}
          pagination={{
            current:page,
            pageSize:size,
            total,
            disabled:saving,
            showSizeChanger:true,
            pageSizeOptions:[10,20,50,100],
            showTotal:value=>`共 ${value} 条记录`,
            onChange:async (next,nextSize)=>{
              if(
                reason.trim()&&
                !(await confirmAction('放弃未保存的审核意见？'))
              )return;

              setPage(nextSize===size?next:1);
              setSize(nextSize);
            }
          }}
        />

        {selected&&config&&<>
          <h3>广告投放配置详情</h3>

          <Descriptions bordered size="small" column={2}
            items={[
              {
                key:'merchant',
                label:'商家编号',
                children:selected.merchant_public_id
              },
              {
                key:'video',
                label:'视频版本',
                children:selected.version_id
              },
              {
                key:'revision',
                label:'配置版本',
                children:selected.config_revision
              },
              {
                key:'policy',
                label:'授权政策版本',
                children:selected.policy_revision
              },
              {
                key:'party',
                label:'奖励承担方',
                children:parties[config.funding_party]
              },
              {
                key:'unit',
                label:'预算单位',
                children:units[config.budget_unit]
              },
              ...[
                ['total_budget_units','广告总预算'],
                ['daily_budget_units','每日预算'],
                ['reward_units','单次消费值奖励'],
                ['min_watch_seconds','观看时长（秒）'],
                ['daily_claim_limit','每日领取次数'],
                ['starts_at','开始时间（北京时间）'],
                ['ends_at','结束时间（北京时间）']
              ].map(([key,label])=>({
                key,label,
                children:formatUtcTime(config[key])
              })),
              {
                key:'repeat',
                label:'重复观看奖励',
                children:config.repeat_reward_enabled
                  ?'允许':'不允许'
              },
              {
                key:'review-state',
                label:'审核状态',
                children:states[selected.state]
              },
              {
                key:'reason',
                label:'历史审核意见',
                children:selected.reason||'无'
              }
            ]}
          />

          {selected.state==='pending_review'&&
            <Form layout="vertical" style={{marginTop:16}}>
              <Form.Item label="审核意见（拒绝时必填）">
                <Input.TextArea
                  value={reason}
                  disabled={saving}
                  maxLength={500}
                  showCount
                  rows={3}
                  onChange={e=>setReason(e.target.value)}
                />
              </Form.Item>

              <Space>
                <Button
                  danger
                  loading={saving}
                  onClick={()=>decide('rejected')}
                >
                  拒绝投放申请
                </Button>

                <Button
                  type="primary"
                  loading={saving}
                  onClick={()=>decide('approved')}
                >
                  通过投放审核
                </Button>
              </Space>
            </Form>
          }
        </>}
      </div>
    </Modal>
  </>;
}
