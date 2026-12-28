import React,{useEffect,useRef,useState} from 'react';
import {
  Alert,Button,Card,Form,Input,InputNumber,
  Modal,Select,Space,Table,Tabs,Tag
} from 'antd';
import {formatUtcTime} from './datetime.mjs';

const units={reward_units:'消费值',cny_fen:'人民币（分）'};

export default function RewardCampaignFundingPanel({
  token,onExpired,request,confirmAction
}){
  const [accounts,setAccounts]=useState([]);
  const [credits,setCredits]=useState([]);
  const [holds,setHolds]=useState([]);
  const [entries,setEntries]=useState([]);
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [applyOpen,setApplyOpen]=useState(false);
  const [form,setForm]=useState({
    budget_unit:'reward_units',
    amount:1,
    source_ref:'',
    evidence_note:''
  });
  const lock=useRef(false);

  async function load(){
    if(lock.current)return;
    lock.current=true;
    setBusy(true);
    setError('');
    try{
      const [a,c,h]=await Promise.all([
        request('merchant/reward-campaign-funding/accounts?page=1&page_size=20',{token}),
        request('merchant/reward-campaign-funding/credits?page=1&page_size=20',{token}),
        request('merchant/reward-campaign-funding/holds?page=1&page_size=20',{token})
      ]);
      setAccounts(a.items||[]);
      setCredits(c.items||[]);
      setHolds(h.items||[]);
      if(a.items?.[0]?.id){
        const e=await request(
          'merchant/reward-campaign-funding/entries?account_id='+
          a.items[0].id+'&page=1&page_size=20',
          {token}
        );
        setEntries(e.items||[]);
      }else{
        setEntries([]);
      }
    }catch(e){
      setError(e.message||'广告资金加载失败');
      if(e.status===401||e.status===403)onExpired();
    }finally{
      lock.current=false;
      setBusy(false);
    }
  }

  useEffect(()=>{load();},[token]);

  async function applyCredit(){
    if(!(await confirmAction('确认提交广告资金入账申请？未完成真实到账核验前不会增加余额。')))return;
    try{
      await request('merchant/reward-campaign-funding/credit-apply',{
        token,
        body:{
          funding_party:'merchant',
          budget_unit:form.budget_unit,
          amount:String(form.amount),
          source_kind:'manual_application',
          source_ref:form.source_ref,
          evidence_note:form.evidence_note
        }
      });
      setApplyOpen(false);
      await load();
    }catch(e){
      setError(e.message||'入账申请失败');
    }
  }

  const available=accounts.reduce(
    (sum,row)=>sum+Number(row.available_units||0),0
  );

  return <Card
    title="广告资金账户"
    extra={<Space>
      <Button onClick={load} disabled={busy}>刷新</Button>
      <Button type="primary" onClick={()=>setApplyOpen(true)}>入账申请</Button>
    </Space>}
    style={{marginBottom:16}}
  >
    <Alert
      type={available>0?'info':'warning'}
      showIcon
      style={{marginBottom:12}}
      message={
        available>0
          ?'以下余额来自本商家真实广告资金账户。'
          :'当前没有可用广告资金。平台未确认真实资金来源前，广告无法启动。'
      }
    />
    {error&&<Alert type="error" showIcon style={{marginBottom:12}} message={error}/>}
    <Table
      rowKey="id"
      loading={busy}
      dataSource={accounts}
      locale={{emptyText:'暂无广告资金账户'}}
      pagination={false}
      columns={[
        {title:'单位',dataIndex:'budget_unit',render:v=>units[v]||v},
        {title:'可用余额',dataIndex:'available_units'},
        {title:'冻结余额',dataIndex:'reserved_units'},
        {title:'已消耗',dataIndex:'spent_units'},
        {title:'累计入账',dataIndex:'funded_units'}
      ]}
    />
    <Tabs
      items={[
        {key:'credits',label:'入账申请',children:
          <Table
            rowKey="id"
            dataSource={credits}
            locale={{emptyText:'暂无入账申请'}}
            pagination={false}
            columns={[
              {title:'金额',dataIndex:'amount'},
              {title:'状态',dataIndex:'state',render:v=><Tag>{v}</Tag>},
              {title:'拒绝原因',dataIndex:'review_reason'}
            ]}
          />
        },
        {key:'holds',label:'预算冻结',children:
          <Table
            rowKey="id"
            dataSource={holds}
            locale={{emptyText:'暂无冻结记录'}}
            pagination={false}
            columns={[
              {title:'广告',dataIndex:'campaign_id'},
              {title:'金额',dataIndex:'amount'},
              {title:'状态',dataIndex:'state'}
            ]}
          />
        },
        {key:'entries',label:'资金流水',children:
          <Table
            rowKey="id"
            dataSource={entries}
            locale={{emptyText:'暂无资金流水'}}
            pagination={false}
            columns={[
              {title:'类型',dataIndex:'event_type'},
              {title:'金额',dataIndex:'amount'},
              {title:'可用余额',dataIndex:'available_after'},
              {title:'时间',dataIndex:'created_at',render:formatUtcTime}
            ]}
          />
        }
      ]}
    />
    <Modal
      centered
      open={applyOpen}
      title="广告资金入账申请"
      onCancel={()=>setApplyOpen(false)}
      footer={[
        <Button key="c" onClick={()=>setApplyOpen(false)}>取消</Button>,
        <Button key="o" type="primary" onClick={applyCredit}>提交申请</Button>
      ]}
    >
      <Form layout="vertical">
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
          <InputNumber min={1} value={form.amount}
            onChange={v=>setForm({...form,amount:v})}/>
        </Form.Item>
        <Form.Item label="来源唯一标识">
          <Input value={form.source_ref}
            onChange={e=>setForm({...form,source_ref:e.target.value})}/>
        </Form.Item>
        <Form.Item label="凭证说明">
          <Input.TextArea value={form.evidence_note}
            onChange={e=>setForm({...form,evidence_note:e.target.value})}/>
        </Form.Item>
      </Form>
    </Modal>
  </Card>;
}
