import {businessDialog} from './business-dialog.mjs';
import '../../shared-admin-ui/dialog-standard.css';
import {BrandWorkspace} from './brand-workspace.jsx';
import React, {useState,useCallback,useEffect,useRef} from 'react';
import {createRoot} from 'react-dom/client';
import {Layout, Menu, Card, Row, Col, Space, Tag, Segmented, Table, Empty, ConfigProvider, Button, Avatar, Breadcrumb, Badge} from 'antd';
import {DashboardOutlined, TeamOutlined, ShopOutlined, AppstoreOutlined, ShoppingCartOutlined, WalletOutlined, SafetyOutlined, SettingOutlined, MenuFoldOutlined, MenuUnfoldOutlined, BellOutlined, UserOutlined, BarChartOutlined, GiftOutlined, FileTextOutlined, VideoCameraOutlined, NotificationOutlined, ApartmentOutlined} from '@ant-design/icons';

import {
  HomeOutlined,
  ContactsOutlined,
  CrownOutlined,
  CustomerServiceOutlined,
  IdcardOutlined,
  UsergroupAddOutlined,
  ClusterOutlined,
  InboxOutlined,
  OrderedListOutlined,
  AccountBookOutlined,
  TagsOutlined,
  CheckSquareOutlined,
  FundOutlined,
  PlayCircleOutlined,
  SwapOutlined,
  AuditOutlined,
  ProfileOutlined,
  SolutionOutlined,
  BankOutlined,
  BarcodeOutlined,
  CarOutlined,
  CreditCardOutlined,
  HistoryOutlined,
  MessageOutlined,
  PictureOutlined,
  LockOutlined,
  SafetyCertificateOutlined,
  UnorderedListOutlined,
  FileProtectOutlined,
  ScheduleOutlined
} from '@ant-design/icons';

import {Dropdown} from 'antd';
import {
    ReloadOutlined,
    FullscreenOutlined,
    FullscreenExitOutlined,
    CloseOutlined,
    MoreOutlined
} from '@ant-design/icons';
import {menus} from './menu.mjs';
import './style.css';
import '../../shared-admin-ui/admin-ui-v1.css';
import '../../shared-admin-ui/admin-layout-v2.css';
import './admin-v3.css';
import {api,livePages,pagePermission} from './api.mjs';
import {Login,LiveList} from './session.jsx';
import {SessionRestoreScreen,usePersistedSession} from './session-restore.jsx';
import {Dashboard} from './dashboard.jsx';
import {parseProductRoute,productRoute,productEditorRoute} from './product-route.mjs';
import {ProductDetailPage} from './product-detail-page.jsx';
import {ProductList} from './product-list.jsx';
import {parseUserRoute,userRoute} from './user-route.mjs';
import {UserList,UserDetail} from './user-pages.jsx';
import {MembershipTiers,AccountWorkspace} from './user-account-workspaces.jsx';
import {ProductEditor,ProductDraftList} from './product-editor.jsx';
import {RefundWorkspace} from './refund-workspace.jsx';
import {ShipmentWorkspace} from './shipment-workspace.jsx';
import {OrderWorkspace} from './order-workspace.jsx';
import {ContributionWorkspace} from './contribution-workspace.jsx';
import {VoucherWorkspace} from './voucher-workspace.jsx';
import {ReconciliationWorkspace} from './reconciliation-workspace.jsx';
import {OnboardingWorkspace} from './onboarding-workspace.jsx';
import {CatalogReviewWorkspace} from './catalog-review-workspace.jsx';
import {ProviderWorkspace} from './provider-workspace.jsx';
import {DailySigninWorkspace} from './daily-signin-workspace.jsx';
import {RulesWorkspace,RewardVideoEditor} from './rules-workspace.jsx';
import {GiftZoneWorkspace} from './gift-zone-workspace.jsx';
import {PaymentChannelWorkspace} from './payment-channel-workspace.jsx';
import {SmsConfigWorkspace} from './sms-config-workspace.jsx';
import {SettlementWorkspace} from './settlement-workspace.jsx';
import {LocalLifeWorkspace} from './local-life-workspace.jsx'; import {FoodWorkspace} from './food-workspace.jsx'; import {SupportInquiryWorkspace} from './support-inquiry-workspace.jsx';
import {LegalDocsWorkspace} from './legal-docs-workspace.jsx';
import {parseLegalRoute} from './legal-docs-route.mjs';
import {HomeBannersWorkspace} from './home-banners-workspace.jsx';
import {parseHomeBannerRoute,homeBannerRoute} from './home-banners-route.mjs';
import {CategoryWorkspace} from './category-workspace.jsx';
const categoryHash=hash=>String(hash||'').split('?')[0]==='#/categories';
const brandHash=hash=>String(hash||'').split('?')[0]==='#/brands';
import {parseRulesRoute,rulesRoute} from './rules-route.mjs';
import {parseGiftsRoute,giftsRoute,giftPageKey,giftMenuRoute} from './gifts-route.mjs';
import {parseVideoRoute,videoRoute} from './video-route.mjs';
import {VideoRecommendationWorkspace} from './video-recommendation-workspace.jsx';
import {VideoCategoryWorkspace} from './video-category-workspace.jsx';
import {VideoWorkspace} from './video-workspace.jsx';
import {parseProductReviewRoute,productReviewRoute} from './product-review-route.mjs';
import {unfinishedCatalogReviews} from './dashboard-model.mjs';
import {ProductReviewWorkspace} from './product-review-workspace.jsx';
const {Sider, Header, Content}=Layout;
const title="平台管理后台";

