import {parseProductRoute,productEditorRoute} from './product-route.mjs';
const pageNum=v=>{const n=Number(v);return Number.isSafeInteger(n)&&n>=1&&n<=10000?n:1;};
const pageSize=v=>{const n=Number(v);return [10,20,50,100].includes(n)?n:10;};
export function parseGiftsRoute(hash){
 const raw=String(hash||'');
 if(raw!=='#/gifts'&&!raw.startsWith('#/gifts/')&&!raw.startsWith('#/gifts?'))return null;
 const [path,query='']=raw.split('?');
 const q=new URLSearchParams(query);
 const page=pageNum(q.get('page')||1),size=pageSize(q.get('page_size')||10);
 if(path.startsWith('#/gifts/catalog/')){
  const product=parseProductRoute(
   raw.replace('#/gifts/catalog/','#/products/')
  );
  const giftId=q.get('gift');
  if(!product||product.invalid||
     !['new','edit','draft'].includes(product.mode)||
     (giftId!==null&&!/^[1-9][0-9]{0,19}$/.test(giftId))){
   return {kind:'invalid',page,size};
  }
  return {
   kind:'catalog',product,giftId,
   page:product.page,size:product.size
  };
 }
 if(path==='#/gifts')return {kind:'home',page,size};
 if(path==='#/gifts/new')return {kind:'product',id:null,page,size};
 if(path==='#/gifts/reward')return {kind:'reward',page,size};
 if(path==='#/gifts/member')return {kind:'member',page,size};
 if(path==='#/gifts/identity')return {kind:'identity',page,size};
 const gift=path.match(/^#\/gifts\/([1-9][0-9]{0,19})$/);
 if(gift)return {kind:'product',id:gift[1],page,size};
 return {kind:'invalid',page,size};
}
export function giftsRoute(kind='home',id=null,page=1,size=10){
 const q='?page='+pageNum(page)+'&page_size='+pageSize(size);
 if(kind==='product'&&id==null)return '#/gifts/new'+q;
 if(kind==='product'&&id)return '#/gifts/'+id+q;
 if(kind==='reward')return '#/gifts/reward'+q;
 if(kind==='member')return '#/gifts/member'+q;
 if(kind==='identity')return '#/gifts/identity'+q;
 if(kind==='gift'&&id==null)return '#/gifts/new'+q;
 if(kind==='gift'&&id)return '#/gifts/'+id+q;
 return '#/gifts'+q;
}


export function giftCatalogRoute(
 mode,id=null,merchant=null,
 page=1,size=10,giftId=null
){
 if(giftId!==null&&
    !/^[1-9][0-9]{0,19}$/.test(String(giftId))){
  throw Error('INVALID_GIFT_ID');
 }
 const route=productEditorRoute(
  mode,id,merchant,page,size
 ).replace('#/products/','#/gifts/catalog/');
 return route+(giftId===null?'':
  '&gift='+encodeURIComponent(giftId));
}


export function giftPageKey(hash){
 const route=parseGiftsRoute(hash);
 if(!route)return null;
 if(route.kind==='member')return 'member-gift';
 if(route.kind==='identity')return 'identity-review';
 if(route.kind==='reward')return 'gift-settlement';
 return 'gifts';
}

export function giftMenuRoute(key){
 const kind={
  'member-gift':'member',
  'identity-review':'identity',
  'gift-settlement':'reward'
 }[key]||'home';
 return giftsRoute(kind);
}
