import React,{useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Divider,Input,Select,Space,Spin,Switch,Table,Tag,Typography} from 'antd';
import {api} from './api.mjs';
import {mappedLabel} from './display-labels.mjs';

const messageFor=e=>e.status===401?'登录凭据错误或会话已失效':e.status===403?'没有访问权限':e.status===404?'记录不存在':e.status===422?(e.message==='NO_ORDERS'?'该周期没有可结算已支付订单':e.message==='SETTLEMENT_DISABLED'?'结算已关闭':e.message==='PAYOUT_DISABLED'?'打款模式为关闭':e.message==='DUPLICATE_STATEMENT'?'结算单标识重复':'请核对周期、费率与商家编号'):e.status===503?'结算服务暂不可用':'服务暂不可用，请稍后重试';

export function SettlementWorkspace({token,onExpired,onDirty}){
 const [cfg,setCfg]=useState(null),[items,setItems]=useState([]),[total,setTotal]=useState(0),[page,setPage]=useState(1);
 const [error,setError]=useState(''),[saved,setSaved]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(true);
 const [settlementOn,setSettlementOn]=useState(true),[commissionOn,setCommissionOn]=useState(true);
 const [cycle,setCycle]=useState('7'),[freeze,setFreeze]=useState('0');
 const [feePct,setFeePct]=useState('0.00'),[commPct,setCommPct]=useState('0.00');
 const [base,setBase]=useState('order_paid'),[payout,setPayout]=useState('local_record');
 const [wxMch,setWxMch]=useState(''),[wxApp,setWxApp]=useState(''),[wxSerial,setWxSerial]=useState(''),[wxKey,setWxKey]=useState(''),[wxPem,setWxPem]=useState('');
 const [bankName,setBankName]=useState(''),[bankAccName,setBankAccName]=useState(''),[bankAccNo,setBankAccNo]=useState(''),[bankBranch,setBankBranch]=useState('');
 const [destMerchant,setDestMerchant]=useState(''),[destOpenid,setDestOpenid]=useState(''),[destBankName,setDestBankName]=useState(''),[destAccName,setDestAccName]=useState(''),[destAccNo,setDestAccNo]=useState('');
 const [bankRef,setBankRef]=useState('');
 const [merchant,setMerchant]=useState(''),[periodStart,setPeriodStart]=useState(''),[periodEnd,setPeriodEnd]=useState('');
 const [detail,setDetail]=useState(null);
 const dirty=!!cfg&&(
  settlementOn!==!!cfg.settlement_enabled||commissionOn!==!!cfg.commission_enabled
  ||cycle!==String(cfg.cycle_days)||freeze!==String(cfg.freeze_days)
  ||feePct!==(cfg.service_fee_percent||'0.00')||commPct!==(cfg.provider_commission_percent||'0.00')
  ||base!==cfg.commission_base||payout!==cfg.payout_mode
  ||wxMch!==(cfg.wechat_mch_id||'')||wxApp!==(cfg.wechat_app_id||'')||wxSerial!==(cfg.wechat_serial_no||'')
  ||bankName!==(cfg.bank_name||'')||bankAccName!==(cfg.bank_account_name||'')||bankAccNo!==(cfg.bank_account_no||'')
  ||bankBranch!==(cfg.bank_branch||'')||(wxKey!==''&&wxKey!=='********')||(wxPem!==''&&wxPem!=='********')
 );
 useEffect(()=>{onDirty?.(dirty);},[dirty,onDirty]);
 async function loadAll(signal){
  setLoading(true);setError('');
  try{
   const [c,list]=await Promise.all([
    api('admin/settlement-config',{token,signal}),
    api('admin/settlement-statements?page='+page+'&page_size=10',{token,signal})
   ]);
   if(signal?.aborted)return;
   setCfg(c);setSettlementOn(!!c.settlement_enabled);setCommissionOn(!!c.commission_enabled);
   setCycle(String(c.cycle_days));setFreeze(String(c.freeze_days));
   setFeePct(c.service_fee_percent||'0.00');setCommPct(c.provider_commission_percent||'0.00');
   setBase(c.commission_base||'order_paid');setPayout(c.payout_mode||'local_record');
   setWxMch(c.wechat_mch_id||'');setWxApp(c.wechat_app_id||'');setWxSerial(c.wechat_serial_no||'');
   setWxKey(c.wechat_api_v3_key||'');setWxPem(c.wechat_private_key_pem||'');
   setBankName(c.bank_name||'');setBankAccName(c.bank_account_name||'');setBankAccNo(c.bank_account_no||'');setBankBranch(c.bank_branch||'');
   setItems(list.items||[]);setTotal(list.total||0);
  }catch(e){if(!signal?.aborted){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}}
  finally{if(!signal?.aborted)setLoading(false);}
 }
 useEffect(()=>{const ctrl=new AbortController();loadAll(ctrl.signal);return()=>ctrl.abort();},[token,page,onExpired]);
 async function saveConfig(){
  setBusy(true);setError('');setSaved('');
  try{
   const body={
    settlement_enabled:settlementOn,commission_enabled:commissionOn,
    cycle_days:cycle,freeze_days:freeze,
    service_fee_percent:feePct,provider_commission_percent:commPct,
    commission_base:base,payout_mode:payout,
    wechat_mch_id:wxMch||null,wechat_app_id:wxApp||null,wechat_serial_no:wxSerial||null,
    bank_name:bankName||null,bank_account_name:bankAccName||null,bank_account_no:bankAccNo||null,bank_branch:bankBranch||null
   };
   if(wxKey&&wxKey!=='********')body.wechat_api_v3_key=wxKey;
   if(wxPem&&wxPem!=='********')body.wechat_private_key_pem=wxPem;
   const d=await api('admin/settlement-config/save',{token,body});
   setCfg(d);setSettlementOn(!!d.settlement_enabled);setCommissionOn(!!d.commission_enabled);
   setCycle(String(d.cycle_days));setFreeze(String(d.freeze_days));
   setFeePct(d.service_fee_percent);setCommPct(d.provider_commission_percent);
   setBase(d.commission_base);setPayout(d.payout_mode);
   setWxMch(d.wechat_mch_id||'');setWxApp(d.wechat_app_id||'');setWxSerial(d.wechat_serial_no||'');
   setWxKey(d.wechat_api_v3_key||'');setWxPem(d.wechat_private_key_pem||'');
   setBankName(d.bank_name||'');setBankAccName(d.bank_account_name||'');setBankAccNo(d.bank_account_no||'');setBankBranch(d.bank_branch||'');
   setSaved('已保存结算/分佣与打款凭证');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function generate(){
  setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/settlement-statements/generate',{token,body:{merchant_public_id:merchant,period_start:periodStart,period_end:periodEnd}});
   setSaved('已生成结算单 '+d.statement_key+'，商家应收 '+d.net_merchant_amount);
   setDetail(d);await loadAll();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function confirm(id){
  setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/settlement-statements/confirm',{token,body:{statement_id:id}});
   setSaved(d.confirm_note||'已确认结算单');setDetail(d);await loadAll();
  }catch(e){
   const map={PAYOUT_CREDENTIALS_MISSING:'请先保存对应打款凭证',PAYOUT_DESTINATION_MISSING:'请先保存该商家收款账户',PAYOUT_CHANNEL_FAILED:'微信打款通道返回失败，请核对手凭证与商家 openid',PAYOUT_DISABLED:'打款已关闭'};
   setError(map[e.message]||messageFor(e));if(e.status===401||e.status===403)onExpired();
  }
  finally{setBusy(false);}
 }
 async function saveDest(){
  setBusy(true);setError('');setSaved('');
  try{
   await api('admin/merchant-payout-accounts/save',{token,body:{
    merchant_public_id:destMerchant,wechat_openid:destOpenid||null,
    bank_name:destBankName||null,bank_account_name:destAccName||null,bank_account_no:destAccNo||null
   }});
   setSaved('已保存商家收款账户');
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function markPaid(id){
  setBusy(true);setError('');setSaved('');
  try{
   const d=await api('admin/settlement-statements/mark-paid',{token,body:{statement_id:id,bank_reference:bankRef}});
   setSaved('已标记银行打款完成');setDetail(d);await loadAll();
  }catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 async function openDetail(id){
  setBusy(true);setError('');
  try{const d=await api('admin/settlement-statements/detail?statement_id='+encodeURIComponent(id),{token});setDetail(d);}
  catch(e){setError(messageFor(e));if(e.status===401||e.status===403)onExpired();}
  finally{setBusy(false);}
 }
 return <Space direction="vertical" size={16} style={{width:'100%'}}>
  <Card title="结算与分佣配置">
   <Alert type="info" showIcon style={{marginBottom:12}} message="周期、费率、分佣和微信/银行打款凭证都在本页配置。凭证齐备后确认结算单会按所选通道执行；银行模式先生成指令，执行后填写流水号标记已打款。"/>
   {error&&<Alert type="error" showIcon role="alert" style={{marginBottom:12}} message={error}/>}
   {saved&&<Alert type="success" showIcon style={{marginBottom:12}} message={saved}/>}
   {loading&&!cfg?<Spin/>:<>
    <Space wrap style={{marginBottom:12}}>
     <span>开放结算</span><Switch checked={settlementOn} onChange={setSettlementOn} aria-label="开放结算"/>
     <span>开放分佣计算</span><Switch checked={commissionOn} onChange={setCommissionOn} aria-label="开放分佣计算"/>
     <span>打款模式</span>
     <Select aria-label="打款模式" style={{width:220}} value={payout} onChange={setPayout}
      options={[{value:'local_record',label:'本地确认'},{value:'wechat',label:'微信打款'},{value:'bank',label:'银行打款'},{value:'disabled',label:'关闭打款确认'}]}/>
    </Space>
    <label htmlFor="settle-wx-mch">微信商户号</label>
    <Input id="settle-wx-mch" aria-label="结算微信商户号" value={wxMch} onChange={e=>setWxMch(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-wx-app">微信 AppID</label>
    <Input id="settle-wx-app" aria-label="结算微信 AppID" value={wxApp} onChange={e=>setWxApp(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-wx-serial">微信证书序列号</label>
    <Input id="settle-wx-serial" aria-label="结算微信证书序列号" value={wxSerial} onChange={e=>setWxSerial(e.target.value)} style={{maxWidth:360,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-wx-key">微信 APIv3 Key（已保存显示掩码）</label>
    <Input.Password id="settle-wx-key" aria-label="结算微信 APIv3 Key" value={wxKey} onChange={e=>setWxKey(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-wx-pem">微信商户私钥 PEM（已保存显示掩码）</label>
    <Input.TextArea id="settle-wx-pem" aria-label="结算微信商户私钥" value={wxPem} onChange={e=>setWxPem(e.target.value)} rows={4} style={{maxWidth:640,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-bank-name">付款银行名称</label>
    <Input id="settle-bank-name" aria-label="付款银行名称" value={bankName} onChange={e=>setBankName(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-bank-acc-name">付款账户名</label>
    <Input id="settle-bank-acc-name" aria-label="付款账户名" value={bankAccName} onChange={e=>setBankAccName(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-bank-acc-no">付款账号</label>
    <Input id="settle-bank-acc-no" aria-label="付款账号" value={bankAccNo} onChange={e=>setBankAccNo(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-bank-branch">开户支行</label>
    <Input id="settle-bank-branch" aria-label="开户支行" value={bankBranch} onChange={e=>setBankBranch(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 16px'}}/>
    <label htmlFor="settle-cycle">结算周期（天）</label>
    <Input id="settle-cycle" aria-label="结算周期天数" value={cycle} onChange={e=>setCycle(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-freeze">冻结天数</label>
    <Input id="settle-freeze" aria-label="冻结天数" value={freeze} onChange={e=>setFreeze(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-fee">平台服务费（%）</label>
    <Input id="settle-fee" aria-label="平台服务费百分比" value={feePct} onChange={e=>setFeePct(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-comm">服务商分佣（%）</label>
    <Input id="settle-comm" aria-label="服务商分佣百分比" value={commPct} onChange={e=>setCommPct(e.target.value)} style={{maxWidth:160,display:'block',margin:'8px 0 12px'}}/>
    <label htmlFor="settle-base">分佣基数</label>
    <Select id="settle-base" aria-label="分佣基数" style={{width:240,display:'block',margin:'8px 0 16px'}} value={base} onChange={setBase}
     options={[{value:'order_paid',label:'已支付订单金额'},{value:'service_fee',label:'平台服务费'}]}/>
    <Button type="primary" aria-label="保存结算分佣配置" loading={busy} onClick={saveConfig}>保存配置</Button>
   </>}
  </Card>
  <Card title="商家收款账户">
   <label htmlFor="dest-merchant">商家编号</label>
   <Input id="dest-merchant" aria-label="收款商家编号" value={destMerchant} onChange={e=>setDestMerchant(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="dest-openid">微信 openid</label>
   <Input id="dest-openid" aria-label="商家微信openid" value={destOpenid} onChange={e=>setDestOpenid(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="dest-bank">收款银行</label>
   <Input id="dest-bank" aria-label="商家收款银行" value={destBankName} onChange={e=>setDestBankName(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="dest-acc-name">收款户名</label>
   <Input id="dest-acc-name" aria-label="商家收款户名" value={destAccName} onChange={e=>setDestAccName(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="dest-acc-no">收款账号</label>
   <Input id="dest-acc-no" aria-label="商家收款账号" value={destAccNo} onChange={e=>setDestAccNo(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 16px'}}/>
   <Button aria-label="保存商家收款账户" loading={busy} onClick={saveDest}>保存收款账户</Button>
  </Card>
  <Card title="生成结算单">
   <label htmlFor="settle-merchant">商家编号 merchant_public_id</label>
   <Input id="settle-merchant" aria-label="商家编号" value={merchant} onChange={e=>setMerchant(e.target.value)} style={{maxWidth:320,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="settle-start">周期开始（YYYY-MM-DD）</label>
   <Input id="settle-start" aria-label="周期开始" value={periodStart} onChange={e=>setPeriodStart(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 12px'}}/>
   <label htmlFor="settle-end">周期结束（YYYY-MM-DD）</label>
   <Input id="settle-end" aria-label="周期结束" value={periodEnd} onChange={e=>setPeriodEnd(e.target.value)} style={{maxWidth:240,display:'block',margin:'8px 0 16px'}}/>
   <Button type="primary" aria-label="按配置生成结算单" loading={busy} onClick={generate}>生成结算单</Button>
  </Card>
  <Card title="结算记录" extra={<Tag>共 {total} 条</Tag>}>
   <Table scroll={{x:'max-content'}} rowKey="id" loading={loading} pagination={false} dataSource={items} locale={{emptyText:'暂无结算单'}} columns={[
    {title:'商家',dataIndex:'merchant_name'},
    {title:'标识',dataIndex:'statement_key'},
    {title:'订单数',dataIndex:'order_count'},
    {title:'成交额',dataIndex:'gross_amount'},
    {title:'服务费',dataIndex:'service_fee_amount'},
    {title:'分佣',dataIndex:'provider_commission_amount'},
    {title:'商家应收',dataIndex:'net_merchant_amount'},
    {title:'状态',dataIndex:'state',render:v=>v==='recorded'?<Tag color="green">已确认</Tag>:v==='draft'?<Tag>草稿</Tag>:<Tag>{mappedLabel(v,'其他状态')}</Tag>},
    {title:'操作',key:'ops',render:(_,r)=><Space>
     <Button type="link" aria-label={'查看结算单 '+r.statement_key} onClick={()=>openDetail(r.id)}>详情</Button>
     {r.state==='draft'&&<Button type="link" aria-label={'确认结算单 '+r.statement_key} onClick={()=>confirm(r.id)}>确认并打款</Button>}
     {r.state==='recorded'&&r.payout_mode==='wechat'&&!r.funds_moved&&<Button type="link" aria-label={'重试微信打款 '+r.statement_key} onClick={()=>confirm(r.id)}>重试微信打款</Button>}
     {r.state==='recorded'&&r.payout_mode==='bank'&&r.payout_state!=='paid'&&<Button type="link" aria-label={'标记已打款 '+r.statement_key} onClick={()=>markPaid(r.id)}>标记已打款</Button>}
    </Space>}
   ]}/>
   <label htmlFor="bank-ref">银行打款流水号（标记已打款时填写）</label>
   <Input id="bank-ref" aria-label="银行打款流水号" value={bankRef} onChange={e=>setBankRef(e.target.value)} style={{maxWidth:280,display:'block',margin:'8px 0 12px'}}/>
   <Space style={{marginTop:12}}>
    <Button aria-label="上一页结算单" disabled={page<=1||loading} onClick={()=>setPage(p=>p-1)}>上一页</Button>
    <Button aria-label="下一页结算单" disabled={loading||page*10>=total} onClick={()=>setPage(p=>p+1)}>下一页</Button>
   </Space>
   {detail&&<>
    <Divider/>
    <Typography.Title level={5}>结算单详情</Typography.Title>
    <Descriptions bordered size="small" column={2} items={[
     {key:'key',label:'标识',children:detail.statement_key},
     {key:'merchant',label:'商家',children:detail.merchant_name},
     {key:'gross',label:'成交额',children:detail.gross_amount},
     {key:'fee',label:'服务费',children:detail.service_fee_amount},
     {key:'comm',label:'分佣',children:detail.provider_commission_amount},
     {key:'net',label:'商家应收',children:detail.net_merchant_amount},
     {key:'state',label:'状态',children:detail.state},
     {key:'mode',label:'打款模式',children:detail.payout_mode},
     {key:'funds',label:'资金已出',children:detail.funds_moved?'是':'否'},
     {key:'payout',label:'打款状态',children:detail.payout?.state||'—'},
     {key:'ref',label:'通道流水',children:detail.payout?.provider_reference||'—'},
    ]}/>
   </>}
  </Card>
 </Space>;
}