const icons={
  dashboard:HomeOutlined,
  users:UserOutlined,
  merchants:ShopOutlined,
  providers:TeamOutlined,
  grid:ClusterOutlined,
  products:InboxOutlined,
  orders:OrderedListOutlined,
  contribution:FundOutlined,
  vouchers:TagsOutlined,
  tasks:CheckSquareOutlined,
  ads:NotificationOutlined,
  traffic:BarChartOutlined,
  video:PlayCircleOutlined,
  otc:SwapOutlined,
  finance:WalletOutlined,
  risk:SafetyCertificateOutlined,
  settings:SettingOutlined
};

const secondaryIcons={
  'users-1':ContactsOutlined,
  'users-2':CrownOutlined,
  'users-3':WalletOutlined,
  'users-4':CustomerServiceOutlined,

  'merchants-1':AuditOutlined,
  'merchants-2':ShopOutlined,
  'merchants-3':HomeOutlined,

  'providers-1':TeamOutlined,
  'providers-2':CrownOutlined,
  'providers-3':AuditOutlined,

  'grid-1':ClusterOutlined,
  'grid-2':UsergroupAddOutlined,
  'grid-3':HomeOutlined,
  'grid-4':ShopOutlined,

  'products-1':InboxOutlined,
  'products-2':AppstoreOutlined,
  'products-3':OrderedListOutlined,
  'products-4':IdcardOutlined,
  'products-5':BarcodeOutlined,
  'products-6':SwapOutlined,
  'products-7':HistoryOutlined,
  'products-8':UnorderedListOutlined,
  'products-9':MessageOutlined,
  'products-10':AuditOutlined,
  'products-brand':TagsOutlined,

  'orders-1':OrderedListOutlined,
  'orders-2':SwapOutlined,
  'orders-3':CarOutlined,
  'orders-4':CreditCardOutlined,

  'contribution-1':WalletOutlined,
  'contribution-2':AccountBookOutlined,
  'contribution-3':SettingOutlined,
  gifts:GiftOutlined,

  'vouchers-1':WalletOutlined,
  'vouchers-2':ScheduleOutlined,
  'vouchers-3':HistoryOutlined,

  'tasks-1':CheckSquareOutlined,
  'tasks-2':AuditOutlined,
  'tasks-3':CheckSquareOutlined,

  'ads-1':PictureOutlined,
  'ads-2':AuditOutlined,
  'ads-3':PlayCircleOutlined,
  'ads-4':PictureOutlined,

  'traffic-1':FundOutlined,
  'traffic-2':BarChartOutlined,

  'video-1':AuditOutlined,
  'video-2':IdcardOutlined,
  'video-3':PlayCircleOutlined,
  'video-4':HistoryOutlined,
  'video-5':InboxOutlined,
  'video-6':InboxOutlined,
  'video-8':PlayCircleOutlined,
  'video-7':PlayCircleOutlined,

  'otc-1':SafetyCertificateOutlined,
  'otc-2':FileProtectOutlined,

  'finance-1':BankOutlined,
  'finance-2':AccountBookOutlined,

  'risk-1':SafetyCertificateOutlined,
  'risk-2':AuditOutlined,
  'risk-3':HistoryOutlined,

  'settings-1':IdcardOutlined,
  'settings-2':LockOutlined,
  'settings-3':HistoryOutlined,
  'settings-4':FileProtectOutlined,
  'settings-5':MessageOutlined
};

