const pageNum=v=>{const n=Number(v);return Number.isSafeInteger(n)&&n>=1&&n<=10000?n:1;};
const pageSize=v=>{const n=Number(v);return [10,20,50,100].includes(n)?n:10;};
export function parseRulesRoute(hash){
 const raw=String(hash||'');
 if(raw!=='#/rules'&&!raw.startsWith('#/rules/')&&!raw.startsWith('#/rules?'))return null;
 const [path,query='']=raw.split('?');
 const q=new URLSearchParams(query);
 const page=pageNum(q.get('page')||1),size=pageSize(q.get('page_size')||10);
 if(path==='#/rules')return {kind:'home',page,size};
 if(path==='#/rules/reward-video')return {kind:'reward-video',page,size};
 if(path==='#/rules/gift/new')return {kind:'gift',id:null,page,size};
 const gift=path.match(/^#\/rules\/gift\/([1-9][0-9]{0,19})$/);
 if(gift)return {kind:'gift',id:gift[1],page,size};
 const concession=path.match(/^#\/rules\/concession\/([A-Za-z0-9_-]{1,36})$/);
 if(concession)return {kind:'concession',id:concession[1],page,size};
 const task=path.match(/^#\/rules\/task\/([1-9][0-9]{0,19})$/);
 if(task)return {kind:'task',id:task[1],page,size};
 return {kind:'invalid',page,size};
}
export function rulesRoute(kind='home',id=null,page=1,size=10){
 const q='?page='+pageNum(page)+'&page_size='+pageSize(size);
 if(kind==='reward-video')return '#/rules/reward-video'+q;
 if(kind==='gift'&&id==null)return '#/rules/gift/new'+q;
 if(kind==='gift'&&id)return '#/rules/gift/'+id+q;
 if(kind==='concession'&&id)return '#/rules/concession/'+id+q;
 if(kind==='task'&&id)return '#/rules/task/'+id+q;
 return '#/rules'+q;
}
