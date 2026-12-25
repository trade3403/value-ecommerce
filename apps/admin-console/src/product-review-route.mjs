const pageNum=v=>/^[1-9][0-9]{0,4}$/.test(String(v))&&Number(v)<=10000?Number(v):1;
const pageSize=v=>[10,20,50,100].includes(Number(v))?Number(v):10;
const validId=v=>typeof v==='string'&&/^[1-9][0-9]{0,19}$/.test(v)&&(v.length<20||v<='18446744073709551615');
const reviewState=v=>['pending','approved','rejected','all'].includes(String(v||''))?String(v):'pending';
export function parseProductReviewRoute(hash){
 const [path,query='']=String(hash).split('?');
 if(path!=='#/product-reviews'&&!path.startsWith('#/product-reviews/'))return null;
 const params=new URLSearchParams(query),page=pageNum(params.get('page')),size=pageSize(params.get('size')),state=reviewState(params.get('state'));
 if(path==='#/product-reviews')return {id:null,page,size,state};
 const id=path.slice('#/product-reviews/'.length);
 return {id:validId(id)?id:null,page,size,state,invalid:!validId(id)};
}
export function productReviewRoute(id=null,page=1,size=10,state='pending'){
 if(id!==null&&!validId(id))throw Error('INVALID_REVIEW_ID');
 const q=new URLSearchParams({page:String(pageNum(page)),size:String(pageSize(size)),state:reviewState(state)});
 return '#/product-reviews'+(id===null?'':'/'+id)+'?'+q.toString();
}
