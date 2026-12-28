import React,{useState,useRef,useEffect} from 'react';
import {
  Alert,Button,Checkbox,Form,Input,
  InputNumber,Modal,Space,Switch,Tag
} from 'antd';

const modes=[
  ['merchant','reward_units','商家承担 · 消费值预算'],
  ['merchant','cny_fen','商家承担 · 人民币分预算'],
  ['platform','reward_units','平台承担 · 消费值预算'],
  ['platform','cny_fen','平台承担 · 人民币分预算']
];

const fields=[
  ['min_reward_units','最低单次奖励（消费值）'],
  ['max_reward_units','最高单次奖励（消费值）'],
  ['min_watch_seconds','最短有效观看时长（秒）'],
  ['max_watch_seconds','最长有效观看时长（秒）'],
  ['max_daily_claim_limit','每日领取次数上限']
];

function blankPolicy(){
  return {
    enabled:false,
    modes:[],
    min_reward_units:null,
    max_reward_units:null,
    min_watch_seconds:null,
    max_watch_seconds:null,
    max_daily_claim_limit:null,
    allow_repeat_reward:false
  };
}

function positive(value){
  return Number.isSafeInteger(value)&&value>0;
}

export function validateCampaignPolicy(policy){
  if(!policy||typeof policy.enabled!=='boolean'){
    return '请选择授权状态';
  }

  if(typeof policy.allow_repeat_reward!=='boolean'){
    return '请选择重复观看奖励规则';
  }

  if(!fields.every(([key])=>positive(policy[key]))){
    return '请填写全部有效的正整数参数';
  }

  if(policy.min_reward_units>policy.max_reward_units){
    return '最低奖励不能超过最高奖励';
  }

  if(
    policy.min_watch_seconds>policy.max_watch_seconds||
    policy.max_watch_seconds>86400
  ){
    return '有效观看时长范围不正确';
  }

  if(policy.max_daily_claim_limit>4294967295){
    return '每日领取次数超出允许范围';
  }

  if(!Array.isArray(policy.modes)){
    return '预算模式格式错误';
  }

  if(policy.enabled&&policy.modes.length===0){
    return '开启授权前至少选择一种预算模式';
  }

  const seen=new Set();

  for(const mode of policy.modes){
    const key=mode.funding_party+':'+mode.budget_unit;

    if(
      seen.has(key)||
      !modes.some(([party,unit])=>
        party===mode.funding_party&&unit===mode.budget_unit
      )
    ){
      return '预算模式重复或无效';
    }

    seen.add(key);

    if(
      !positive(mode.max_total_budget_units)||
      !positive(mode.max_daily_budget_units)||
      mode.max_daily_budget_units>mode.max_total_budget_units
    ){
      return '请正确填写各预算模式的总预算和每日预算上限';
    }

    if(
      mode.budget_unit==='reward_units'&&
      mode.max_daily_budget_units<policy.min_reward_units
    ){
      return '每日预算不能低于最低单次奖励';
    }
  }

  return '';
}

