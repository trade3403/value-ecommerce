import React,{useEffect,useRef,useState} from 'react';
import {
  Alert,Button,Card,Form,Input,InputNumber,Modal,
  Select,Space,Table,Tabs,Tag
} from 'antd';
import {formatUtcTime} from './datetime.mjs';

const units={reward_units:'消费值',cny_fen:'人民币（分）'};
const parties={merchant:'商家承担',platform:'平台承担'};
const creditStates={
  pending_review:'待审核',
  approved:'已审核待入账',
  awaiting_receipt:'待到账核验',
  posted:'已入账',
  rejected:'已拒绝'
};

export default function RewardCampaignFundingWorkspace({
  token,onExpired,request,confirmAction,onBack
}){
  const [tab,setTab]=useState('accounts');
  const [page,setPage]=useState(1);
  const [size,setSize]=useState(20);
  const [merchantId,setMerchantId]=useState('');
  const [items,setItems]=useState([]);
  const [total,setTotal]=useState(0);
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState('');
  const [notice,setNotice]=useState('');
  const [flags,setFlags]=useState({
    posting_enabled:false,delivery_enabled:false
  });
  const [applyOpen,setApplyOpen]=useState(false);
  const [form,setForm]=useState({
    funding_party:'platform',
    merchant_id:'',
    budget_unit:'reward_units',
    amount:1,
    source_ref:'',
    evidence_note:''
  });
  const lock=useRef(false);

  async function load(nextTab=tab,nextPage=page){
    if(lock.current)return;
    lock.current=true;
    setBusy(true);
    setError('');
    try{
      const query=new URLSearchParams({
        page:String(nextPage),
        page_size:String(size)
      });
      if(merchantId)query.set('merchant_id',merchantId);
      const path={
        accounts:'admin/reward-campaign-funding/accounts?',
        credits:'admin/reward-campaign-funding/credits?',
        holds:'admin/reward-campaign-funding/holds?',
        stats:'admin/reward-campaign-stats?',
        exceptions:'admin/reward-campaign-exceptions?'
      }[nextTab];
      const data=await request(path+query.toString(),{token});
      setItems(data.items||[]);
      setTotal(data.total||0);
      setFlags({
        posting_enabled:data.posting_enabled===true,
        delivery_enabled:data.delivery_enabled===true
      });
    }catch(e){
      setError(e.message||'资金数据加载失败');
      if(e.status===401||e.status===403)onExpired();
    }finally{
      lock.current=false;
      setBusy(false);
    }
  }

  useEffect(()=>{
    load(tab,page);
  },[tab,page,size]);

  async function applyCredit(){
    if(!(await confirmAction('确认提交广告资金入账申请？实际入账仍需审核且当前真实到账关闭。')))return;
    try{
      await request('admin/reward-campaign-funding/credit-apply',{
        token,
        body:{
          funding_party:form.funding_party,
          merchant_id:form.funding_party==='merchant'
            ?form.merchant_id:undefined,
          budget_unit:form.budget_unit,
          amount:String(form.amount),
          source_kind:'manual_application',
          source_ref:form.source_ref,
          evidence_note:form.evidence_note
        }
      });
      setApplyOpen(false);
      setNotice('入账申请已提交，真实到账关闭时不会增加余额。');
      setTab('credits');
      setPage(1);
      await load('credits',1);
    }catch(e){
      setError(e.message||'入账申请失败');
    }
  }

  async function decide(row,decision){
    const reason=decision==='rejected'?'资料不足，拒绝入账':'';
    if(!(await confirmAction(
      decision==='approved'
        ?'确认审核通过该入账申请？通过后仍不会自动增加余额。'
        :'确认拒绝该入账申请？'
    )))return;
    try{
      await request('admin/reward-campaign-funding/credit-decide',{
        token,
        body:{credit_id:row.id,decision,reason}
      });
      await load('credits',page);
    }catch(e){
      setError(e.message||'审核失败');
    }
  }

  async function postCredit(row){
    if(!(await confirmAction('确认执行入账？未验证支付来源或入账开关关闭时将被拒绝。')))return;
    try{
      await request('admin/reward-campaign-funding/credit-post',{
        token,body:{credit_id:row.id}
      });
      await load('credits',page);
    }catch(e){
      setError(
        e.message==='FUNDING_POSTING_DISABLED'
          ?'真实资金入账尚未开放'
          :e.message==='FUNDING_SOURCE_UNVERIFIED'
            ?'入账来源尚未通过真实到账核验'
            :(e.message||'入账失败')
      );
    }
  }

  const columns={
    accounts:[
      {title:'账户编号',dataIndex:'id'},
      {title:'商家',dataIndex:'merchant_name',
        render:(v,row)=>v||row.owner_key},
      {title:'承担方',dataIndex:'funding_party',
        render:v=>parties[v]||v},
      {title:'单位',dataIndex:'budget_unit',
        render:v=>units[v]||v},
      {title:'可用',dataIndex:'available_units'},
      {title:'冻结',dataIndex:'reserved_units'},
      {title:'已消耗',dataIndex:'spent_units'},
      {title:'累计入账',dataIndex:'funded_units'}
    ],
    credits:[
      {title:'申请编号',dataIndex:'id'},
      {title:'商家',dataIndex:'merchant_id'},
      {title:'金额',dataIndex:'amount'},
      {title:'单位',dataIndex:'budget_unit',
        render:v=>units[v]||v},
      {title:'来源',dataIndex:'source_ref'},
      {title:'状态',dataIndex:'state',
        render:v=><Tag>{creditStates[v]||v}</Tag>},
      {title:'拒绝原因',dataIndex:'review_reason'},
      {title:'操作',render:(_,row)=>(
        <Space>
          {row.state==='pending_review'&&<>
            <Button onClick={()=>decide(row,'approved')}>通过</Button>
            <Button danger onClick={()=>decide(row,'rejected')}>拒绝</Button>
          </>}
          {['approved','awaiting_receipt'].includes(row.state)&&
            <Button onClick={()=>postCredit(row)}>入账</Button>}
        </Space>
      )}
    ],
    holds:[
      {title:'冻结编号',dataIndex:'id'},
      {title:'商家',dataIndex:'merchant_id'},
      {title:'广告',dataIndex:'campaign_id'},
      {title:'金额',dataIndex:'amount'},
      {title:'状态',dataIndex:'state'},
      {title:'创建时间',dataIndex:'created_at',render:formatUtcTime}
    ],
    stats:[
      {title:'广告',dataIndex:'campaign_name'},
      {title:'展示',dataIndex:'impressions'},
      {title:'播放会话',dataIndex:'play_sessions'},
      {title:'媒体访问',dataIndex:'media_accesses'},
      {title:'有效观看',dataIndex:'valid_watches'},
      {title:'独立用户',dataIndex:'unique_watchers'},
      {title:'领取',dataIndex:'claims'},
      {title:'已发消费值',dataIndex:'paid_reward_units'},
      {title:'总预算',dataIndex:'total_budget_units'},
      {title:'已消耗预算',dataIndex:'spent_budget'},
      {title:'冻结预算',dataIndex:'reserved_budget'},
      {title:'剩余预算',dataIndex:'remaining_budget'},
      {title:'资金消耗',dataIndex:'funding_spent'},
      {title:'状态',dataIndex:'state'}
    ],
    exceptions:[
      {title:'编号',dataIndex:'id'},
      {title:'代码',dataIndex:'exception_code'},
      {title:'详情',dataIndex:'detail'},
      {title:'时间',dataIndex:'created_at',render:formatUtcTime}
    ]
  };

  return <Card
    className="v3-rules-editor"
    title="广告资金管理"
    extra={<Button aria-label="返回激励视频管理" onClick={onBack}>返回</Button>}
  >
      <Alert
        type="info"
        showIcon
        style={{marginBottom:12}}
        message={
          flags.posting_enabled
            ?'真实资金入账开关已打开，仍须核验到账来源。'
            :'真实资金入账尚未开放。账户余额以真实入账记录为准，空账户显示为零。'
        }
      />
      {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error}/>}
      {notice&&<Alert type="success" showIcon style={{marginBottom:12}} message={notice}/>}
      <Space wrap style={{marginBottom:12}}>
        <Input
          aria-label="商家编号筛选"
          placeholder="商家编号"
          value={merchantId}
          onChange={e=>setMerchantId(e.target.value)}
        />
        <Button onClick={()=>{setPage(1);load(tab,1);}}>查询</Button>
        <Button onClick={()=>load(tab,page)}>刷新</Button>
        <Button type="primary" onClick={()=>setApplyOpen(true)}>入账申请</Button>
      </Space>
      <Tabs
        activeKey={tab}
        onChange={key=>{setTab(key);setPage(1);}}
        items={[
          {key:'accounts',label:'资金账户'},
          {key:'credits',label:'入账申请'},
          {key:'holds',label:'冻结记录'},
          {key:'stats',label:'投放统计'},
          {key:'exceptions',label:'异常记录'}
        ]}
      />
      <Table
        rowKey="id"
        loading={busy}
        dataSource={items}
        columns={columns[tab]}
        locale={{emptyText:'暂无真实资金或投放数据'}}
        pagination={{
          current:page,
          pageSize:size,
          total,
          showSizeChanger:true,
          pageSizeOptions:[10,20,50,100],
          onChange:(p,s)=>{setPage(p);setSize(s);}
        }}
        scroll={{x:'max-content'}}
      />
    <Modal
      centered
      open={applyOpen}
      title="广告资金入账申请"
      onCancel={()=>setApplyOpen(false)}
      footer={[
        <Button key="cancel" onClick={()=>setApplyOpen(false)}>取消</Button>,
        <Button key="ok" type="primary" onClick={applyCredit}>提交申请</Button>
      ]}
    >
      <Form layout="vertical">
        <Form.Item label="承担方">
          <Select
            value={form.funding_party}
            options={[
              {value:'platform',label:'平台'},
              {value:'merchant',label:'商家'}
            ]}
            onChange={v=>setForm({...form,funding_party:v})}
          />
        </Form.Item>
        {form.funding_party==='merchant'&&
          <Form.Item label="商家编号">
            <Input
              value={form.merchant_id}
              onChange={e=>setForm({...form,merchant_id:e.target.value})}
            />
          </Form.Item>}
        <Form.Item label="预算单位">
          <Select
            value={form.budget_unit}
            options={[
              {value:'reward_units',label:'消费值'},
              {value:'cny_fen',label:'人民币（分）'}
            ]}
            onChange={v=>setForm({...form,budget_unit:v})}
          />
        </Form.Item>
        <Form.Item label="申请金额">
          <InputNumber
            min={1}
            value={form.amount}
            onChange={v=>setForm({...form,amount:v})}
          />
        </Form.Item>
        <Form.Item label="来源唯一标识">
          <Input
            value={form.source_ref}
            onChange={e=>setForm({...form,source_ref:e.target.value})}
          />
        </Form.Item>
        <Form.Item label="凭证说明">
          <Input.TextArea
            value={form.evidence_note}
            onChange={e=>setForm({...form,evidence_note:e.target.value})}
          />
        </Form.Item>
      </Form>
    </Modal>
  </Card>;
}
