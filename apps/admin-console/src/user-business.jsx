import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useEffect,useState} from 'react';
import {Alert,Button,Card,Descriptions,Empty,Space,Spin,Table,Pagination,Tabs} from 'antd';
import {WalletOutlined,TagsOutlined} from '@ant-design/icons';
import {api} from './api.mjs';
import {fieldDisplay} from './display-labels.mjs';
const sections={
 orders:{title:'订单记录',key:'public_id',fields:[['订单编号','public_id'],['商家','merchant_name'],['门店','store_name'],['原状态','status'],['订单金额（记录值）','total_amount'],['创建时间','created_at']]},
 contribution_entries:{title:'消费值流水',key:'id',fields:[['记录编号','id'],['版本','revision'],['变动单位','delta_units'],['变动前单位','before_units'],['变动后单位','after_units'],['创建时间','created_at']]},
 voucher_intents:{title:'消费券计划记录',key:'id',fields:[['记录编号','id'],['类型','event_kind'],['计划单位','planned_units'],['原状态','state'],['创建时间','created_at']]},
 referral_requests:{title:'推荐绑定申请',key:'id',fields:[['记录编号','id'],['推荐人编号','referrer_public_id'],['来源','source_channel'],['原状态','state'],['创建时间','created_at']]},
 team_memberships:{title:'直接团队关系',key:'team_id',fields:[['团队编号','team_id'],['团队名称','team_name'],['服务商用户编号','provider_public_id'],['服务商原状态','provider_status']]}
};
const text=v=>v===null||v===undefined||v===''?'—':String(v);
const fieldLabels={
 event_kind:{gift_grant:'礼包发放',release:'消费值释放',dispatch:'平台发放',ownership:'消费券确权',redeem:'消费券核销',destroy:'消费券销毁'},
 state:{draft:'待确认',released:'已入账',submitted:'已提交',pending:'待处理',approved:'已通过',rejected:'未通过'},
 status:{draft:'待支付',reserved:'待支付',paid:'待发货',shipped:'待收货',received:'已收货',cancelled:'已取消',expired:'已关闭',completed:'已完成'}
};
const fieldText=(dataIndex,v)=>{
 const raw=text(v);
 if(raw==='—')return raw;
 const mapped=fieldLabels[dataIndex]?.[String(v)];
 if(mapped)return mapped;
 return fieldDisplay(dataIndex,v);
};
const units=v=>typeof v==='string'&&/^-?[0-9]+$/.test(v);
function validOverview(d,id){
 return d?.public_id===id&&['contribution_account','voucher_account'].every(k=>d[k]===null||(d[k]&&units(d[k].balance_units)))&&Object.keys(sections).every(k=>units(d.record_counts?.[k]));
}
export function UserBusiness({id,token,onExpired}){
 const [overview,setOverview]=useState(null),[overviewError,setOverviewError]=useState(''),[overviewRetry,retryOverview]=useState(0);
 const [section,setSection]=useState('orders'),[page,setPage]=useState(1),[size,setSize]=useState(20),[result,setResult]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(true),[retry,refresh]=useState(0);
 const endpoint='admin/users/v2/business?public_id='+encodeURIComponent(id);
 useEffect(()=>{
  const ctrl=new AbortController();setOverview(null);setOverviewError('');
  api(endpoint+'&section=overview',{token,signal:ctrl.signal}).then(d=>{if(ctrl.signal.aborted)return;if(!validOverview(d,id))throw Error('INVALID_OVERVIEW');setOverview(d);}).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403){onExpired();return;}setOverviewError(e.status===503?'资产与关联概览暂不可用':'资产与关联概览读取失败');});
  return()=>ctrl.abort();
 },[endpoint,id,token,onExpired,overviewRetry]);
 useEffect(()=>{
  const ctrl=new AbortController();setResult(null);setBusy(true);setError('');
  api(endpoint+'&section='+section+'&page='+page+'&page_size='+size,{token,signal:ctrl.signal}).then(d=>{
   if(ctrl.signal.aborted)return;
   if(d?.public_id!==id||d.section!==section||!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0||d.page!==page||d.page_size!==size)throw Error('INVALID_SECTION');
   setResult(d);
   const last=Math.max(1,Math.ceil(d.total/size));if(page>last)setPage(last);
  }).catch(e=>{if(ctrl.signal.aborted)return;if(e.status===401||e.status===403){onExpired();return;}setError(e.status===503?'该类记录暂不可用':'业务记录读取失败');}).finally(()=>{if(!ctrl.signal.aborted)setBusy(false);});
  return()=>ctrl.abort();
 },[endpoint,id,token,onExpired,section,page,size,retry]);
 const config=sections[section];
 const account=(name,value)=><Card
      size="small"
      className={'v3-asset-card '+(
        name==='消费值账户'?'v3-asset-contribution':'v3-asset-voucher'
      )}
      title={<Space>
        {name==='消费值账户'?<WalletOutlined/>:<TagsOutlined/>}
        {name}
      </Space>}
    ><div className="user-business-amount">{value===null?'未建立账户':text(value.balance_units)}</div>{value!==null&&<p>数据库记录单位；不换算金额或推断可使用额度。</p>}</Card>;
 return <section className="user-business v3-user-business" aria-label="账户与业务管理" data-testid="user-business">
  <Card className="v3-asset-overview" title="资产账户概览" extra={<Button onClick={()=>retryOverview(n=>n+1)}>刷新资产</Button>}>
   {overviewError?<Alert showIcon type="warning" message={overviewError} action={<Button onClick={()=>retryOverview(n=>n+1)}>重试资产</Button>}/>:!overview?<div role="status"><Spin/> 正在读取资产</div>:<>
    <div className="user-business-accounts">{account('消费值账户',overview.contribution_account)}{account('消费券账户',overview.voucher_account)}</div>
    <Descriptions bordered size="small" column={{xs:1,sm:2,lg:3}} items={Object.entries(sections).map(([key,v])=>({key,label:v.title+'数',children:text(overview.record_counts[key])}))}/>
   </>}
   <p>仅显示授权账户原始记录。未建立账户与余额为0不同；不将草稿、订单金额或推荐记录认定为实际收益、已支付消费或已生效关系。</p>
  </Card>
  <Card className="v3-business-records" title="关联业务记录">
   
