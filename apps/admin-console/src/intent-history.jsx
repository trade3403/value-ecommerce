import React,{useEffect,useRef,useState} from 'react';
import {Alert,Button,Card,Table,Tag} from 'antd';
import {api} from './api.mjs';
import {mappedLabel} from './display-labels.mjs';
import {
  intentHistoryPath,
  parseIntentHistory,
  intentHistoryError
} from './intent-history-data.mjs';

export function IntentHistory({kind,token,onExpired}){
  const [page,setPage]=useState(1);
  const [size,setSize]=useState(20);
  const [revision,setRevision]=useState(0);
  const [rows,setRows]=useState([]);
  const [total,setTotal]=useState(0);
  const [loading,setLoading]=useState(true);
  const [error,setError]=useState('');
  const [forbidden,setForbidden]=useState(false);

  const expiredRef=useRef(onExpired);
  expiredRef.current=onExpired;

  const local=kind==='local-life';
  const title=local?'本地生活意向记录':'点餐意向记录';

  useEffect(()=>{
    const ctrl=new AbortController();

    setLoading(true);
    setRows([]);
    setError('');
    setForbidden(false);

    async function load(){
      try{
        const data=await api(
          intentHistoryPath(kind,page,size),
          {token,signal:ctrl.signal}
        );

        if(ctrl.signal.aborted)return;

        const result=parseIntentHistory(data,page,size);

        const last=Math.max(
          1,Math.ceil(result.total/size)
        );

        if(page>last){
          setPage(last);
          return;
        }

        setRows(result.items);
        setTotal(result.total);

      }catch(e){
        if(ctrl.signal.aborted)return;

        setRows([]);
        setTotal(0);
        setError(intentHistoryError(e));
        setForbidden(e.status===403);

        if(e.status===401){
          expiredRef.current?.();
        }

      }finally{
        if(!ctrl.signal.aborted)setLoading(false);
      }
    }

    load();

    return ()=>ctrl.abort();

  },[kind,token,page,size,revision]);

  const columns=[
    {
      title:'记录编号',
      dataIndex:'intent_id'
    },
    {
      title:'用户编号',
      dataIndex:'user_id'
    },
    {
      title:local?'当前服务名称':'当前品牌名称',
      dataIndex:'current_title'
    },
    ...(local?[
      {
        title:'意向类型',
        dataIndex:'trade_mode',
        render:v=>mappedLabel(v,'其他类型')
      }
    ]:[
      {
        title:'菜品编号',
        dataIndex:'item_public_id',
        render:v=>v||'—'
      },
      {
        title:'数量',
        dataIndex:'quantity',
        align:'right'
      }
    ]),
    {
      title:'当前状态',
      dataIndex:'state',
      render:v=><Tag>{mappedLabel(v,'其他状态')}</Tag>
    },
    {
      title:'提交时间（UTC）',
      dataIndex:'created_at'
    }
  ];

  return <Card
    title={title}
    extra={<Button
      loading={loading}
      disabled={forbidden}
      aria-label={'刷新'+title}
      onClick={()=>setRevision(v=>v+1)}
    >刷新</Button>}
  >
    <Alert
      type="info"
      showIcon
      style={{marginBottom:12}}
      message="以下为消费者提交的意向记录，不代表已支付、已核销或正式交易订单。"
    />

    {error&&<Alert
      type={forbidden?'warning':'error'}
      showIcon
      role="alert"
      style={{marginBottom:12}}
      message={error}
      action={!forbidden&&<Button
        size="small"
        disabled={loading}
        onClick={()=>setRevision(v=>v+1)}
      >重试</Button>}
    />}

    {!error&&<Table
      size="small"
      rowKey="intent_id"
      scroll={{x:'max-content'}}
      loading={loading}
      columns={columns}
      dataSource={rows}
      locale={{
        emptyText:loading?'正在读取记录':'暂无意向记录'
      }}
      pagination={{
        current:page,
        pageSize:size,
        total,
        disabled:loading,
        pageSizeOptions:[10,20,50,100],
        showSizeChanger:true,
        showQuickJumper:true,
        showTotal:n=>'共 '+n+' 条记录',
        onChange:(nextPage,nextSize)=>{
          setPage(nextSize===size?nextPage:1);
          setSize(nextSize);
        }
      }}
    />}
  </Card>;
}
