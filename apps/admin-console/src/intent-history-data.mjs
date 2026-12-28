export function intentHistoryPath(kind,page,size){
  if(!['local-life','food'].includes(kind)
    || !Number.isInteger(page)
    || page<1 || page>10000
    || !Number.isInteger(size)
    || size<1 || size>100){
    throw new Error('INVALID_REQUEST')
  }

  return `admin/${kind}-intents?page=${page}&page_size=${size}`
}

export function parseIntentHistory(data,page,size){
  if(!data || !Array.isArray(data.items)
    || !Number.isSafeInteger(data.total)
    || data.total<0
    || Number(data.page)!==page
    || Number(data.page_size)!==size
    || data.items.length>size
    || data.items.some(row=>
      !row || typeof row.intent_id!=='string'
      || !/^[1-9]\d*$/.test(row.intent_id)
    )){
    throw new Error('INVALID_RESPONSE')
  }

  return {
    items:data.items,
    total:data.total
  }
}

export function intentHistoryError(error){
  if(error?.status===401)return '登录会话已失效'
  if(error?.status===403)return '当前账号没有查看意向记录的权限'
  if(error?.status===422)return '分页参数不正确'
  if(error?.message==='INVALID_RESPONSE')return '记录接口返回格式异常'
  return '记录读取失败，请稍后重试'
}
