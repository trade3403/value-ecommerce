import React,{useMemo} from 'react';
import {Cascader} from 'antd';
import {
 buildCategoryOptions,
 selectedCategory
} from './category-cascader-model.mjs';

export function CategoryCascader({
 id='catalog-platform',
 label,value,onChange,items,required,disabled,extra
}){
 const {options,paths}=useMemo(
  ()=>buildCategoryOptions(items),
  [items]
 );

 const current=String(value??'');
 const path=paths.get(current);

 return <div className="editor-field">
  <label className="editor-label" htmlFor={id}>
   {required&&<i aria-hidden="true">*</i>}{label}
  </label>

  <span className="editor-control">
   <Cascader
    id={id}
    aria-label={label}
    aria-required={required||undefined}
    className="ve-category-cascader"
    popupClassName="ve-category-cascader-popup"
    options={options}
    value={path||[]}
    disabled={disabled}
    placeholder="请选择商品分类"
    expandTrigger="click"
    changeOnSelect={false}
    allowClear
    showSearch={{
     filter:(input,path)=>path.map(
      node=>String(node.label)
     ).join(' / ').toLowerCase()
      .includes(input.trim().toLowerCase())
    }}
    displayRender={labels=>labels.join(' / ')}
    notFoundContent="暂无可用分类"
    onChange={next=>{
     if(!next?.length){
      onChange('');
      return;
     }
     const selected=selectedCategory(next,items);
     if(selected)onChange(selected);
    }}
    style={{width:'100%'}}
   />

   {current&&!path&&
    <small role="status">
     当前分类 {current} 不在可选范围，请重新选择。
    </small>}
   {extra}
  </span>
 </div>;
}
