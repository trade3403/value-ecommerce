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