export default function RewardCampaignPolicyEditor({
  token,onExpired,request,confirmAction
}){
  const [open,setOpen]=useState(false);
  const [merchant,setMerchant]=useState('');
  const [loadedMerchant,setLoadedMerchant]=useState('');
  const [policy,setPolicy]=useState(null);
  const [revision,setRevision]=useState(0);
  const [baseline,setBaseline]=useState('');
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState('');
  const [notice,setNotice]=useState('');
  const [conflict,setConflict]=useState(false);

  const lock=useRef(false);
  const controller=useRef(null);

  useEffect(()=>()=>controller.current?.abort(),[]);

  const dirty=Boolean(
    policy&&JSON.stringify(policy)!==baseline
  );

  function patch(key,value){
    setPolicy(previous=>({...previous,[key]:value}));
    setNotice('');
  }

  function modeFor(party,unit){
    return policy?.modes.find(mode=>
      mode.funding_party===party&&mode.budget_unit===unit
    );
  }

  function toggleMode(party,unit,checked){
    setPolicy(previous=>{
      const remaining=previous.modes.filter(mode=>
        mode.funding_party!==party||mode.budget_unit!==unit
      );

      return {
        ...previous,
        modes:checked?[
          ...remaining,
          {
            funding_party:party,
            budget_unit:unit,
            max_total_budget_units:null,
            max_daily_budget_units:null
          }
        ]:remaining
      };
    });
    setNotice('');
  }

  function patchMode(party,unit,key,value){
    setPolicy(previous=>({
      ...previous,
      modes:previous.modes.map(mode=>
        mode.funding_party===party&&mode.budget_unit===unit
          ?{...mode,[key]:value}:mode
      )
    }));
    setNotice('');
  }

  function accept(data,publicId){
    if(
      !data||
      data.merchant_public_id!==publicId||
      typeof data.configured!=='boolean'||
      data.delivery_enabled!==false
    ){
      throw new Error('INVALID_POLICY_RESPONSE');
    }

    const current=data.current;

    if(
      data.configured&&(
        !current||
        !Number.isSafeInteger(current.revision)||
        current.revision<1||
        validateCampaignPolicy(current.policy)
      )
    ){
      throw new Error('INVALID_POLICY_RESPONSE');
    }

    if(!data.configured&&current!==null){
      throw new Error('INVALID_POLICY_RESPONSE');
    }

    const next=data.configured?current.policy:blankPolicy();

    setPolicy(next);
    setRevision(current?.revision??0);
    setLoadedMerchant(publicId);
    setBaseline(JSON.stringify(next));
    setConflict(false);
  }

  async function load(){
    if(lock.current)return;

    const publicId=merchant.trim();

    if(!publicId){
      setError('请输入商家公开编号');
      return;
    }

    lock.current=true;
    setBusy(true);

    try{
      if(
        dirty&&
        !(await confirmAction('重新查询将放弃未保存的授权配置，是否继续？'))
      )return;

      controller.current?.abort();

      const ctrl=new AbortController();
      controller.current=ctrl;

      setError('');
      setNotice('');
      setPolicy(null);
      setLoadedMerchant('');

      const data=await request(
        'admin/reward-campaign-policy?merchant_public_id='+
        encodeURIComponent(publicId),
        {token,signal:ctrl.signal}
      );

      if(!ctrl.signal.aborted){
        accept(data,publicId);
      }

    }catch(e){
      if(e.name!=='AbortError'){
        setError(e.status===404
          ?'未找到该商家'
          :'授权政策查询失败，请重试');
        if(e.status===401)onExpired?.();
      }
    }finally{
      lock.current=false;
      setBusy(false);
    }
  }

  async function save(){
    if(
      lock.current||
      conflict||
      !policy||
      merchant.trim()!==loadedMerchant
    )return;

    const invalid=validateCampaignPolicy(policy);

    if(invalid){
      setError(invalid);
      return;
    }

    lock.current=true;
    setBusy(true);

    try{
      if(!(await confirmAction(
        policy.enabled
          ?'确认保存商家广告投放授权？授权不代表立即投放或扣减预算。'
          :'确认保存关闭授权的政策？'
      )))return;

      setError('');
      setNotice('');

      const data=await request(
        'admin/reward-campaign-policy/save',
        {
          token,
          body:{
            merchant_public_id:loadedMerchant,
            expected_revision:revision,
            policy
          }
        }
      );

      accept(data,loadedMerchant);
      setNotice('授权政策已保存');

    }catch(e){
      if(e.status===409){
        setConflict(true);
        setError('政策已被其他管理员修改，请重新查询后编辑。');
      }else{
        setError('授权政策保存失败，请检查配置或权限。');
      }

      if(e.status===401)onExpired?.();

    }finally{
      lock.current=false;
      setBusy(false);
    }
  }

  async function close(){
    if(lock.current)return;

    lock.current=true;

    try{
      if(
        dirty&&
        !(await confirmAction('当前授权配置尚未保存，确定关闭？'))
      )return;

      controller.current?.abort();
      setOpen(false);
      setMerchant('');
      setLoadedMerchant('');
      setPolicy(null);
      setRevision(0);
      setBaseline('');
      setError('');
      setNotice('');
      setConflict(false);

    }finally{
      lock.current=false;
    }
  }

  return <>
    <Button onClick={()=>setOpen(true)}>
      商家投放授权
    </Button>

    <Modal
      title="商家广告投放授权"
      open={open}
      width={800}
      centered
      maskClosable={false}
      keyboard={!busy}
      closable={!busy}
      onCancel={close}
      footer={[
        <Button key="cancel" disabled={busy} onClick={close}>
          关闭
        </Button>,
        <Button
          key="save"
          type="primary"
          loading={busy}
          disabled={
            !policy||conflict||
            merchant.trim()!==loadedMerchant
          }
          onClick={save}
        >
          保存授权政策
        </Button>
      ]}
    >
      <div style={{
        maxHeight:'65vh',
        overflowY:'auto',
        paddingRight:8
      }}>
        <Alert
          type="info"
          showIcon
          message="平台统一管理商家广告投放授权"
          description="本页面只管理配置权限，不会直接启动广告、扣减预算或发放消费值。"
          style={{marginBottom:16}}
        />

        <Form layout="vertical">
          <Form.Item label="商家公开编号">
            <Space.Compact style={{width:'100%'}}>
              <Input
                aria-label="商家公开编号"
                value={merchant}
                disabled={busy}
                placeholder="输入商家公开编号"
                onChange={e=>setMerchant(e.target.value)}
                onPressEnter={load}
              />
              <Button
                loading={busy}
                onClick={load}
              >查询</Button>
            </Space.Compact>
          </Form.Item>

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

          {policy&&merchant.trim()===loadedMerchant&&<>
            <Space style={{marginBottom:16}} wrap>
              <Tag>商家：{loadedMerchant}</Tag>
              <Tag>政策版本：{revision||'未配置'}</Tag>
              <Tag color={policy.enabled?'green':'default'}>
                {policy.enabled?'配置授权开启':'配置授权关闭'}
              </Tag>
            </Space>

            <Form.Item label="允许商家配置广告投放">
              <Switch
                checked={policy.enabled}
                disabled={busy}
                onChange={value=>patch('enabled',value)}
              />
            </Form.Item>

            <div style={{
              display:'grid',
              gridTemplateColumns:
                'repeat(auto-fit,minmax(210px,1fr))',
              gap:'0 16px'
            }}>
              {fields.map(([key,label])=>
                <Form.Item key={key} label={label}>
                  <InputNumber
                    aria-label={label}
                    value={policy[key]}
                    disabled={busy}
                    min={1}
                    max={
                      key.includes('watch_seconds')
                        ?86400:
                      key==='max_daily_claim_limit'
                        ?4294967295:
                        Number.MAX_SAFE_INTEGER
                    }
                    precision={0}
                    style={{width:'100%'}}
                    onChange={value=>patch(key,value)}
                  />
                </Form.Item>
              )}
            </div>

            <Form.Item label="重复观看奖励">
              <Checkbox
                checked={policy.allow_repeat_reward}
                disabled={busy}
                onChange={e=>patch(
                  'allow_repeat_reward',
                  e.target.checked
                )}
              >
                允许商家配置重复观看奖励
              </Checkbox>
            </Form.Item>

            <h4>允许的奖励承担及预算模式</h4>

            {modes.map(([party,unit,label])=>{
              const selected=modeFor(party,unit);

              return <div
                key={party+':'+unit}
                style={{
                  border:'1px solid #e5e7eb',
                  borderRadius:8,
                  padding:12,
                  marginBottom:12
                }}
              >
                <Checkbox
                  checked={Boolean(selected)}
                  disabled={busy}
                  onChange={e=>toggleMode(
                    party,unit,e.target.checked
                  )}
                >
                  {label}
                </Checkbox>

                {selected&&<div style={{
                  display:'grid',
                  gridTemplateColumns:
                    'repeat(auto-fit,minmax(180px,1fr))',
                  gap:16,
                  marginTop:12
                }}>
                  {[
                    ['max_total_budget_units','总预算上限'],
                    ['max_daily_budget_units','每日预算上限']
                  ].map(([key,name])=>
                    <Form.Item
                      key={key}
                      label={name+'（'+(
                        unit==='cny_fen'?'分':'消费值'
                      )+'）'}
                      style={{marginBottom:0}}
                    >
                      <InputNumber
                        value={selected[key]}
                        disabled={busy}
                        min={1}
                        max={Number.MAX_SAFE_INTEGER}
                        precision={0}
                        style={{width:'100%'}}
                        onChange={value=>patchMode(
                          party,unit,key,value
                        )}
                      />
                    </Form.Item>
                  )}
                </div>}
              </div>;
            })}

            <Alert
              type="warning"
              showIcon
              message="预算账户及扣减服务尚未启用"
              description="人民币预算不会自动按消费值等额换算。"
            />
          </>}
        </Form>
      </div>
    </Modal>
  </>;
}
