export function blankConfig(){
  return {
    funding_party:'',
    budget_unit:'',
    total_budget_units:null,
    daily_budget_units:null,
    reward_units:null,
    min_watch_seconds:null,
    daily_claim_limit:null,
    repeat_reward_enabled:false,
    starts_at:'',
    ends_at:''
  };
}

export function findMode(policy,config){
  return policy?.modes?.find(mode=>
    mode.funding_party===config.funding_party&&
    mode.budget_unit===config.budget_unit
  );
}

export function validateCampaign(name,config,policy){
  if(!policy?.enabled){
    return '平台尚未授权广告投放配置';
  }

  if(!name.trim()||Array.from(name.trim()).length>160){
    return '请输入有效的广告名称';
  }

  const mode=findMode(policy,config);

  if(!mode){
    return '请选择平台允许的预算模式';
  }

  const fields=[
    'total_budget_units',
    'daily_budget_units',
    'reward_units',
    'min_watch_seconds',
    'daily_claim_limit'
  ];

  if(!fields.every(key=>
    Number.isSafeInteger(config[key])&&config[key]>0
  )){
    return '请填写全部有效的正整数参数';
  }

  if(
    config.total_budget_units>mode.max_total_budget_units||
    config.daily_budget_units>mode.max_daily_budget_units||
    config.daily_budget_units>config.total_budget_units
  ){
    return '预算超出平台授权范围';
  }

  if(
    config.reward_units<policy.min_reward_units||
    config.reward_units>policy.max_reward_units
  ){
    return '单次奖励超出平台授权范围';
  }

  if(
    config.budget_unit==='reward_units'&&
    config.reward_units>config.daily_budget_units
  ){
    return '每日预算不足以支付单次奖励';
  }

  if(
    config.min_watch_seconds<policy.min_watch_seconds||
    config.min_watch_seconds>policy.max_watch_seconds
  ){
    return '观看时长超出平台授权范围';
  }

  if(
    config.daily_claim_limit>policy.max_daily_claim_limit
  ){
    return '领取次数超出平台授权范围';
  }

  if(
    typeof config.repeat_reward_enabled!=='boolean'||
    (
      config.repeat_reward_enabled&&
      !policy.allow_repeat_reward
    )
  ){
    return '重复观看奖励未获得授权';
  }

  function validTime(value){
    if(!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value)){
      return false;
    }

    const date=new Date(value.replace(' ','T')+'Z');

    return Number.isFinite(date.getTime())&&
      date.toISOString().slice(0,19).replace('T',' ')===value;
  }

  if(
    !validTime(config.starts_at)||
    !validTime(config.ends_at)||
    config.ends_at<=config.starts_at
  ){
    return '请输入有效的投放开始及结束时间';
  }

  return '';
}