const menuLabel=(m,badge=0)=><span data-testid={'nav-'+m.key}>{m.label}{badge>0?<Badge count={badge} size="small" overflowCount={99} style={{marginInlineStart:8}}/>:null}</span>;
const menuItems=(pendingReviews=0,pendingCatalog=0)=>menus.map((m,i)=>({key:m.key,label:menuLabel(m),icon:React.createElement(icons[m.key]||AppstoreOutlined,{'aria-hidden':true}),...(m.children.length?{children:m.children.map(c=>({...c,label:menuLabel(c,c.key==='products-9'?pendingReviews:c.key==='products-10'?pendingCatalog:0)}))}: {})}));
const catalogReviewHash=hash=>String(hash).startsWith('#/catalog-reviews');
function App(){const[product,setProduct]=useState(()=>parseProductRoute(location.hash));const[user,setUser]=useState(()=>parseUserRoute(location.hash));const[video,setVideo]=useState(()=>parseVideoRoute(location.hash));const[userFilters,setUserFilters]=useState({keyword:'',status:''});const[productFilters,setProductFilters]=useState({});const[active,setActive]=useState(()=>parseHomeBannerRoute(location.hash)?'ads-4':parseProductReviewRoute(location.hash)?'products-9':catalogReviewHash(location.hash)?'products-10':parseProductRoute(location.hash)?'products-1':parseUserRoute(location.hash)?'users-1':parseVideoRoute(location.hash)?'video-1':parseLegalRoute(location.hash)?'settings-4':giftPageKey(location.hash)?giftPageKey(location.hash):parseRulesRoute(location.hash)?'contribution-3':brandHash(location.hash)?'products-brand':categoryHash(location.hash)?'products-8':'dashboard');
const userListRoute=useRef(userRoute());
const productListRoute=useRef(productRoute());
const workspaceScroll=useRef(new Map());
const contentRef=useRef(null);
const restoringScroll=useRef(false);
const dirty=useRef(false),currentHash=useRef(location.hash);
const [savedNotice,setSavedNotice]=useState('');
const dirtyKind=useRef('product');

useEffect(()=>{
    if(active==='users-1'&&user&&!user.id){
        userListRoute.current=userRoute(
            null,user.page,user.size
        );
    }
    if(active==='products-1'&&product
       &&!product.id&&!product.mode){
        productListRoute.current=productRoute(
            null,product.page,product.size
        );
    }
},[active,user,product]);

function rememberWorkspaceScroll(event){
    if(restoringScroll.current)return;
    const el=event.currentTarget;
    workspaceScroll.current.set(active,{
        top:el.scrollTop,
        left:el.scrollLeft
    });
}

function cancelScrollRestore(){
    restoringScroll.current=false;
}

React.useLayoutEffect(()=>{
    const el=contentRef.current;
    if(!el)return;

    const saved=workspaceScroll.current.get(active)
        ||{top:0,left:0};

    restoringScroll.current=true;

    let observer;
    let timer;
    let frame;

    function finish(){
        restoringScroll.current=false;
        observer?.disconnect();
        clearTimeout(timer);
    }

    function restore(){
        if(!restoringScroll.current){
            finish();
            return;
        }

        el.scrollTop=saved.top;
        el.scrollLeft=saved.left;

        if(
            Math.abs(el.scrollTop-saved.top)<2
            &&Math.abs(el.scrollLeft-saved.left)<2
        ){
            finish();
        }
    }

    observer=new MutationObserver(restore);
    observer.observe(el,{
        childList:true,
        subtree:true
    });

    timer=setTimeout(finish,1800);
    frame=requestAnimationFrame(restore);

    return()=>{
        cancelAnimationFrame(frame);
        finish();
    };
},[active]);

const [workspaceRevision,setWorkspaceRevision]=useState(0);
const [isFullscreen,setIsFullscreen]=useState(
    ()=>Boolean(document.fullscreenElement)
);
const [workspaceNotice,setWorkspaceNotice]=useState('');

useEffect(()=>{
    const update=()=>setIsFullscreen(
        Boolean(document.fullscreenElement)
    );
    document.addEventListener('fullscreenchange',update);
    return()=>document.removeEventListener(
        'fullscreenchange',update
    );
},[]);

useEffect(()=>{
    if(!workspaceNotice)return;
    const timer=setTimeout(
        ()=>setWorkspaceNotice(''),3500
    );
    return()=>clearTimeout(timer);
},[workspaceNotice]);

async function toggleFullscreen(){
    try{
        if(document.fullscreenElement){
            await document.exitFullscreen();
        }else{
            await document.documentElement.requestFullscreen();
        }
    }catch{
        setWorkspaceNotice('当前浏览器不支持此全屏操作');
    }
}

useEffect(()=>{
    const frame=requestAnimationFrame(()=>{
        document.querySelector(
            '.workspace-tabs .v3-tab-active'
        )?.scrollIntoView({
            block:'nearest',
            inline:'nearest',
            behavior:'auto'
        });
    });
    return()=>cancelAnimationFrame(frame);
},[active]);

const onDirty=useCallback(v=>{dirty.current=v;if(v){dirtyKind.current=parseHomeBannerRoute(location.hash)?'home-banner':parseProductReviewRoute(location.hash)?'product-review':parseVideoRoute(location.hash)?'video':parseLegalRoute(location.hash)?'legal':brandHash(location.hash)?'brand':categoryHash(location.hash)?'category':'product';setSavedNotice('');}},[]);
const onSupportDirty=useCallback(v=>{
    dirty.current=v;
    if(v)dirtyKind.current='support';
},[]);
const routeConfirmPending=useRef(false);
const mayLeave=useCallback(async ()=>{
if(routeConfirmPending.current)return false;
routeConfirmPending.current=true;
try{
if(dirty.current&&!(await businessDialog.leave(dirtyKind.current==='video'||dirtyKind.current==='product-review'?'有未提交的审核原因，确定离开？':dirtyKind.current==='legal'?'有未保存的协议内容，确定离开？':dirtyKind.current==='home-banner'?'有未保存的轮播内容，确定离开？':dirtyKind.current==='category'?'有未保存的分类名称，确定离开？':dirtyKind.current==='support'?'有未提交的客服回复，确定离开？':'有未保存的商品资料，确定离开？')))return false;dirty.current=false;setSavedNotice('');return true;
}finally{
 routeConfirmPending.current=false;
}
},[]);
const setRoute=useCallback((next,replace=false)=>{history[replace?'replaceState':'pushState'](null,'',next);currentHash.current=location.hash;setProduct(parseProductRoute(location.hash));setUser(parseUserRoute(location.hash));setVideo(parseVideoRoute(location.hash));setActive(parseUserRoute(location.hash)?'users-1':parseVideoRoute(location.hash)?'video-1':'products-1');},[]);
const onGiftRouteChange=useCallback(()=>{
 currentHash.current=location.hash;
 const key=giftPageKey(location.hash);
 if(key)setActive(key);
},[]);
const syncRoute=useCallback(async ()=>{if(location.hash===currentHash.current)return;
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
currentHash.current=location.hash;const next=parseProductRoute(location.hash),u=parseUserRoute(location.hash),v=parseVideoRoute(location.hash),pr=parseProductReviewRoute(location.hash),legal=parseLegalRoute(location.hash),category=categoryHash(location.hash),banner=parseHomeBannerRoute(location.hash);setProduct(next);setUser(u);setVideo(v);setActive(banner?'ads-4':pr?'products-9':catalogReviewHash(location.hash)?'products-10':next?'products-1':u?'users-1':v?'video-1':legal?'settings-4':giftPageKey(location.hash)?giftPageKey(location.hash):parseRulesRoute(location.hash)?'contribution-3':brandHash(location.hash)?'products-brand':category?'products-8':'dashboard');if(parseGiftsRoute(location.hash))window.dispatchEvent(new Event('ve-gift-route'));},[mayLeave]);
useEffect(()=>{const unload=e=>{if(dirty.current){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',unload);window.addEventListener('hashchange',syncRoute);window.addEventListener('popstate',syncRoute);return()=>{window.removeEventListener('beforeunload',unload);window.removeEventListener('hashchange',syncRoute);window.removeEventListener('popstate',syncRoute);};},[syncRoute]);
const navigate=useCallback(async key=>{if(!(await mayLeave()))return false;if(key==='products-1'){setRoute(productListRoute.current);}else if(key==='users-1'){setRoute(userListRoute.current);}else if(key==='video-1'){setRoute(videoRoute());}else if(key==='products-9'){history.pushState(null,'',productReviewRoute());currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive('products-9');}else if(key==='products-10'){history.pushState(null,'','#/catalog-reviews');currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive('products-10');}else if(key==='products-brand'){
history.pushState(null,'','#/brands');
currentHash.current=location.hash;
setProduct(null);
setUser(null);
setVideo(null);
setActive('products-brand');
}else if(key==='products-8'){history.pushState(null,'','#/categories');currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive('products-8');}else if(key==='ads-4'){history.pushState(null,'',homeBannerRoute());currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive('ads-4');}else if(key==='contribution-3'){history.pushState(null,'',rulesRoute());currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive('contribution-3');}else if(['gifts','member-gift','identity-review','gift-settlement'].includes(key)){history.pushState(null,'',giftMenuRoute(key));currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive(key);}else{if(parseProductRoute(location.hash)||catalogReviewHash(location.hash)||parseUserRoute(location.hash)||parseVideoRoute(location.hash)||parseProductReviewRoute(location.hash)||parseGiftsRoute(location.hash)||parseRulesRoute(location.hash)||parseLegalRoute(location.hash)||parseHomeBannerRoute(location.hash)||categoryHash(location.hash)||brandHash(location.hash))history.replaceState(null,'',location.pathname+location.search);currentHash.current=location.hash;setProduct(null);setUser(null);setVideo(null);setActive(key);}return true;},[mayLeave,setRoute]);
const pageUser=useCallback((page,size)=>{userListRoute.current=userRoute(null,page,size);setRoute(userListRoute.current,true);},[setRoute]);
const filterUser=useCallback(filters=>{setUserFilters(filters);userListRoute.current=userRoute(null,1,parseUserRoute(location.hash)?.size||10);setRoute(userListRoute.current,true);},[setRoute]);
const openUser=useCallback(async (id,page,size)=>{if(!(await mayLeave()))return;history.replaceState(null,'',userRoute(null,page,size));setRoute(userRoute(id,page,size));},[mayLeave,setRoute]);
const backUser=useCallback(()=>{
        userListRoute.current=userRoute(
            null,user?.page,user?.size
        );
        setRoute(userListRoute.current,true);
    },[setRoute,user]);
const pageProduct=useCallback((page,size)=>{
        productListRoute.current=productRoute(null,page,size);
        setRoute(productListRoute.current,true);
    },[setRoute]);
const filterProduct=useCallback(filters=>{setProductFilters(filters);
    productListRoute.current=productRoute(
        null,1,parseProductRoute(location.hash)?.size||10
    );
    setRoute(productListRoute.current,true);},[setRoute]);
const openProduct=useCallback(async (id,page,size)=>{if(!(await mayLeave()))return;history.replaceState(null,'',productRoute(null,page,size));setRoute(productRoute(String(id),page,size));},[mayLeave,setRoute]);
const openEditor=useCallback(async (mode,id,merchant,page=1,size=10)=>{if(!(await mayLeave()))return;if(!parseProductRoute(location.hash)?.id&&!parseProductRoute(location.hash)?.mode)history.replaceState(null,'',productRoute(null,page,size));setRoute(productEditorRoute(mode,id,merchant,page,size));},[mayLeave,setRoute]);
const backProduct=useCallback(async ()=>{if(!(await mayLeave()))return;productListRoute.current=productRoute(
        null,product?.page,product?.size
    );
    setRoute(productListRoute.current,true);
    },[product,mayLeave,setRoute]);
const saved=useCallback((id,merchant,revision)=>{dirty.current=false;setSavedNotice('草稿保存成功 · 版本 '+revision+'，未发布商品');setRoute(productEditorRoute('draft',id,merchant,product?.page,product?.size),true);},[product,setRoute]);
const[pendingReviews,setPendingReviews]=useState(0);const[pendingCatalog,setPendingCatalog]=useState(0);const[visited,setVisited]=useState(['dashboard']);useEffect(()=>{setVisited(previous=>previous.includes(active)?previous:[...previous,active]);},[active]);const[collapsed,setCollapsed]=useState(false);const [openMenus,setOpenMenus]=useState(()=>menus.filter(m=>m.children.some(c=>c.key===active)).map(m=>m.key));useEffect(()=>{const group=menus.find(m=>m.children.some(c=>c.key===active));if(group)setOpenMenus(previous=>previous.includes(group.key)?previous:[...previous,group.key]);},[active]);const{session,enter,forget,restoring,restoreError,retryRestore}=usePersistedSession();const[logoutError,setLogoutError]=useState('');const[logoutBusy,setLogoutBusy]=useState(false);const clear=useCallback(()=>{setVisited(['dashboard']);setOpenMenus([]);setPendingReviews(0);setPendingCatalog(0);dirty.current=false;setSavedNotice('');forget();
    workspaceScroll.current.clear();
    productListRoute.current=productRoute();
    userListRoute.current=userRoute();setUserFilters({keyword:'',status:''});setProductFilters({});setActive(parseHomeBannerRoute(location.hash)?'ads-4':parseProductReviewRoute(location.hash)?'products-9':catalogReviewHash(location.hash)?'products-10':parseProductRoute(location.hash)?'products-1':parseUserRoute(location.hash)?'users-1':parseVideoRoute(location.hash)?'video-1':parseLegalRoute(location.hash)?'settings-4':giftPageKey(location.hash)?giftPageKey(location.hash):parseRulesRoute(location.hash)?'contribution-3':brandHash(location.hash)?'products-brand':categoryHash(location.hash)?'products-8':'dashboard');setLogoutError('');},[forget]);
useEffect(()=>{if(!session?.token||!session.me?.permissions?.includes(pagePermission('products-9'))){setPendingReviews(0);return;}const ctrl=new AbortController();api('admin/product-reviews?page=1&page_size=1&state=pending',{token:session.token,signal:ctrl.signal}).then(data=>{if(!ctrl.signal.aborted&&Number.isSafeInteger(data?.total)&&data.total>=0)setPendingReviews(data.total);}).catch(()=>{});return()=>ctrl.abort();},[session,active]);useEffect(()=>{if(!session?.token||!session.me?.permissions?.includes(pagePermission('products-10'))){setPendingCatalog(0);return;}const ctrl=new AbortController();(async()=>{let pending=0,page=1,total=0;do{const data=await api('admin/products/v2/review-candidates?page='+page+'&page_size=100',{token:session.token,signal:ctrl.signal});if(!Array.isArray(data?.items)||!Number.isSafeInteger(data.total)||data.total<0)return;total=data.total;pending+=unfinishedCatalogReviews(data.items);if(!data.items.length)break;page+=1;}while((page-1)*100<total&&page<=20);if(!ctrl.signal.aborted)setPendingCatalog(pending);})().catch(()=>{});return()=>ctrl.abort();},[session,active]);async function logout(){if(!(await mayLeave()))return;setLogoutBusy(true);try{await api('auth/logout',{token:session.token,body:{}});clear();}catch(e){if(e.status===401)clear();else setLogoutError('退出未确认，请重试');}finally{setLogoutBusy(false);}}if(restoring||restoreError)return <SessionRestoreScreen error={restoreError} onRetry={retryRestore}/>;if(!session)return <Login title={title} onLogin={enter}/>;const parent=menus.find(m=>m.key===active||m.children.some(c=>c.key===active));const name=parent?.children.find(c=>c.key===active)?.label||parent?.label||'仪表盘';const allowed=key=>!livePages[key]||session.me.permissions?.includes(pagePermission(key));const tabs=[...new Set([...visited,active])].filter(allowed).map(key=>({key,label:menus.flatMap(m=>[m,...m.children]).find(m=>m.key===key)?.label||key}));
async function closeWorkspaceTabs(keys){
    const removed=new Set(
        keys.filter(key=>key!=='dashboard')
    );

    if(removed.has(active)){
        const index=tabs.findIndex(t=>t.key===active);

        const left=tabs.slice(0,index).reverse()
            .find(t=>t.key!=='dashboard'&&!removed.has(t.key));

        const right=tabs.slice(index+1)
            .find(t=>t.key!=='dashboard'&&!removed.has(t.key));

        const next=left?.key||right?.key||'dashboard';

        if((await navigate(next))===false)return;
    }

    removed.forEach(key=>{
        workspaceScroll.current.delete(key);
    });

    setVisited(previous=>previous.filter(
        key=>!removed.has(key)
    ));
}

async function refreshWorkspace(key=active){
    if(key!==active){
        if((await navigate(key))===false)return;
    }else{
        if(!(await mayLeave()))return;
    }

    setWorkspaceRevision(n=>n+1);
}

function workspaceMenu(key){
    const index=tabs.findIndex(t=>t.key===key);
    const left=tabs.slice(0,index)
        .filter(t=>t.key!=='dashboard');
    const right=tabs.slice(index+1)
        .filter(t=>t.key!=='dashboard');
    const others=tabs.filter(
        t=>t.key!==key&&t.key!=='dashboard'
    );

    return {
        items:[
            {
                key:'refresh',
                label:'刷新当前页面',
                icon:<ReloadOutlined/>
            },
            {
                key:'close',
                label:'关闭当前标签',
                icon:<CloseOutlined/>,
                disabled:key==='dashboard'
            },
            {type:'divider'},
            {
                key:'left',
                label:'关闭左侧标签',
                disabled:!left.length
            },
            {
                key:'right',
                label:'关闭右侧标签',
                disabled:!right.length
            },
            {
                key:'others',
                label:'关闭其他标签',
                disabled:!others.length
            },
            {type:'divider'},
            {
                key:'all',
                label:'关闭全部标签',
                disabled:!tabs.some(t=>t.key!=='dashboard')
            }
        ],
        onClick:({key:action,domEvent})=>{
            domEvent?.stopPropagation();
            if(action==='refresh')refreshWorkspace(key);
            if(action==='close')closeWorkspaceTabs([key]);
            if(action==='left')closeWorkspaceTabs(
                left.map(t=>t.key)
            );
            if(action==='right')closeWorkspaceTabs(
                right.map(t=>t.key)
            );
            if(action==='others')closeWorkspaceTabs(
                others.map(t=>t.key)
            );
            if(action==='all')closeWorkspaceTabs(
                tabs.map(t=>t.key)
            );
        }
    };
}

return <ConfigProvider theme={{token:{colorPrimary:'#0055ff',borderRadius:4,borderRadiusLG:6,fontSize:13,controlHeight:32,controlHeightSM:24,controlHeightLG:40,colorText:'#303133',colorTextSecondary:'#606266',colorTextPlaceholder:'#737983',colorBorder:'#d5d9e0',colorSplit:'#ebeef5',colorLink:'#0055ff',motionDurationFast:'0.12s',motionDurationMid:'0.16s',motionDurationSlow:'0.22s',fontFamily:'Inter, Microsoft YaHei, system-ui, sans-serif'},components:{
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
    Menu:{darkItemBg:'#0e1e33',darkSubMenuItemBg:'#091728',darkItemColor:'#c8d5e6',darkItemHoverColor:'#ffffff',darkItemHoverBg:'#203a58',darkItemSelectedBg:'#0958d9',darkItemSelectedColor:'#ffffff',darkSubMenuItemSelectedColor:'#ffffff',itemHeight:38,itemMarginBlock:3,itemMarginInline:8,itemBorderRadius:6,subMenuItemBorderRadius:6,iconSize:16,itemPaddingInline:14}}}}><Layout hasSider className="shell admin-v3">
<aside className="v3-navigation">
  <nav className="v3-primary" aria-label="平台管理导航">
    <div className="v3-logo" title="价值电商平台"><span className="v3-brand-mark">VE</span></div>
    {menus.filter(m=>m.key==='dashboard'||(m.children.length
      ?m.children.some(c=>allowed(c.key))
      :allowed(m.key))).map(m=>{
      const selected=parent?.key===m.key;
      const Icon=icons[m.key]||AppstoreOutlined;
      const shortLabels={
        dashboard:'首页',users:'用户',
        merchants:'商家',providers:'服务商',
        grid:'网格',products:'商品',
        orders:'订单',contribution:'消费值',
        vouchers:'消费券',tasks:'任务',
        ads:'广告',traffic:'流量',
        video:'短视频',otc:'OTC',
        finance:'财务',risk:'风控',
        settings:'设置'
      };
      return <button
        type="button"
        key={m.key}
        title={m.label}
        aria-label={m.label}
        aria-current={selected?'page':undefined}
        className={'v3-primary-item'+(selected?' is-active':'')}
        onClick={async ()=>{
          if(m.key==='dashboard'){
            if(active!=='dashboard'&&(await navigate('dashboard'))===false)return;
            setCollapsed(false);
            return;
          }
          if(selected){
            setCollapsed(false);
            return;
          }
          const child=m.children.find(c=>allowed(c.key));
          if(m.children.length&&!child)return;
          if((await navigate(child?.key||m.key))===false)return;
          setCollapsed(false);
        }}>
        <Icon aria-hidden="true"/>
        <span data-testid={'nav-'+m.key}>
          {shortLabels[m.key]||m.label}
        </span>
      </button>;
    })}
  </nav>
  {!collapsed&&parent&&parent.children.length>0&&
    <aside className="v3-secondary">
      <div className="v3-secondary-title">
        价值电商
        <small>平台管理后台</small>
      </div>
      <div className="v3-group-title">{parent.label}</div>
      <Menu
        aria-label={parent.label+'子菜单'}
        mode="inline"
        theme="light"
        selectedKeys={[active]}
        items={parent.children.filter(c=>allowed(c.key))
          .map(c=>({
            key:c.key,
            icon:React.createElement(secondaryIcons[c.key]||icons[parent.key]||ProfileOutlined,{'aria-hidden':true}),
            label:menuLabel(c,
              c.key==='products-9'?pendingReviews:
              c.key==='products-10'?pendingCatalog:0)
          }))}
        onClick={async ({key})=>{
          if(key!==active)(await navigate(key));
        }}
      />
    </aside>
  }
</aside>
<Layout><Header className="topbar"><Space><Button type="text" aria-label="切换菜单" icon={collapsed?<MenuUnfoldOutlined/>:<MenuFoldOutlined/>} onClick={()=>setCollapsed(!collapsed)}/><Breadcrumb items={[{title:<Button type="link" size="small" onClick={()=>navigate('dashboard')}>首页</Button>},...(parent&&parent.key!==active?[{title:parent.label}]:[]),{title:name},...(product?.mode&&active==='products-1'?[{title:({'new':'新增商品',edit:'编辑商品',draft:'编辑商品草稿',drafts:'商品草稿列表'})[product.mode]}]:product?.id&&active==='products-1'?[{title:'商品详情'}]:user?.id&&active==='users-1'?[{title:'用户详情'}]:video?.id&&active==='video-1'?[{title:'视频审核详情'}]:parseProductReviewRoute(location.hash)?.id&&active==='products-9'?[{title:'商品评价审核详情'}]:parseGiftsRoute(location.hash)?.kind==='product'?[{title:parseGiftsRoute(location.hash).id?'编辑礼包商品':'关联礼包商品'}]:parseGiftsRoute(location.hash)?.kind==='reward'?[{title:'消费值奖励配置'}]:parseGiftsRoute(location.hash)?.kind==='member'?[{title:'会员大礼包配置'}]:parseGiftsRoute(location.hash)?.kind==='identity'?[{title:'实名审核记录'}]:[])]}/></Space><Space>
    <Button
      type="text"
      className="v3-header-tool"
      title="刷新当前页面"
      aria-label="刷新当前页面"
      icon={<ReloadOutlined/>}
      onClick={()=>refreshWorkspace()}
    />
    <Button
      type="text"
      className="v3-header-tool"
      title={isFullscreen?'退出全屏':'全屏显示'}
      aria-label={isFullscreen?'退出全屏':'全屏显示'}
      icon={isFullscreen
        ?<FullscreenExitOutlined/>
        :<FullscreenOutlined/>}
      onClick={toggleFullscreen}
    />
    <BellOutlined/><Avatar icon={<UserOutlined/>}/><span>{session.me.user}</span><Button aria-label="退出登录" onClick={logout} loading={logoutBusy}>退出登录</Button>{logoutError&&<span role="alert">{logoutError}</span>}</Space></Header>
<div className="v3-workspace-bar">
  <nav className="workspace-tabs" aria-label="已访问工作区">
    {tabs.map(tab=>
      <Dropdown
        key={tab.key}
        trigger={['contextMenu']}
        menu={workspaceMenu(tab.key)}
      >
        <span className={active===tab.key?"v3-tab-active":""}>
          <button
            type="button"
            aria-current={active===tab.key?'page':undefined}
            className={active===tab.key?'is-active':''}
            onClick={async ()=>{
                if(active!==tab.key)(await navigate(tab.key));
            }}
          >{tab.label}</button>
          {tab.key!=='dashboard'&&
            <button
              type="button"
              className="tab-close"
              aria-label={'关闭工作区 '+tab.label}
              onClick={()=>closeWorkspaceTabs([tab.key])}
            >×</button>
          }
        </span>
      </Dropdown>
    )}
  </nav>
  <div className="v3-workspace-tools">
    <Dropdown
      trigger={['click']}
      menu={workspaceMenu(active)}
    >
      <button
        type="button"
        className="v3-tool-button"
        title="标签管理"
        aria-label="标签管理"
      ><MoreOutlined/></button>
    </Dropdown>
  </div>
</div>
{workspaceNotice&&
      <div className="v3-workspace-notice" role="status">
        {workspaceNotice}
      </div>
    }
    <Content
      key={workspaceRevision}
      ref={contentRef}
      className="content"
      onScroll={rememberWorkspaceScroll}
      onWheel={cancelScrollRestore}
      onPointerDown={cancelScrollRestore}
      onTouchStart={cancelScrollRestore}
    >{active==='dashboard'?<Dashboard token={session.token} permissions={session.me.permissions} onNavigate={navigate} onExpired={clear}/>:livePages[active]&&session.me.permissions?.includes(pagePermission(active))?active==='tasks-3'?<DailySigninWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='users-2'?<MembershipTiers token={session.token} onExpired={clear}/>:active==='users-3'?<AccountWorkspace token={session.token} onExpired={clear}/>:active==='users-4'?<SupportInquiryWorkspace token={session.token} onExpired={clear} onDirty={onSupportDirty}/>:active==='users-1'&&user?.id?<UserDetail key={user.id} id={user.id} token={session.token} onExpired={clear} onBack={backUser}/>:active==='users-1'?<UserList key="users-list" route={user} filters={userFilters} onFilters={filterUser} onPage={pageUser} onOpen={openUser} token={session.token} onExpired={clear}/>:active==='products-1'&&product?.mode==='drafts'?<ProductDraftList token={session.token} onExpired={clear} onBack={backProduct} onOpen={(id,merchant)=>openEditor('draft',id,merchant,product.page,product.size)}/>:active==='products-1'&&product?.mode?<ProductEditor key={product.mode+':'+(product.id||'')+':'+(product.merchant||'')} route={product} token={session.token} onExpired={clear} onBack={backProduct} onSaved={saved} onDirty={onDirty} savedNotice={savedNotice}/>:active==='products-1'&&product?.id?<ProductDetailPage key={product.id} id={product.id} page={product.page} size={product.size} token={session.token} onExpired={clear} onBack={backProduct} onEdit={(id,merchant)=>openEditor('edit',id,merchant,product.page,product.size)}/>:active==='products-10'?<CatalogReviewWorkspace token={session.token} onExpired={clear} onBack={()=>{location.hash=productRoute();}} onOpenProduct={id=>openProduct(id,1,10)}/>:active==='products-1'?<ProductList route={product} filters={productFilters} onFilters={filterProduct} onPage={pageProduct} onOpen={openProduct} onOpenEditor={openEditor} token={session.token} onExpired={clear}/>:active==='merchants-1'?<OnboardingWorkspace token={session.token} onExpired={clear}/>:active==='providers-1'?<ProviderWorkspace token={session.token} onExpired={clear}/>:active==='orders-1'?<OrderWorkspace token={session.token} onExpired={clear}/>:active==='orders-2'?<RefundWorkspace token={session.token} onExpired={clear}/>:active==='orders-3'?<ShipmentWorkspace token={session.token} onExpired={clear}/>:active==='settings-5'?<SmsConfigWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='orders-4'?<PaymentChannelWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='contribution-1'?<ContributionWorkspace token={session.token} onExpired={clear} portal="admin"/>:active==='video-8'?<RewardVideoEditor
        token={session.token}
        onExpired={clear}
        onDirty={onDirty}
        onBack={()=>navigate('video-1')}
      />:['gifts','member-gift','identity-review','gift-settlement'].includes(active)?<GiftZoneWorkspace key={active} mayLeave={mayLeave} onRouteChange={onGiftRouteChange} token={session.token} onExpired={clear} onDirty={onDirty} canEditCatalog={session.me.permissions?.includes(pagePermission('products-1'))===true}/>:active==='contribution-3'?<RulesWorkspace key={active} token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='vouchers-1'?<VoucherWorkspace token={session.token} onExpired={clear} portal="admin"/>:active==='finance-1'?<SettlementWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='finance-2'?<ReconciliationWorkspace token={session.token} onExpired={clear} portal="admin"/>:active==='grid-3'?<LocalLifeWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='grid-4'?<FoodWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='settings-4'?<LegalDocsWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='ads-4'?<HomeBannersWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='products-brand'?<BrandWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='products-8'?<CategoryWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='video-7'?<VideoRecommendationWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='video-6'?<VideoCategoryWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='video-1'?<VideoWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:active==='products-9'?<ProductReviewWorkspace token={session.token} onExpired={clear} onDirty={onDirty}/>:<LiveList key={active} page={active} token={session.token} onExpired={clear} initialPage={active==='products-1'?product?.page:undefined} initialSize={active==='products-1'?product?.size:undefined} onOpenProduct={openProduct} onOpenEditor={openEditor}/>:<><div className="head"><h1>{name}</h1><Tag color="blue">研发占位</Tag></div><div className="placeholder"><Empty description="该功能尚未实现，等待 API 与权限联调"/></div></>}</Content></Layout></Layout></ConfigProvider>}
createRoot(document.getElementById('root')).render(<App/>);