<Tabs
  className="user-business-tabs"
  activeKey={section}
  items={Object.entries(sections).map(([key,v])=>({
    key,label:v.title
  }))}
  onChange={key=>{
    setSection(key);
    setPage(1);
  }}
/>

   {error&&<Alert showIcon type="warning" message={error} action={<Button onClick={()=>refresh(n=>n+1)}>重试记录</Button>}/>}
   <Table data-testid="user-business-table" rowKey={config.key} size="small" scroll={{x:'max-content'}} loading={busy} pagination={false} dataSource={result?.items??[]} columns={config.fields.map(([title,dataIndex])=>({title,dataIndex,render:v=>isTimeField(dataIndex)?formatUtcTime(v):fieldText(dataIndex,v)}))} locale={{emptyText:error?'未读取记录':busy?'正在读取':<Empty description="暂无记录"/>}}/>
   
<div className="v3-user-pagination">
  <span data-testid="user-business-page">
    {result?'共 '+result.total+' 条记录':'记录数未读取'}
  </span>
  <Pagination
    aria-label="关联业务记录分页"
    current={page}
    pageSize={size}
    total={Math.min(result?.total??0,10000*size)}
    pageSizeOptions={[10,20,50,100]}
    showSizeChanger
    showQuickJumper
    showLessItems
    disabled={busy||!result||Boolean(error)}
    onChange={(nextPage,nextSize)=>{
      if(nextSize!==size){
        setSize(nextSize);
        setPage(1);
      }else{
        setPage(nextPage);
      }
    }}
  />
</div>

   <p>消费券计划、推荐绑定申请及团队直接关系按服务端原状态展示。账户变更、备注、等级和交易执行未开放。</p>
  </Card>
 </section>;
}
