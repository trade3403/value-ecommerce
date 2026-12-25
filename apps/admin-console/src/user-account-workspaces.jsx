import {formatUtcTime,isTimeField} from './datetime.mjs';
import React,{useCallback,useEffect,useState} from 'react';
import {Alert,Button,Card,Input,Space,Table,Tag,Pagination} from 'antd';
import {api} from './api.mjs';
import {UserList} from './user-pages.jsx';
import {UserBusiness} from './user-business.jsx';
const txt=v=>v==null||v===''?'—':String(v);
export function MembershipTiers({token,onExpired}){
 const [keyword,setKeyword]=useState(''),[filter,setFilter]=useState(''),[page,setPage]=useState(1),[result,setResult]=useState(null),[busy,setBusy]=useState(true),[error,setError]=useState(''),[retry,refresh]=useState(0);
 useEffect(()=>{const c=new AbortController();setBusy(true);setResult(null);setError('');
 const q=new URLSearchParams({page:String(page),page_size:'20',...(filter?{keyword:filter}:{})});
 api('admin/users/v2/tiers?'+q,{token,signal:c.signal}).then(d=>{if(c.signal.aborted)return;if(!Array.isArray(d.items)||!Number.isSafeInteger(d.total)||d.total<0)throw Error('INVALID_TIERS');setResult(d);}).catch(e=>{if(c.signal.aborted)return;if(e.status===401){onExpired();return;}setError(e.status===403?'没有会员等级查询权限':e.status===503?'会员等级数据库暂不可用':'会员等级读取失败');}).finally(()=>{if(!c.signal.aborted)setBusy(false);});
 return()=>c.abort();},[token,onExpired,page,filter,retry]);
 const columns=[['等级编码','tier_code'],['等级名称','tier_name'],['说明','description'],['排序','sort_order'],['配置状态','status'],['关联会员记录数','record_count'],['创建时间','created_at'],['更新时间','updated_at']].map(([title,dataIndex])=>({title,dataIndex,render:v=>isTimeField(dataIndex)?formatUtcTime(v):txt(v)}));
 return <section className="user-workspace v3-membership-workspace" data-testid="membership-tiers"><div className="head"><div><h1>会员等级</h1><p>查询平台会员等级配置及关联记录</p></div><Tag color="blue">只读配置</Tag></div><Card><form className="user-search" onSubmit={e=>{e.preventDefault();setPage(1);setFilter(keyword.trim());refresh(n=>n+1);}}><label>等级名称 / 编码<Input aria-label="会员等级关键词" placeholder="请输入等级名称或编码" value={keyword} maxLength={120} onChange={e=>setKeyword(e.target.value)}/></label><Space wrap><Button type="primary" htmlType="submit" disabled={busy}>查询等级</Button><Button htmlType="button" disabled={busy} onClick={()=>{setKeyword('');setFilter('');setPage(1);refresh(n=>n+1);}}>重置</Button><Button htmlType="button" disabled={busy} onClick={()=>refresh(n=>n+1)}>刷新</Button></Space></form></Card><Card title="等级配置列表"><p className="v3-user-note">展示真实等级配置与关联记录数量；不把历史记录数当作有效会员数量，等级生效和权益规则尚未开放修改。</p>{error&&<Alert type="error" showIcon message={error} action={<Button onClick={()=>refresh(n=>n+1)}>重试</Button>}/>}<Table rowKey="id" loading={busy} pagination={false} scroll={{x:'max-content'}} columns={columns} dataSource={result?.items??[]} locale={{emptyText:error?'未读取等级':'暂无等级配置'}}/>
<div className="v3-user-pagination">
  <span>
    {result?'共 '+result.total+' 条记录':'总数未读取'}
  </span>
  <Pagination
    aria-label="会员等级分页"
    current={page}
    pageSize={20}
    total={Math.min(result?.total??0,200000)}
    showSizeChanger={false}
    showQuickJumper
    showLessItems
    disabled={busy||!result||Boolean(error)}
    onChange={nextPage=>setPage(nextPage)}
  />
</div>
</Card></section>;
}
export function AccountWorkspace({token,onExpired}){
 const [id,setId]=useState(null),[filters,setFilters]=useState({keyword:'',status:''}),[route,setRoute]=useState({page:1,size:10});
 const onPage=useCallback((page,size)=>setRoute({page,size}),[]);
 if(!id)return <UserList accountMode route={route} filters={filters} onFilters={v=>{setFilters(v);setRoute(r=>({...r,page:1}));}} onPage={onPage} onOpen={v=>setId(v)} token={token} onExpired={onExpired}/>;
 return <section className="user-workspace v3-account-workspace" data-testid="account-workspace"><div className="head"><div><h1>账户详情</h1><p>用户编号：{id}</p></div><Button onClick={()=>setId(null)}>返回账户列表</Button></div><UserBusiness key={id} id={id} token={token} onExpired={onExpired}/></section>;
}
