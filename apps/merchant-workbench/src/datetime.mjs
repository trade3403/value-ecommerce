// Database UTC timestamps displayed in China Standard Time.
const formatter=new Intl.DateTimeFormat('en-GB',{
 timeZone:'Asia/Shanghai',
 year:'numeric',month:'2-digit',day:'2-digit',
 hour:'2-digit',minute:'2-digit',second:'2-digit',
 hourCycle:'h23'
});

export function formatUtcTime(value){
 if(value===null||value===undefined||value==='')return '—';
 if(typeof value!=='string')return '—';
 const raw=value.trim();
 const utc=/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?$/;
 const explicit=/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/i;
 const normalized=utc.test(raw)?raw.replace(' ','T')+'Z':explicit.test(raw)?raw:null;
 if(!normalized)return '—';
 const date=new Date(normalized);
 if(Number.isNaN(date.getTime()))return '—';
 const p=Object.fromEntries(formatter.formatToParts(date).map(x=>[x.type,x.value]));
 return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`;
}

export function utcToBeijingInput(value){
 const shown=formatUtcTime(value);
 if(shown==='—')return '';
 return shown.replace(' ','T');
}

export function beijingInputToUtc(value){
 if(typeof value!=='string'||value.trim()==='')return '';
 let raw=value.trim().replace('T',' ');
 if(raw.length===16)raw+=':00';
 if(!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(raw))return '';
 const ms=Date.parse(raw.replace(' ','T')+'+08:00');
 if(!Number.isFinite(ms))return '';
 return new Date(ms).toISOString().slice(0,19).replace('T',' ');
}

export function isTimeField(key){
 return typeof key==='string' &&
 /^(created_at|updated_at|submitted_at|reviewed_at|published_at|paid_at|shipped_at|delivered_at|occurred_at|verified_at|archived_at|last_login_at|last_counted_at|closed_at|starts_at|ends_at|expires_at|sent_at|received_at|read_at|phone_verified_at|email_verified_at|browsed_at|joined_at|confirmed_at|observed_at)$/.test(key);
}
