export function buildCategoryTree(items){
 const nodes=new Map();
 for(const row of items||[])nodes.set(String(row.id),{...row,id:String(row.id),parent_id:row.parent_id==null||row.parent_id===''?null:String(row.parent_id),children:[]});
 const roots=[];
 for(const node of nodes.values()){
  if(node.parent_id&&nodes.has(node.parent_id))nodes.get(node.parent_id).children.push(node);
  else roots.push(node);
 }
 const sortNodes=list=>{
  list.sort((a,b)=>(Number(a.sort_order||0)-Number(b.sort_order||0))||String(a.id).localeCompare(String(b.id),undefined,{numeric:true}));
  for(const node of list){
   if(node.children.length)sortNodes(node.children);
   else delete node.children;
  }
  return list;
 };
 return sortNodes(roots);
}

export function filterCategoryTree(nodes,keyword){
 const q=String(keyword||'').trim();
 if(!q)return nodes||[];
 const walk=list=>(list||[]).flatMap(node=>{
  const children=node.children?walk(node.children):[];
  if(String(node.name||'').includes(q)||children.length){
   const next={...node};
   if(children.length)next.children=children;else delete next.children;
   return [next];
  }
  return [];
 });
 return walk(nodes);
}

export function collectExpandableIds(nodes){
 const ids=[];
 const walk=list=>{for(const node of list||[]){if(node.children?.length){ids.push(node.id);walk(node.children);}}};
 walk(nodes);
 return ids;
}

export function platformStatusLabel(status){
 if(status==='draft')return '草稿';
 if(status==='published'||status==='active')return '已启用';
 return status||'—';
}

export function shopVisibilityLabel(visibility){
 if(visibility==='1'||visibility===1)return '显示';
 if(visibility==='0'||visibility===0)return '隐藏';
 return '—';
}
