// Merchant-facing draft checks. Storage still uses exact two-decimal money strings.
export const moneyExact=/^(0|[1-9][0-9]{0,11})\.[0-9]{2}$/;
export const specCode=/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
const fold=s=>s.replace(/[A-Z]/g,c=>c.toLowerCase());

export function normalizeMoney(raw){
 if(raw==null)return '';
 const s=String(raw).trim();
 if(!s)return '';
 if(moneyExact.test(s))return s;
 if(/^(0|[1-9][0-9]{0,11})$/.test(s))return s+'.00';
 if(/^(0|[1-9][0-9]{0,11})\.[0-9]$/.test(s))return s+'0';
 return s;
}

function nextCode(used){
 let candidate;
 do {
  const bytes=globalThis.crypto.getRandomValues(new Uint8Array(16));
  candidate='SKU'+Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('').toUpperCase();
 } while(used.has(fold(candidate)));
 used.add(fold(candidate));
 return candidate;
}

export function fillMissingCodes(skus){
 const used=new Set();
 for(const sku of skus){
  const code=String(sku.sku_code||'').trim();
  if(code)used.add(fold(code));
 }
 return skus.map((sku,i)=>{
  const code=String(sku.sku_code||'').trim();
  if(code)return {...sku,sku_code:code};
  return {...sku,sku_code:nextCode(used)};
 });
}

export function prepareDraftForm(form){
 const text=v=>typeof v==='string'?v.trim():'';
 return {
  ...form,
  name:text(form.name),
  subtitle:text(form.subtitle),
  summary:text(form.summary),
  unit_name:text(form.unit_name),
  skus:fillMissingCodes(form.skus||[]).map(sku=>({
   ...sku,
   spec_label:text(sku.spec_label),
   price:normalizeMoney(sku.price),
   list_price:sku.list_price?normalizeMoney(sku.list_price):''
  }))
 };
}

export function collectDraftIssues(form,all,tenant){
 const issues=[];
 const add=(id,text)=>issues.push({id,text});
 const selected=(items,v)=>Array.isArray(items)&&items.some(x=>x.value===v);
 if(!selected(all?.merchant,form.merchant_public_id))add('catalog-merchant','请确认所属商家');
 if(!selected(all?.platform_category,form.platform_category_id))add('catalog-platform','请选择商品分类');
 if(form.brand_id&&!selected(tenant?.brand,form.brand_id))add('catalog-brand','请选择当前可用的品牌，或不选品牌');
 if(!form.name)add('catalog-name','请填写商品名称');
 else if(Array.from(form.name).length>200||/[\p{C}<>]/u.test(form.name))add('catalog-name','商品名称含有不能使用的字符');
 if(!Array.isArray(form.skus)||form.skus.length<1)add('spec-code-0','请至少保留一个规格');
 const seen=new Set();
 (form.skus||[]).forEach((sku,i)=>{
  const n=i+1;
  const code=String(sku.sku_code||'');
  if(!code)add('spec-code-'+i,'请填写规格'+n+'的货号，或留空由系统生成');
  else if(!specCode.test(code))add('spec-code-'+i,'规格'+n+'的货号只能用字母、数字、点、下划线和短横线，例如 HH001');
  else if(seen.has(fold(code)))add('spec-code-'+i,'规格'+n+'的货号与其他规格重复');
  else seen.add(fold(code));
  if(!sku.price)add('spec-price-'+i,'请填写规格'+n+'的售价，例如 12');
  else if(!moneyExact.test(sku.price))add('spec-price-'+i,'规格'+n+'的售价请直接填数字，例如 12 或 12.5，最多到分');
  if(sku.list_price&&!moneyExact.test(sku.list_price))add('spec-list-'+i,'规格'+n+'的划线价请直接填数字，例如 12 或 12.5，最多到分');
 });
 return issues;
}

export function issueSummary(issues){
 if(!issues.length)return '';
 return '还不能保存，请先处理下面 '+issues.length+' 项：';
}
