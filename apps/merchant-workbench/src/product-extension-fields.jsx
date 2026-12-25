import {businessDialog} from './business-dialog.mjs';
import React from 'react';
import {Button,Card} from 'antd';
import {physicalFields,addGroup,removeGroup,removeValue} from './product-extensions.mjs';
const confirmRemoval=message=>businessDialog.danger(message);
export function ProductOptions({form,change,disabled}){
 const edit=(index,next)=>change({...form,options:form.options.map((o,i)=>i===index?next:o)});
 return <Card className="editor-v7-options" title="规格组配置" extra={form.specEnabled?<Button disabled={disabled||form.options.length>=8} onClick={()=>change(addGroup(form))}>增加规格组</Button>:<Button disabled={disabled} onClick={()=>change({...form,specEnabled:true})}>填写规格及物理属性</Button>}>
 {!form.specEnabled?<p className="product-detail-note">启用后可为每个规格填写条码、重量尺寸及规格组合。</p>:<fieldset disabled={disabled} className="editor-skus">
 <p>最多8组，每组最多50个值。填写规格组及规格值后，可在下方一键生成缺少的规格组合，保留已有规格资料。不需要规格组时可只填物理属性。</p>
 {form.options.map((o,i)=><div className="editor-sku" key={i}><div className="editor-sku-head"><strong>规格组 {i+1}</strong><Button disabled={disabled} onClick={async ()=>{if((await confirmRemoval('移除规格组 '+(i+1)+'，同时移除该组的规格选择？')))change(removeGroup(form,i));}}>移除规格组 {i+1}</Button></div>
 <label className="editor-field">规格组名称 {i+1}<input aria-label={'规格组名称 '+(i+1)} value={o.option_name} maxLength={100} required onChange={e=>edit(i,{...o,option_name:e.target.value})}/></label>
 <div className="editor-grid editor-values editor-v7-values">{o.values.map((v,n)=><div className="editor-field" key={n}><label className="editor-field">规格值 {i+1}.{n+1}<input aria-label={'规格值 '+(i+1)+'.'+(n+1)} required maxLength={120} value={v} onChange={e=>edit(i,{...o,values:o.values.map((item,j)=>j===n?e.target.value:item)})}/></label><Button disabled={disabled||o.values.length<=1} onClick={async ()=>{if((await confirmRemoval('移除规格值 '+(i+1)+'.'+(n+1)+'？关联规格须重新选择。')))change(removeValue(form,i,n));}}>移除规格值 {i+1}.{n+1}</Button></div>)}</div>
 <Button disabled={disabled||o.values.length>=50} onClick={()=>edit(i,{...o,values:[...o.values,'']})}>增加规格值 {i+1}</Button></div>)}
 </fieldset>}
 </Card>;
}
export function SkuExtension({sku,index,options,onChange}){
 const d=sku.detail;
 const label=(s)=>s+' '+(index+1);
 return <>
 {physicalFields.map(([name,key,max])=><label className="editor-field" key={key}>{label(name)}<input aria-label={label(name)} value={d[key]??''} maxLength={max} inputMode={key==='barcode'?'text':'numeric'} onChange={e=>onChange({...d,[key]:e.target.value})}/></label>)}
 {options.map((o,i)=><label className="editor-field" key={i}>规格 {index+1} · 规格组 {i+1} {o.option_name}<select aria-label={'规格 '+(index+1)+' 规格组 '+(i+1)} required value={d.selected[i]??''} onChange={e=>onChange({...d,selected:options.map((_,n)=>n===i?e.target.value:d.selected[n]??'')})}><option value="">请选择规格值</option>{o.values.map((v,n)=><option key={n} value={String(n)}>{v||'未填写规格值 '+(n+1)}</option>)}</select></label>)}
 </>;
}
