const pageNum=v=>/^[1-9][0-9]{0,4}$/.test(String(v))&&Number(v)<=10000?Number(v):1;
const pageSize=v=>[10,20,50,100].includes(Number(v))?Number(v):10;
const validId=v=>typeof v==='string'&&/^[1-9][0-9]{0,19}$/.test(v)&&(v.length<20||v<='18446744073709551615');
export function parseHomeBannerRoute(hash){
 const raw=String(hash||'');
 if(raw!=='#/home-banners'&&!raw.startsWith('#/home-banners/')&&!raw.startsWith('#/home-banners?'))return null;
 const [path,query='']=raw.split('?');
 const params=new URLSearchParams(query),page=pageNum(params.get('page')),size=pageSize(params.get('size'));
 if(path==='#/home-banners')return {kind:'list',page,size};
 if(path==='#/home-banners/new')return {kind:'new',page,size};
 const id=path.slice('#/home-banners/'.length);
 return {kind:validId(id)?'edit':'invalid',id:validId(id)?id:null,page,size};
}
export function homeBannerRoute(kind='list',id=null,page=1,size=10){
 const q=new URLSearchParams({page:String(pageNum(page)),size:String(pageSize(size))});
 if(kind==='new')return '#/home-banners/new?'+q.toString();
 if(kind==='edit'){
  if(!validId(id))throw Error('INVALID_HOME_BANNER_ID');
  return '#/home-banners/'+id+'?'+q.toString();
 }
 return '#/home-banners?'+q.toString();
}
