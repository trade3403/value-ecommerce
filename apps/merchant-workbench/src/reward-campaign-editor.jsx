import React,{useState,useRef,useEffect} from 'react';
import {
  Alert,Button,Form,Input,InputNumber,
  Modal,Select,Space,Switch,Tag
} from 'antd';

import {
  blankConfig,findMode,validateCampaign
} from './reward-campaign-config.mjs';
import {
  beijingInputToUtc,utcToBeijingInput
} from './datetime.mjs';

const partyLabel={
  merchant:'商家承担',
  platform:'平台承担'
};

const unitLabel={
  reward_units:'消费值',
  cny_fen:'人民币（分）'
};

export default function RewardCampaignEditor({
  versionId,title,token,onExpired,
  request,confirmAction
}){
  const [open,setOpen]=useState(false);
  const [busy,setBusy]=useState(false);
  const [data,setData]=useState(null);
  const [name,setName]=useState('');
  const [config,setConfig]=useState(blankConfig);
  const [baseline,setBaseline]=useState('');
  const [error,setError]=useState('');
  const [notice,setNotice]=useState('');
  const [conflict,setConflict]=useState(false);

  const lock=useRef(false);
  const ctrl=useRef(null);
  const mounted=useRef(true);

  useEffect(()=>{
    mounted.current=true;

    return ()=>{
      mounted.current=false;
      ctrl.current?.abort();
    };
  },[]);

  const policy=data?.policy?.policy;
  const mode=findMode(policy,config);

  const dirty=Boolean(
    data&&JSON.stringify([name,config])!==baseline
  );

  useEffect(()=>{
    if(!open||!dirty)return;

    const handler=event=>{
      event.preventDefault();
      event.returnValue='';
    };

    window.addEventListener('beforeunload',handler);

    return ()=>window.removeEventListener(
      'beforeunload',handler
    );
  },[open,dirty]);

  const editable=Boolean(
    data?.configuration_authorized===true&&
    data?.media_binding_ready===true&&
    policy?.enabled===true&&
    (!data.item||data.item.state==='draft')
  );

  function patch(key,value){
    setConfig(previous=>({...previous,[key]:value}));
    setNotice('');
  }

  function accept(result){
    if(
      result.version_id!==String(versionId)||
      result.delivery_enabled!==false||
      result.reward_enabled!==false||
      result.budget_reserved!==false||
      typeof result.configuration_authorized!=='boolean'||
      typeof result.media_binding_ready!=='boolean'
    ){
      throw new Error('INVALID_CAMPAIGN_RESPONSE');
    }

    const item=result.item;

    if(item&&(
      item.version_id!==String(versionId)||
      !['draft','pending_review','approved'].includes(item.state)||
      !Number.isSafeInteger(item.revision)||
      item.revision<1||
      typeof item.campaign_name!=='string'||
      !item.config||
      typeof item.id!=='string'
    )){
      throw new Error('INVALID_CAMPAIGN_ITEM');
    }

    const nextName=item?.campaign_name??title??'';
    const nextConfig=item?.config??blankConfig();

    setData(result);
    setName(nextName);
    setConfig(nextConfig);
    setBaseline(JSON.stringify([nextName,nextConfig]));
    setConflict(false);
  }

  async function load(){
    if(lock.current)return;

    lock.current=true;
    setBusy(true);

    try{
      if(
        dirty&&
        !(await confirmAction('重新查询将放弃未保存的配置，是否继续？'))
      )return;

      setError('');
      setNotice('');
      setData(null);

      ctrl.current?.abort();

      const controller=new AbortController();
      ctrl.current=controller;

      const result=await request(
        'merchant/reward-campaign?version_id='+
        encodeURIComponent(String(versionId)),
        {token,signal:controller.signal}
      );

      if(
        mounted.current&&
        !controller.signal.aborted
      ){
        accept(result);
      }

    }catch(e){
      if(!mounted.current||e.name==='AbortError')return;

      setError(
        e.status===403
          ?'没有广告投放配置权限'
          :'广告配置读取失败，请重试'
      );

      if(e.status===401)onExpired?.();

    }finally{
      lock.current=false;
      if(mounted.current)setBusy(false);
    }
  }

  async function save(){
    if(lock.current||!editable||conflict)return;

    const invalid=validateCampaign(name,config,policy);

    if(invalid){
      setError(invalid);
      return;
    }

    lock.current=true;
    setBusy(true);

    try{
      if(!(await confirmAction(
        '确认保存广告投放配置？保存后不会立即投放或扣减预算。'
      )))return;

      setError('');
      setNotice('');

      const result=await request(
        'merchant/reward-campaign/save',
        {
          token,
          body:{
            version_id:String(versionId),
            campaign_id:data.item?.id??null,
            expected_revision:data.item?.revision??0,
            campaign_name:name.trim(),
            config
          }
        }
      );

      if(!mounted.current)return;

      if(
        !result.item||
        result.delivery_enabled!==false||
        result.reward_enabled!==false||
        result.budget_reserved!==false
      ){
        throw new Error('INVALID_SAVE_RESPONSE');
      }

      accept({
        ...data,
        item:result.item,
        review:result.item.revision===data.item?.revision
          ?data.review:null
      });
      setNotice('广告投放配置已保存，尚未开启投放');

    }catch(e){
      if(!mounted.current)return;

      if(e.status===409||e.status===403){
        setConflict(true);
        setError('广告配置、素材状态或授权政策已变化，请重新查询。');
      }else{
        setError('保存未确认，请检查配置或重新查询后重试。');
      }

      if(e.status===401)onExpired?.();

    }finally{
      lock.current=false;
      if(mounted.current)setBusy(false);
    }
  }

  async function changeLifecycle(action){
    if(lock.current||!data?.item?.id)return;
    const labels={
      start:'确认启动该广告？未满足审核、授权、有效期及真实资金条件时将被拒绝。',
      pause:'确认暂停该广告？未完成观看会话将释放预算和资金。',
      resume:'确认恢复该广告投放？',
      stop:'确认终止该广告？终止后不能继续投放。'
    };
    if(!(await confirmAction(labels[action])))return;
    lock.current=true;
    setBusy(true);
    setError('');
    try{
      const result=await request(
        'merchant/reward-campaign-lifecycle',
        {
          token,
          body:{
            campaign_id:data.item.id,
            action,
            request_key:'life-'+data.item.id+'-'+action+'-'+Date.now()
          }
        }
      );
      setNotice('广告状态已更新为 '+result.state);
      await load();
    }catch(e){
      const messages={
        CAMPAIGN_DELIVERY_DISABLED:'广告投放尚未正式启用',
        FUNDING_SOURCE_UNAVAILABLE:'真实广告资金来源尚未确认，无法启动',
        INSUFFICIENT_FUNDS:'广告资金不足，无法启动',
        REVIEW_REQUIRED:'广告投放审核尚未通过',
        CAMPAIGN_POLICY_CHANGED:'平台授权政策已变化，请重新配置并提交审核'
      };
      setError(messages[e.message]||e.message||'状态变更失败');
      if(e.status===401||e.status===403)onExpired?.();
    }finally{
      lock.current=false;
      setBusy(false);
    }
  }

  const canSubmit=Boolean(
    editable&&
    data?.item?.state==='draft'&&
    !dirty&&
    !conflict&&
    !busy&&
    !data?.review
  );

  async function submitReview(){
    if(lock.current||!canSubmit)return;

    lock.current=true;
    setBusy(true);

    try{
      if(!(await confirmAction(
        '确认提交广告投放审核？审核通过后也不会自动开启投放。'
      )))return;

      setError('');
      setNotice('');

      const result=await request(
        'merchant/reward-campaign-reviews/submit',
        {
          token,
          body:{
            campaign_id:data.item.id,
            config_revision:data.item.revision
          }
        }
      );

      if(
        !result.item||
        result.item.state!=='pending_review'||
        result.item.campaign_id!==data.item.id||
        result.item.config_revision!==data.item.revision||
        result.delivery_enabled!==false||
        result.reward_enabled!==false||
        result.budget_reserved!==false
      ){
        throw new Error('INVALID_REVIEW_RESPONSE');
      }

      if(!mounted.current)return;

      setData(previous=>({
        ...previous,
        item:{
          ...previous.item,
          state:'pending_review'
        },
        review:result.item
      }));

      setNotice('广告投放审核已提交');

    }catch(e){
      if(!mounted.current)return;

      setConflict(true);
      setError('提交审核未确认，请重新查询最新状态。');

      if(e.status===401)onExpired?.();

    }finally{
      lock.current=false;
      if(mounted.current)setBusy(false);
    }
  }

  async function close(){
    if(lock.current)return;

    lock.current=true;

    try{
      if(
        dirty&&
        !(await confirmAction('当前广告配置尚未保存，确定关闭？'))
      )return;

      ctrl.current?.abort();
      setOpen(false);
      setData(null);
      setName('');
      setConfig(blankConfig());
      setBaseline('');
      setError('');
      setNotice('');
      setConflict(false);

    }finally{
      lock.current=false;
    }
  }

  const numbers=[
    [
      'total_budget_units','广告总预算',
      1,mode?.max_total_budget_units
    ],
    [
      'daily_budget_units','每日预算上限',
      1,mode?.max_daily_budget_units
    ],
    [
      'reward_units','单次奖励（消费值）',
      policy?.min_reward_units,
      policy?.max_reward_units
    ],
    [
      'min_watch_seconds','有效观看时长（秒）',
      policy?.min_watch_seconds,
      policy?.max_watch_seconds
    ],
    [
      'daily_claim_limit','每日领取次数上限',
      1,policy?.max_daily_claim_limit
    ]
  ];

  const disabled=busy||!editable||conflict;

  return <>
    <Button
      type="primary"
      onClick={()=>{
        setOpen(true);
        load();
      }}
    >
      配置广告投放
    </Button>

    <Modal
      title="激励视频广告投放配置"
      open={open}
      centered
      width={800}
      maskClosable={false}
      closable={!busy}
      keyboard={!busy}
      onCancel={close}
      footer={[
        <Button key="close" disabled={busy} onClick={close}>
          关闭
        </Button>,
        <Button
          key="submit-review"
          disabled={!canSubmit}
          loading={busy}
          onClick={submitReview}
        >
          提交投放审核
        </Button>,
        <Button
          key="save"
          type="primary"
          loading={busy}
          disabled={disabled}
          onClick={save}
        >
          保存投放配置
        </Button>,
        data?.item?.state==='approved'&&
        <Button
          key="start"
          type="primary"
          loading={busy}
          onClick={()=>changeLifecycle('start')}
        >
          启动投放
        </Button>,
        data?.item?.state==='active'&&
        <Button
          key="pause"
          loading={busy}
          onClick={()=>changeLifecycle('pause')}
        >
          暂停投放
        </Button>,
        data?.item?.state==='paused'&&
        <Button
          key="resume"
          type="primary"
          loading={busy}
          onClick={()=>changeLifecycle('resume')}
        >
          恢复投放
        </Button>,
        ['approved','active','paused'].includes(data?.item?.state)&&
        <Button
          key="stop"
          danger
          loading={busy}
          onClick={()=>changeLifecycle('stop')}
        >
          终止投放
        </Button>
      ].filter(Boolean)}
    >
      <div style={{
        maxHeight:'65vh',
        overflowY:'auto',
        paddingRight:8
      }}>
        <Alert
          type="info"
          showIcon
          message="绑定当前激励视频审核版本"
          description="保存配置不代表广告已经投放，不会扣减预算或发放奖励。"
          style={{marginBottom:16}}
        />

        <Space wrap style={{marginBottom:16}}>
          <Tag>视频：{title||versionId}</Tag>
          <Tag>配置版本：{data?.item?.revision??'未配置'}</Tag>
          <Tag>政策版本：{data?.policy?.revision??'未授权'}</Tag>
          <Button loading={busy} onClick={load}>重新查询</Button>
        </Space>

        {error&&<Alert
          type="error"
          showIcon
          message={error}
          style={{marginBottom:12}}
        />}

        {notice&&<Alert
          type="success"
          showIcon
          message={notice}
          style={{marginBottom:12}}
        />}

        {data?.item&&<Alert
          type={
            data.review?.state==='rejected'
              ?'error'
              :data.item.state==='approved'
                ?'success':'info'
          }
          showIcon
          message={
            data.review?.state==='rejected'
              ?'投放审核未通过'
              :data.item.state==='pending_review'
                ?'广告投放审核中'
                :data.item.state==='approved'
                  ?'审核通过，等待正式启动'
                  :'广告配置草稿'
          }
          description={
            data.review?.state==='rejected'
              ?'拒绝原因：'+(data.review.reason||'未填写')+
                '。请修改配置并保存新版本后重新提交。'
              :data.item.state==='approved'
                ?'资金及投放条件尚未启用，不会自动发放奖励。'
                :undefined
          }
          style={{marginBottom:16}}
        />}

        {data&&!editable&&data.item?.state!=='pending_review'&&
          data.item?.state!=='approved'&&<Alert
          type="warning"
          showIcon
          message={
            !data.configuration_authorized
              ?'平台尚未开启本商家广告配置授权'
              :'当前视频尚未满足审核及素材绑定要求'
          }
          style={{marginBottom:16}}
        />}

        {data&&<Form layout="vertical">
          <Form.Item label="广告名称" required>
            <Input
              value={name}
              disabled={disabled}
              maxLength={160}
              onChange={e=>setName(e.target.value)}
            />
          </Form.Item>

          <Form.Item label="奖励承担及预算模式" required>
            <Select
              disabled={disabled}
              placeholder="请选择平台授权模式"
              value={
                config.funding_party&&config.budget_unit
                  ?config.funding_party+':'+config.budget_unit
                  :undefined
              }
              options={(policy?.modes??[]).map(item=>({
                value:item.funding_party+':'+item.budget_unit,
                label:partyLabel[item.funding_party]+
                  ' · '+unitLabel[item.budget_unit]
              }))}
              onChange={value=>{
                const [party,unit]=value.split(':');

                setConfig(previous=>({
                  ...previous,
                  funding_party:party,
                  budget_unit:unit,
                  total_budget_units:null,
                  daily_budget_units:null
                }));

                setNotice('');
              }}
            />
          </Form.Item>

          <div style={{
            display:'grid',
            gridTemplateColumns:
              'repeat(auto-fit,minmax(220px,1fr))',
            gap:'0 16px'
          }}>
            {numbers.map(([key,label,min,max])=>
              <Form.Item
                key={key}
                required
                label={
                  key.includes('budget_units')
                    ?label+'（'+(
                      unitLabel[config.budget_unit]??'未选择单位'
                    )+'）'
                    :label
                }
                extra={
                  max!=null
                    ?`授权范围：${min??1} 至 ${max}`
                    :undefined
                }
              >
                <InputNumber
                  aria-label={label}
                  value={config[key]}
                  disabled={disabled||!mode}
                  min={min??1}
                  max={Math.min(
                    max??Number.MAX_SAFE_INTEGER,
                    Number.MAX_SAFE_INTEGER
                  )}
                  precision={0}
                  style={{width:'100%'}}
                  onChange={value=>patch(key,value)}
                />
              </Form.Item>
            )}
          </div>

          <Form.Item label="重复观看奖励">
            <Switch
              checked={config.repeat_reward_enabled}
              disabled={
                disabled||
                (!policy?.allow_repeat_reward&&
                 !config.repeat_reward_enabled)
              }
              onChange={value=>patch(
                'repeat_reward_enabled',value
              )}
            />
            <span style={{marginLeft:8}}>
              {config.repeat_reward_enabled?'允许':'不允许'}
            </span>
          </Form.Item>

          {[
            ['starts_at','投放开始时间'],
            ['ends_at','投放结束时间']
          ].map(([key,label])=>
            <Form.Item key={key} label={label+'（北京时间）'} required>
              <Input
                type="datetime-local"
                step={1}
                disabled={disabled}
                value={utcToBeijingInput(config[key])}
                onChange={e=>{
                  patch(key,beijingInputToUtc(e.target.value));
                }}
              />
            </Form.Item>
          )}

          {config.budget_unit==='cny_fen'&&
            <Alert
              type="warning"
              showIcon
              message="人民币预算需要独立的资金扣减规则，目前仅保存配置。"
            />
          }
        </Form>}
      </div>
    </Modal>
  </>;
}
