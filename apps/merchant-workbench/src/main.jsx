import {businessDialog} from './business-dialog.mjs';
import '../../shared-admin-ui/dialog-standard.css';
import React, {useState,useCallback,useEffect,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import {Layout, Menu, Card, Row, Col, Space, Tag, Segmented, Table, Empty, ConfigProvider, Button, Avatar, Breadcrumb} from 'antd';
import {DashboardOutlined, TeamOutlined, ShopOutlined, AppstoreOutlined, ShoppingCartOutlined, WalletOutlined, SafetyOutlined, SettingOutlined, MenuFoldOutlined, MenuUnfoldOutlined, BellOutlined, UserOutlined, BarChartOutlined, GiftOutlined, FileTextOutlined, VideoCameraOutlined, NotificationOutlined, ApartmentOutlined} from '@ant-design/icons';
import {menus} from './menu.mjs';
import './style.css';
import {ShopProfile} from './shop-profile.jsx';
import zhCN from 'antd/locale/zh_CN';
import '../../shared-admin-ui/admin-ui-v1.css';
import '../../shared-admin-ui/admin-layout-v2.css';
import './merchant-admin-v3.css';
import {api,livePages,pagePermission} from './api.mjs';
import {Login,LiveList} from './session.jsx';
import {SessionRestoreScreen,usePersistedSession} from './session-restore.jsx';
import {parseProductRoute,productRoute,productEditorRoute,parseOrderRoute,orderRoute} from './product-route.mjs';
import {parseVideoRoute,videoRoute} from './video-route.mjs';
import {VideoWorkspace} from './video-workspace.jsx';
import {VideoStatistics} from './video-statistics.jsx';
import {ProductDetailPage} from './product-detail-page.jsx';
import {OrderDetailPage} from './order-detail-page.jsx';
import {Dashboard} from './dashboard.jsx';
import {ProductEditor,ProductDraftList,merchantDraftRoot} from './product-editor.jsx';
import {ProductList} from './product-list.jsx';
import {RefundWorkspace} from './refund-workspace.jsx';
import {ShipmentWorkspace} from './shipment-workspace.jsx';
import {ChatWorkspace} from './chat-workspace.jsx';
import {ContributionWorkspace} from './contribution-workspace.jsx';
import {VoucherWorkspace} from './voucher-workspace.jsx';
import {ReconciliationWorkspace} from './reconciliation-workspace.jsx';
import {ConcessionWorkspace} from './concession-workspace.jsx';
const {Sider, Header, Content}=Layout;
const title="商家工作台";
const icons=[DashboardOutlined,TeamOutlined,ShopOutlined,ApartmentOutlined,AppstoreOutlined,ShoppingCartOutlined,WalletOutlined,GiftOutlined,FileTextOutlined,NotificationOutlined,VideoCameraOutlined,SafetyOutlined,SettingOutlined];
const menuLabel=(m)=><span data-testid={'nav-'+m.key}>{m.label}</span>;
const items=menus.map((m,i)=>({key:m.key,label:menuLabel(m),icon:React.createElement(icons[i%icons.length],{'aria-hidden':true}),...(m.children.length?{children:m.children.map(c=>({...c,label:menuLabel(c)}))}: {})}));
function readRoute(){const p=parseProductRoute(location.hash);if(p)return {...p,kind:'products'};const o=parseOrderRoute(location.hash);if(o)return o;const v=parseVideoRoute(location.hash);if(v)return {...v,kind:'videos'};return null;}

function activeFromLocation(record=readRoute()){
 if(record?.kind==='videos')
  return record.view==='reviews'?'video-5':'video-3';
 if(record)return record.kind+'-1';

 const hash=location.hash.split('?')[0];

 if(hash==='#/chat'||hash.startsWith('#/chat/'))
  return 'shop-3';

 if(hash==='#/shop-profile')return 'shop-1';

 if(hash.startsWith('#/concession'))return 'reward-1';

 const match=hash.match(
  /^#\/workspace\/([a-z0-9-]+)$/
 );

 if(match&&menus.some(m=>
  m.key===match[1]||
  m.children.some(c=>c.key===match[1])
 ))return match[1];

 return 'dashboard';
}

function menuHash(key){
 if(key==='dashboard')return '#/workspace/dashboard';
 if(key==='shop-1')return '#/shop-profile';
 if(key==='shop-3')return '#/chat';
 return '#/workspace/'+key;
}

function App(){const[active,setActive]=useState(()=>activeFromLocation());
 const[record,setRecord]=useState(readRoute);

 const dirty=useRef(false),saving=useRef(false),currentHash=useRef(location.hash);
 const [savedNotice,setSavedNotice]=useState('');
 const dirtyKind=useRef('product');
 const onDirty=useCallback(v=>{dirty.current=v;if(v){dirtyKind.current=readRoute()?.kind==='videos'?'video':'product';setSavedNotice('');}},[]);
 const onBusy=useCallback(v=>{saving.current=v;},[]);
 const routeConfirmPending=useRef(false);
const mayLeave=useCallback(async ()=>{
if(routeConfirmPending.current)return false;
routeConfirmPending.current=true;
try{
if(saving.current)return false;if(dirty.current&&!(await businessDialog.leave(dirtyKind.current==='video'?'有未保存的视频资料，确定离开？':'有未保存的商品资料，确定离开？')))return false;dirty.current=false;setSavedNotice('');return true;
}finally{
 routeConfirmPending.current=false;
}
},[]);
 const sync=useCallback(async ()=>{if(location.hash===currentHash.current)return;
const requestedHash=location.hash;
const previousHash=currentHash.current;

history.replaceState(
 null,'',
 previousHash||location.pathname+location.search
);

if(routeConfirmPending.current)return;

if(!(await mayLeave()))return;

if(currentHash.current!==previousHash||
   location.hash!==previousHash)return;

history.replaceState(
 null,'',
 requestedHash||location.pathname+location.search
);
currentHash.current=location.hash;const r=readRoute();setRecord(r);setActive(activeFromLocation(r));},[mayLeave]);
 useEffect(()=>{const unload=e=>{if(dirty.current||saving.current){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);window.addEventListener('hashchange',sync);window.addEventListener('popstate',sync);return()=>{window.removeEventListener('beforeunload',unload);window.removeEventListener('hashchange',sync);window.removeEventListener('popstate',sync);};},[sync]);
 const setRoute=useCallback((hash,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',hash);currentHash.current=location.hash;const r=readRoute();setRecord(r);setActive(activeFromLocation(r));},[]);
 const navigate=useCallback(async key=>{if(!(await mayLeave()))return;if(key==='products-1'||key==='orders-1'){setRoute(key==='products-1'?productRoute():orderRoute());return;}if(key==='video-1'||key==='video-3'){
      setRoute(videoRoute());return;
    }
    if(key==='video-5'){
      setRoute(videoRoute()+'&view=reviews');return;
    }history.pushState(null,'',menuHash(key));currentHash.current=location.hash;setRecord(null);setActive(key);},[mayLeave,setRoute]);
 const openProduct=useCallback(async (id,page,size)=>{if(!(await mayLeave()))return;history.replaceState(null,'',productRoute(null,page,size));setRoute(productRoute(String(id),page,size));},[mayLeave,setRoute]);
 const openOrder=useCallback(async (id,page,size)=>{if(!(await mayLeave()))return;history.replaceState(null,'',orderRoute(null,page,size));setRoute(orderRoute(id,page,size));},[mayLeave,setRoute]);
 const shipOrder=useCallback(async id=>{if(!(await mayLeave()))return;try{sessionStorage.setItem('ship_order_public_id',id);}catch(_){/* ignore */}if(readRoute())history.replaceState(null,'',location.pathname+location.search);currentHash.current=location.hash;setRecord(null);setActive('orders-3');},[mayLeave]);
 const openEditor=useCallback(async (mode,id,page=1,size=10)=>{if(!(await mayLeave()))return;const r=readRoute();if(!r?.id&&!r?.mode)history.replaceState(null,'',productRoute(null,page,size));setRoute(productEditorRoute(mode,id,page,size));},[mayLeave,setRoute]);
 const backRecord=useCallback(async ()=>{if(!(await mayLeave()))return;setRoute((record?.kind==='orders'?orderRoute:productRoute)(null,record?.page,record?.size),true);},[setRoute,record,mayLeave]);
 const saved=useCallback((id,revision,notice)=>{dirty.current=false;setSavedNotice(notice||('草稿保存成功 · 版本 '+revision+'，未发布商品'));setRoute(productEditorRoute('draft',id,record?.page,record?.size),true);},[record,setRoute]);
const[collapsed,setCollapsed]=useState(false);
const [visitedTabs,setVisitedTabs]=useState(['dashboard']);

useEffect(()=>{
 setVisitedTabs(previous=>
  previous.includes(active)
   ?previous:[...previous,active]
 );
},[active]);
const [openMenus,setOpenMenus]=useState(()=>menus.filter(m=>m.children.some(c=>c.key===active)).map(m=>m.key));useEffect(()=>{const group=menus.find(m=>m.children.some(c=>c.key===active));if(group)setOpenMenus(previous=>previous.includes(group.key)?previous:[...previous,group.key]);},[active]);const{session,enter,forget,restoring,restoreError,retryRestore}=usePersistedSession();const[logoutError,setLogoutError]=useState('');const[logoutBusy,setLogoutBusy]=useState(false);const[cap,setCap]=useState(null);const clear=useCallback(()=>{dirty.current=false;saving.current=false;setSavedNotice('');setCap(null);forget();setActive(activeFromLocation());setLogoutError('');},[forget]);const token=session?.token;useEffect(()=>{setCap(null);if(!token||active!=='products-1'||!session?.me.permissions?.includes(pagePermission('products-1')))return;const ctrl=new AbortController();api(merchantDraftRoot+'?page_size=1',{token,signal:ctrl.signal}).then(d=>{if(!ctrl.signal.aborted)setCap({token,enabled:Array.isArray(d.items)&&Number.isSafeInteger(d.total)});}).catch(e=>{if(!ctrl.signal.aborted){if(e.status===401)clear();else setCap({token,enabled:false});}});return()=>ctrl.abort();},[token,active,clear,session]);const draftEnabled=!!token&&cap?.token===token&&cap?.enabled===true;async function logout(){if(!(await mayLeave()))return;setLogoutBusy(true);try{await api('auth/logout',{token:session.token,body:{}});clear();}catch(e){if(e.status===401)clear();else setLogoutError('退出未确认，请重试');}finally{setLogoutBusy(false);}}if(restoring||restoreError)return <SessionRestoreScreen error={restoreError} onRetry={retryRestore}/>;if(!session)return <Login title={title} onLogin={enter}/>;const parent=menus.find(m=>m.key===active||m.children.some(c=>c.key===active));const name=parent?.children.find(c=>c.key===active)?.label||parent?.label||'仪表盘';return <ConfigProvider locale={zhCN} theme={{token:{colorPrimary:'#0055ff',borderRadius:4,borderRadiusLG:6,fontSize:13,controlHeight:32,controlHeightSM:24,controlHeightLG:40,colorText:'#303133',colorTextSecondary:'#606266',colorTextPlaceholder:'#737983',colorBorder:'#d5d9e0',colorSplit:'#ebeef5',colorLink:'#0055ff',motionDurationFast:'0.12s',motionDurationMid:'0.16s',motionDurationSlow:'0.22s',fontFamily:'Inter, Microsoft YaHei, system-ui, sans-serif'},components:{
    Table:{
        headerBg:'#edf3ff',
        headerColor:'#303133',
        rowHoverBg:'#f5f8fc',
        borderColor:'#ebeef5',
        cellPaddingBlock:10,
        cellPaddingInline:12,
        cellFontSize:13
    },
    Button:{
        fontWeight:400,
        primaryShadow:'none',
        defaultShadow:'none'
    },
    Input:{
        activeShadow:'0 0 0 2px rgba(0,85,255,.08)'
    },
    Select:{
        optionSelectedBg:'#edf3ff',
        optionActiveBg:'#f5f7fa'
    },
    Pagination:{
        itemSize:30,
        itemSizeSM:24
    },
    Modal:{
        titleFontSize:16
    },
    Menu:{darkItemBg:'#0e1e33',darkSubMenuItemBg:'#091728',darkItemColor:'#c8d5e6',darkItemHoverColor:'#ffffff',darkItemHoverBg:'#203a58',darkItemSelectedBg:'#0958d9',darkItemSelectedColor:'#ffffff',darkSubMenuItemSelectedColor:'#ffffff',itemHeight:38,itemMarginBlock:3,itemMarginInline:8,itemBorderRadius:6,subMenuItemBorderRadius:6,iconSize:16,itemPaddingInline:14}}}}>
<Layout hasSider className="shell admin-v3 merchant-admin-v3">
 <aside className="v3-navigation">
  <nav className="v3-primary" aria-label="商家工作台导航">
   <div className="v3-logo" title="价值电商平台">
    <span className="v3-brand-mark">VE</span>
   </div>
   {menus.filter(m=>
    m.key==='dashboard'||
    (m.children.length
     ?m.children.some(c=>
       !livePages[c.key]||
       session.me.permissions?.includes(pagePermission(c.key))
      )
     :!livePages[m.key]||
       session.me.permissions?.includes(pagePermission(m.key)))
   ).map(m=>{
    const selected=parent?.key===m.key;
    const item=items.find(i=>i.key===m.key);
    const shortLabels={
     dashboard:'首页',shop:'店铺',
     products:'商品',orders:'订单',
     contribution:'消费值',vouchers:'消费券',
     reward:'打赏',video:'短视频',
     finance:'财务',settings:'设置',
     ads:'广告',staff:'店员'
    };
    return <button
     type="button"
     key={m.key}
     title={m.label}
     aria-label={m.label}
     aria-current={selected?'page':undefined}
     className={'v3-primary-item'+(selected?' is-active':'')}
     onClick={async()=>{
      if(selected){
       setCollapsed(false);
       return;
      }
      const child=m.children.find(c=>
       !livePages[c.key]||
       session.me.permissions?.includes(pagePermission(c.key))
      );
      if(m.children.length&&!child)return;
      if((await navigate(child?.key||m.key))===false)return;
      setCollapsed(false);
     }}
    >
     {item?.icon||<AppstoreOutlined/>}
     <span>{shortLabels[m.key]||m.label}</span>
    </button>;
   })}
  </nav>
  {!collapsed&&
   <aside className="v3-secondary">
    <div className="v3-secondary-title">
     价值电商
     <small>商家工作台</small>
    </div>
    {parent&&parent.children.length>0&&<>
     <div className="v3-group-title">{parent.label}</div>
     <Menu
      aria-label={parent.label+'子菜单'}
      theme="light"
      mode="inline"
      selectedKeys={[active]}
      items={parent.children.filter(c=>
       !livePages[c.key]||
       session.me.permissions?.includes(pagePermission(c.key))
      ).map(c=>({
       key:c.key,
       label:c.label,
       icon:items.find(i=>i.key===parent.key)
        ?.children?.find(i=>i.key===c.key)?.icon
        ||<AppstoreOutlined/>
      }))}
      onClick={({key})=>{
       if(key!==active)navigate(key);
      }}
     />
    </>}
   </aside>}
 </aside>
<Layout><Header className="topbar"><Space><Button type="text" aria-label="切换菜单" icon={collapsed?<MenuUnfoldOutlined/>:<MenuFoldOutlined/>} onClick={()=>setCollapsed(!collapsed)}/><Breadcrumb items={[
     {title:<Button type="link" size="small"
       onClick={()=>navigate('dashboard')}>首页</Button>},
     ...(parent&&parent.key!==active
       ?[{title:parent.label}]:[]),
     {title:name},...(record?.mode?[{title:({new:'新增商品草稿',edit:'编辑商品草稿',draft:'编辑商品草稿',drafts:'商品草稿列表'})[record.mode]}]:record?.id?[{title:record.kind==='orders'?'订单详情':record.kind==='videos'?'视频详情':'商品详情'}]:[])]}/></Space><Space><BellOutlined/><Avatar icon={<UserOutlined/>}/><span>{session.me.user}</span><Button aria-label="退出登录" onClick={logout} loading={logoutBusy}>退出登录</Button>{logoutError&&<span role="alert">{logoutError}</span>}</Space></Header>
 <div className="workspace-tabs" aria-label="已访问页面">
  {visitedTabs.filter(key=>
   key==='dashboard'||
   !livePages[key]||
   session.me.permissions?.includes(pagePermission(key))
  ).map(key=>{
   const group=menus.find(m=>
    m.key===key||m.children.some(c=>c.key===key)
   );
   const label=group?.children.find(c=>c.key===key)?.label
    ||group?.label||key;
   return <span key={key}>
    <button
     type="button"
     className={active===key?'is-active':''}
     aria-current={active===key?'page':undefined}
     onClick={()=>{if(active!==key)navigate(key);}}
    >{key==='dashboard'?'仪表盘':label}</button>
    {key!=='dashboard'&&key!==active&&
     <button
      type="button"
      className="tab-close"
      aria-label={'关闭'+label}
      onClick={()=>setVisitedTabs(old=>
       old.filter(v=>v!==key)
      )}
     >×</button>}
   </span>;
  })}
 </div>
 <Content className="content">{active==='dashboard'?<Dashboard token={session.token} permissions={session.me.permissions} onNavigate={navigate} onExpired={clear}/>:livePages[active]&&session.me.permissions?.includes(pagePermission(active))?active==='products-1'&&record?.mode==='drafts'?<ProductDraftList token={token} onExpired={clear} onBack={backRecord} onOpen={id=>openEditor('draft',id,record.page,record.size)}/>:active==='products-1'&&record?.mode?<ProductEditor key={record.mode+':'+(record.id||'')} route={record} token={token} onExpired={clear} onBack={backRecord} onSaved={saved} onDirty={onDirty} onBusy={onBusy} savedNotice={savedNotice}/>:record?.id&&active==='products-1'?<ProductDetailPage key={record.id} id={record.id} token={session.token} onExpired={clear} onBack={backRecord} draftEnabled={draftEnabled} onEdit={()=>openEditor('edit',record.id,record.page,record.size)}/>:record?.id&&active==='orders-1'?<OrderDetailPage key={record.id} id={record.id} token={session.token} onExpired={clear} onBack={backRecord} onShip={shipOrder}/>:active==='orders-2'?<RefundWorkspace token={session.token} onExpired={clear}/>:active==='orders-3'?<ShipmentWorkspace token={session.token} onExpired={clear}/>:active==='shop-1'?<ShopProfile
     token={session.token}
     onExpired={clear}
     onStores={()=>navigate('shop-2')}
    />:active==='shop-3'?<ChatWorkspace token={session.token} onExpired={clear}/>:active==='contribution-1'?<ContributionWorkspace token={session.token} onExpired={clear} portal="merchant"/>:active==='vouchers-1'?<VoucherWorkspace token={session.token} onExpired={clear} portal="merchant"/>:active==='finance-2'?<ReconciliationWorkspace token={session.token} onExpired={clear} portal="merchant"/>:active==='reward-1'?<ConcessionWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='video-2'?<VideoStatistics token={session.token} onExpired={clear}/>:(active==='video-3'||active==='video-5')?
    <VideoWorkspace
      token={session.token}
      onExpired={clear}
      onDirty={onDirty}
      onBusy={onBusy}
      onRoute={setRoute}
    />:active==='products-1'?<ProductList token={session.token} onExpired={clear} initialPage={record?.page} initialSize={record?.size} draftEnabled={draftEnabled} onOpenProduct={openProduct} onOpenEditor={openEditor}/>:<LiveList key={active} page={active} token={session.token} onExpired={clear} initialPage={record?.page} initialSize={record?.size} onOpenProduct={openProduct} onOpenOrder={openOrder} draftEnabled={draftEnabled} onOpenEditor={openEditor}/>:<><div className="head"><h1>{name}</h1></div><div className="placeholder"><Empty description={livePages[active]
      ?'当前账号没有访问权限'
      :'该功能暂未开放'}/></div></>}</Content></Layout></Layout></ConfigProvider>}
createRoot(document.getElementById('root')).render(<App/>);
