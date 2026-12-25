export function buildCategoryOptions(items){
 const roots=[];
 const paths=new Map();

 for(const item of items||[]){
  if(!item||item.value==null||item.value==='')continue;

  const id=String(item.value);
  const names=String(item.label||id)
   .split(/\s*\/\s*/).filter(Boolean);

  if(!names.length)continue;

  let nodes=roots;
  const path=[];

  for(let i=0;i<names.length;i++){
   const leaf=i===names.length-1;
   const label=names[i];
   const value=leaf
    ?'leaf:'+id
    :'group:'+JSON.stringify(names.slice(0,i+1));

   let node=nodes.find(n=>n.value===value);

   if(!node){
    node={label,value};
    if(!leaf)node.children=[];
    else if(item.disabled)node.disabled=true;
    nodes.push(node);
   }

   path.push(value);

   if(leaf)paths.set(id,path);
   else nodes=node.children;
  }
 }

 return {options:roots,paths};
}

export function selectedCategory(path,items){
 if(!Array.isArray(path)||!path.length)return '';

 const last=path[path.length-1];

 if(typeof last!=='string'||!last.startsWith('leaf:'))
  return '';

 const id=last.slice(5);
 const item=(items||[]).find(
  x=>String(x.value)===id&&!x.disabled
 );

 if(!item)return '';

 const expected=buildCategoryOptions(items).paths.get(id);

 return JSON.stringify(expected)===JSON.stringify(path)
  ?id:'';
}
