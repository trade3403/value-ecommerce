const KEYS=new Set(['agreement','privacy']);
export function parseLegalRoute(hash){
 const raw=String(hash||'');
 if(raw!=='#/legal-docs'&&!raw.startsWith('#/legal-docs/')&&!raw.startsWith('#/legal-docs?'))return null;
 const [path]=raw.split('?');
 if(path==='#/legal-docs')return {kind:'list'};
 const edit=path.match(/^#\/legal-docs\/(agreement|privacy)$/);
 if(edit&&KEYS.has(edit[1]))return {kind:'edit',doc_key:edit[1]};
 return {kind:'invalid'};
}
export function legalDocsRoute(kind='list',docKey=null){
 if(kind==='edit'&&KEYS.has(docKey))return '#/legal-docs/'+docKey;
 return '#/legal-docs';
}
