import React, {
  useState, useEffect
} from 'react';

import {
  Alert, Button, Card, Col, DatePicker,
  Empty, Form, Input, Row, Space,
  Statistic, Table, Typography
} from 'antd';

import dayjs from 'dayjs';
import { api } from './api.mjs';

const { RangePicker } = DatePicker;

const fields = [
  ['play_events', '播放开始事件'],
  ['product_click_events', '商品点击事件'],
  ['play_users', '播放用户数'],
  ['product_click_users', '点击用户数'],
];

function beijingToday() {
  return new Date(Date.now() + 8 * 60 * 60 * 1000)
    .toISOString()
    .slice(0, 10);
}

function defaultRange() {
  const today = dayjs(beijingToday());

  return [today.subtract(6,'day'),today];
}

function defaultQuery() {
  const range = defaultRange();

  return {
    start_date: range[0].format('YYYY-MM-DD'),
    end_date: range[1].format('YYYY-MM-DD'),
    page: 1,
    page_size: 20,
  };
}

function validCount(value) {
  return typeof value === 'string' &&
    /^\d+$/.test(value);
}

export function VideoStatistics({
  token, onExpired
}) {
  const [form] = Form.useForm();

  const [query,setQuery] = useState(defaultQuery);
  const [data,setData] = useState(null);
  const [loading,setLoading] = useState(true);
  const [error,setError] = useState('');
  const [revision,setRevision] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    let current = true;

    setLoading(true);
    setError('');
    setData(null);

    const params = new URLSearchParams(
      Object.entries(query).map(
        ([k,v]) => [k,String(v)]
      )
    );

    api(
      'merchant/video-statistics?' + params,
      {token,signal:controller.signal}
    ).then(result => {
      if (!current) return;

      if (!result?.summary ||
          !Array.isArray(result.items) ||
          !validCount(result.total) ||
          !fields.every(
            ([key]) => validCount(
              result.summary[key]
            )
          )) {
        throw new Error('统计接口返回格式异常');
      }

      setData(result);

    }).catch(err => {
      if (!current ||
          controller.signal.aborted) return;

      if (err?.status === 401) {
        onExpired?.();
        return;
      }

      setError(
        err?.message || '视频统计读取失败'
      );

    }).finally(() => {
      if (current) setLoading(false);
    });

    return () => {
      current = false;
      controller.abort();
    };

  },[token,query,revision,onExpired]);

  function search(values) {
    const range = values.range;
    const id = String(
      values.video_id || ''
    ).trim();

    if (!range?.[0] || !range?.[1]) return;

    setQuery({
      start_date: range[0].format('YYYY-MM-DD'),
      end_date: range[1].format('YYYY-MM-DD'),
      ...(id ? {video_id:id} : {}),
      page:1,
      page_size:query.page_size,
    });
  }

  function reset() {
    form.setFieldsValue({
      range:defaultRange(),
      video_id:'',
    });

    setQuery(defaultQuery());
  }

  const columns = [
    {
      title:'视频编号',
      dataIndex:'video_id',
      width:150,
    },
    {
      title:'视频标题',
      dataIndex:'title',
      ellipsis:true,
      render:value=>value || '—',
    },
    ...fields.map(([key,label])=>({
      title:label,
      dataIndex:key,
      align:'right',
      width:145,
    })),
  ];

  return (
    <div>
      <div className="head">
        <h1>视频转化统计</h1>
      </div>

      <Space
        direction="vertical"
        size={12}
        style={{width:'100%'}}
      >
        <Card size="small">
          <Form
            form={form}
            layout="inline"
            initialValues={{
              range:defaultRange(),
              video_id:'',
            }}
            onFinish={search}
            style={{rowGap:12}}
          >
            <Form.Item
              name="range"
              label="统计日期（北京时间）"
              rules={[{required:true}]}
            >
              <RangePicker
                allowClear={false}
                disabledDate={date =>
                  date.format('YYYY-MM-DD') >
                  beijingToday()
                }
              />
            </Form.Item>

            <Form.Item
              name="video_id"
              label="视频编号"
              rules={[{
                pattern:/^[1-9][0-9]{0,19}$/,
                message:'请输入正确的视频编号',
              }]}
            >
              <Input
                placeholder="全部视频"
                allowClear
                maxLength={20}
                style={{width:170}}
              />
            </Form.Item>

            <Form.Item>
              <Space>
                <Button
                  type="primary"
                  htmlType="submit"
                  loading={loading}
                >
                  查询
                </Button>

                <Button onClick={reset}>
                  重置
                </Button>

                <Button
                  onClick={()=>
                    setRevision(n=>n+1)
                  }
                >
                  刷新
                </Button>
              </Space>
            </Form.Item>
          </Form>

          <Typography.Text
            type="secondary"
            style={{
              display:'block',
              marginTop:12,
              fontSize:12,
            }}
          >
            统计日期采用北京时间，查询范围最长366天。
          </Typography.Text>
        </Card>

        <Alert
          type="info"
          showIcon
          message="统计说明"
          description="仅统计登录用户上报的播放开始和商品点击事件。用户数按查询范围去重，不代表有效观看、成交或奖励资格。"
        />

        {error && (
          <Alert
            type="error"
            showIcon
            message={error}
            action={
              <Button
                size="small"
                onClick={()=>setRevision(n=>n+1)}
              >
                重试
              </Button>
            }
          />
        )}

        <Row gutter={[12,12]}>
          {fields.map(([key,label])=>(
            <Col
              key={key}
              xs={12}
              xl={6}
            >
              <Card
                size="small"
                loading={loading}
              >
                <Statistic
                  title={label}
                  value={
                    data?.summary?.[key] ?? '—'
                  }
                />
              </Card>
            </Col>
          ))}
        </Row>

        <Card
          size="small"
          title="视频统计明细"
          extra={
            <Typography.Text type="secondary">
              成交归因暂未开放
            </Typography.Text>
          }
        >
          <Table
            rowKey="video_id"
            columns={columns}
            dataSource={data?.items || []}
            loading={loading}
            size="middle"
            scroll={{x:1050}}
            locale={{
              emptyText:<Empty description={
                error
                  ? '统计数据读取失败'
                  : '当前范围暂无视频统计事件'
              }/>
            }}
            pagination={{
              current:query.page,
              pageSize:query.page_size,
              total:Number(data?.total || 0),
              showSizeChanger:true,
              pageSizeOptions:[10,20,50,100],
              showTotal:total=>`共 ${total} 条`,
              onChange:(page,size)=>
                setQuery(previous=>({
                  ...previous,
                  page:size===previous.page_size
                    ? page:1,
                  page_size:size,
                })),
            }}
          />
        </Card>
      </Space>
    </div>
  );
}
