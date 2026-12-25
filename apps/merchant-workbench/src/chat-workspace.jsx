import {formatUtcTime,isTimeField} from './datetime.mjs';
import React, {useCallback, useEffect, useState} from 'react';
import {Alert, Button, Card, Input, Space, Spin, Table, Tag} from 'antd';
import {api} from './api.mjs';

const messageFor = (e) => e.status === 401 ? '登录凭据错误或会话已失效' : e.status === 403 ? '没有访问权限' : e.status === 422 ? '请核对输入信息' : e.status === 503 ? '买家消息暂不可用' : '服务暂不可用，请稍后重试';

function parseRoute() {
  const hash = String(location.hash || '');
  const match = hash.match(/^#\/chat(?:\/([A-Za-z0-9_-]{1,36}))?$/);
  if (!hash.startsWith('#/chat')) return null;
  if (!match) return {invalid: true, id: null};
  return {invalid: false, id: match[1] || null};
}

function chatRoute(id) {
  return id ? `#/chat/${encodeURIComponent(id)}` : '#/chat';
}

export function ChatWorkspace({token, onExpired}) {
  const [route, setRoute] = useState(() => parseRoute() || {id: null});
  const go = useCallback((next, replace = false) => {
    history[replace ? 'replaceState' : 'pushState'](null, '', next);
    setRoute(parseRoute() || {id: null});
  }, []);
  useEffect(() => {
    if (!parseRoute()) go(chatRoute(null), true);
    const sync = () => setRoute(parseRoute() || {id: null});
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    return () => {
      window.removeEventListener('hashchange', sync);
      window.removeEventListener('popstate', sync);
    };
  }, [go]);
  if (route.invalid) {
    return <Card title="买家消息"><Alert type="error" showIcon message="会话编号无效" /><Button aria-label="返回会话列表" onClick={() => go(chatRoute(null))}>返回列表</Button></Card>;
  }
  if (route.id) return <ChatDetail id={route.id} token={token} onExpired={onExpired} onBack={() => go(chatRoute(null))} />;
  return <ChatList token={token} onExpired={onExpired} onOpen={(id) => go(chatRoute(id))} />;
}

function ChatList({token, onExpired, onOpen}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [rows, setRows] = useState([]);
  const load = useCallback(() => {
    setBusy(true);
    setError('');
    api('merchant/chat/sessions?page=1&page_size=20', {token}).then((data) => {
      setRows(Array.isArray(data.items) ? data.items : []);
    }).catch((e) => {
      if (e.status === 401) onExpired();
      else setError(messageFor(e));
    }).finally(() => setBusy(false));
  }, [token, onExpired]);
  useEffect(() => { load(); }, [load]);
  return (
    <Card title="买家消息" extra={<Space><Tag color="green">真实 API</Tag><Button aria-label="刷新会话" autoInsertSpace={false} disabled={busy} onClick={load}>刷新</Button></Space>}>
      <Alert type="info" showIcon style={{marginBottom: 12}} message="仅本店店主可回复已建立的买家会话。发送结果以服务端记录为准。" />
      {error && <Alert type="error" showIcon style={{marginBottom: 12}} message={error} />}
      <Table
        rowKey="public_id"
        loading={busy}
        dataSource={rows}
        pagination={false}
        locale={{emptyText: '暂无买家会话'}}
        columns={[
          {title: '会话编号', dataIndex: 'public_id'},
          {title: '未读', dataIndex: 'unread_count'},
          {title: '创建时间', dataIndex: 'created_at',render:formatUtcTime},
          {title: '操作', key: 'open', render: (_, row) => <Button type="link" aria-label={'打开会话 ' + row.public_id} onClick={() => onOpen(row.public_id)}>回复</Button>},
        ]}
      />
    </Card>
  );
}

function ChatDetail({id, token, onExpired, onBack}) {
  const [busy, setBusy] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [items, setItems] = useState([]);
  const [draft, setDraft] = useState('');
  const load = useCallback(() => {
    setBusy(true);
    setError('');
    api('merchant/chat/sessions/' + encodeURIComponent(id) + '/messages', {token}).then((data) => {
      setItems(Array.isArray(data.items) ? data.items.slice().reverse() : []);
    }).catch((e) => {
      if (e.status === 401) onExpired();
      else setError(messageFor(e));
    }).finally(() => setBusy(false));
  }, [id, token, onExpired]);
  useEffect(() => { load(); }, [load]);
  async function send() {
    const text = draft.trim();
    if (!text || sending) return;
    setSending(true);
    setError('');
    try {
      await api('merchant/chat/sessions/' + encodeURIComponent(id) + '/messages', {
        token,
        body: {idempotency_key: 'm-' + Date.now(), body_text: text},
      });
      setDraft('');
      load();
    } catch (e) {
      if (e.status === 401) onExpired();
      else setError(messageFor(e));
    } finally {
      setSending(false);
    }
  }
  return (
    <Card title="会话详情" extra={<Button aria-label="返回会话列表" onClick={onBack}>返回列表</Button>} data-testid="merchant-chat-detail">
      <Alert type="info" showIcon style={{marginBottom: 12}} message="回复写入同一会话，买家端可看到店主消息。" />
      {error && <Alert type="error" showIcon style={{marginBottom: 12}} message={error} />}
      {busy ? <Spin /> : (
        <div style={{display: 'grid', gap: 8, marginBottom: 16}}>
          {items.length === 0 && <Alert type="info" showIcon message="暂无消息" />}
          {items.map((item) => (
            <div key={item.public_id} style={{padding: 12, background: '#f7f8fa', borderRadius: 8}}>
              <div style={{color: '#595959', fontSize: 12}}>{item.sender_public_id} · {formatUtcTime(item.created_at)}</div>
              <div>{item.body_text}</div>
            </div>
          ))}
        </div>
      )}
      <Space.Compact style={{width: '100%'}}>
        <Input.TextArea aria-label="回复内容" value={draft} maxLength={4000} rows={3} onChange={(e) => setDraft(e.target.value)} />
      </Space.Compact>
      <Button type="primary" style={{marginTop: 12}} aria-label="发送回复" loading={sending} disabled={!draft.trim()} onClick={send}>发送回复</Button>
    </Card>
  );
}
