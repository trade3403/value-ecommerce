const pageNum=v=>/^[1-9][0-9]{0,4}$/.test(String(v))&&Number(v)<=10000?Number(v):1;
const pageSize=v=>[10,20,50,100].includes(Number(v))?Number(v):10;
const validId=v=>typeof v==='string'&&/^[1-9][0-9]{0,19}$/.test(v)&&(v.length<20||v<='18446744073709551615');
export function parseVideoRoute(hash){
 const [path,query='']=String(hash).split('?');
 if(path!=='#/videos'&&!path.startsWith('#/videos/'))return null;
 const params=new URLSearchParams(query),page=pageNum(params.get('page')),size=pageSize(params.get('size'));
 const filters={};
 const status=params.get('status');
 const keyword=params.get('keyword');

 if(['draft','pending_review','approved','published',
     'rejected','unpublished'].includes(status)){
   filters.status=status;
 }

 if(keyword&&[...keyword].length<=160){
   filters.keyword=keyword;
 }

 if(params.get('view')==='reviews'){
   filters.view='reviews';
 }

 if(path==='#/videos'){
   return {id:null,page,size,...filters};
 }
 if(path==='#/videos/new')return {id:null,page,size,create:true,...filters};
 const id=path.slice('#/videos/'.length);
 return {id:validId(id)?id:null,page,size,invalid:!validId(id),...filters};
}
export function videoRoute(id=null,page=1,size=10){
 if(id!==null&&!validId(id))throw Error('INVALID_VIDEO_ID');
 const q=new URLSearchParams({page:String(pageNum(page)),size:String(pageSize(size))});
 return '#/videos'+(id===null?'':'/'+id)+'?'+q.toString();
}
