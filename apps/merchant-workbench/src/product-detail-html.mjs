const KEY=/^catalog-images\/[0-9a-f]{32}\.(jpg|png)$/;
const escapeText=value=>String(value).replace(/[&<>"]/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[ch]));
const decode=value=>String(value).replace(/&quot;/g,'"').replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&amp;/g,'&');

export function detailHtmlFromRows(rows){
 if(!Array.isArray(rows))return '';
 return rows.filter(row=>KEY.test(row?.object_key||'')).map(row=>{
  const alt=typeof row.alt_text==='string'?row.alt_text:'';
  return '<p><img data-object-key="'+row.object_key+'" alt="'+escapeText(alt)+'"></p>';
 }).join('');
}

export function detailRowsFromHtml(html){
 if(html==null||html==='')return [];
 if(typeof html!=='string'||html.length>20000)throw Error('商品详情过长');
 const rows=[],seen=new Set();
 for(const tag of html.match(/<img\b[^>]*>/gi)||[]){
  const key=(tag.match(/\bdata-object-key="(catalog-images\/[0-9a-f]{32}\.(?:jpg|png))"/)||[])[1];
  if(!key||seen.has(key))continue;
  seen.add(key);
  const alt=decode((tag.match(/\balt="([^"]*)"/)||[])[1]||'').trim();
  if(alt.length>255||/[\p{C}<>]/u.test(alt))throw Error('图片替代文字格式无效');
  rows.push({object_key:key,alt_text:alt||null});
  if(rows.length>50)throw Error('详情图片最多 50 张');
 }
 return rows;
}

function styleOf(el){
 const out=[];
 const align=(el.style?.textAlign||'').toLowerCase();
 if(align==='left'||align==='center'||align==='right')out.push('text-align:'+align);
 const color=(el.style?.color||'').trim().toLowerCase();
 if(/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/.test(color))out.push('color:'+color);
 const rgb=color.match(/^rgb\(\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*\)$/);
 if(rgb&&[rgb[1],rgb[2],rgb[3]].every(n=>Number(n)<=255))out.push('color:#'+[rgb[1],rgb[2],rgb[3]].map(n=>Number(n).toString(16).padStart(2,'0')).join(''));
 return out.join(';');
}

function serializeNode(node){
 if(node.nodeType===3)return escapeText(node.nodeValue||'');
 if(node.nodeType!==1)return '';
 let tag=node.tagName.toLowerCase();
 if(tag==='b')tag='strong';
 if(tag==='i')tag='em';
 if(tag==='div')tag='p';
 if(tag==='font')tag='span';
 if(['script','style','iframe','object','embed'].includes(tag))return '';
 if(tag==='br')return '<br>';
 if(tag==='img'){
  const key=node.getAttribute('data-object-key')||'';
  if(!KEY.test(key))return '';
  return '<img data-object-key="'+key+'" alt="'+escapeText(node.getAttribute('alt')||'')+'">';
 }
 const inner=[...node.childNodes].map(serializeNode).join('');
 if(!['p','h2','h3','strong','em','u','span','ul','ol','li'].includes(tag))return inner;
 const style=styleOf(node);
 return '<'+tag+(style?' style="'+style+'"':'')+'>'+inner+'</'+tag+'>';
}

export function serializeDetailRoot(root){
 return [...root.childNodes].map(serializeNode).join('');
}
