import React from 'react';
import {Select} from 'antd';

export function BrandSelect({
 id='catalog-brand',
 label='品牌',
 value,onChange,items,disabled
}){
 const options=(items||[]).map(item=>({
  value:String(item.value),
  label:item.label
 }));

 const current=String(value||'');

 if(current&&!options.some(x=>x.value===current)){
  options.unshift({
   value:current,
   label:'原品牌（当前不可选）',
   disabled:true
  });
 }

 return <div className="editor-field">
  <label className="editor-label" htmlFor={id}>
   {label}
  </label>

  <span className="editor-control">
   <Select
    id={id}
    aria-label={label}
    showSearch
    allowClear
    optionFilterProp="label"
    placeholder="请选择品牌（选填）"
    value={current||undefined}
    options={options}
    disabled={disabled}
    onChange={v=>onChange(v||'')}
    notFoundContent="暂无已启用品牌"
    style={{width:'100%'}}
   />
  </span>
 </div>;
}
