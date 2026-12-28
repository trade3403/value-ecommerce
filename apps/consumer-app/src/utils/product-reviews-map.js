import { formatDisplayDate } from './display-labels.js'

function text(value) {
  return typeof value === 'string' ? value.trim() : ''
}

function ratingOf(item) {
  const value = Number(item?.rating ?? item?.product_rating)
  return Number.isFinite(value) ? value : 0
}

export function adaptProductReviews(productId, data) {
  if (!data || typeof data !== 'object') return data
  if (data.query_ok === false || data.error || data.preview) return data

  const rawItems = Array.isArray(data.items) ? data.items : []
  const items = rawItems.map((item, index) => {
    const rating = ratingOf(item)
    const published = text(item.display_date) || text(item.published_at) || text(item.created_at)
    return {
      ...item,
      id: item.id == null ? `${productId}-${index}` : String(item.id),
      nickname: text(item.nickname) || '匿名用户',
      rating,
      content: text(item.content) || text(item.review_text),
      display_date: published ? formatDisplayDate(published) : '',
      spec_label: text(item.spec_label),
      images: Array.isArray(item.images) ? item.images : [],
    }
  })

  const total = Number(data.total)
  const page = Number(data.page) || 1
  const pageSize = Number(data.page_size) || items.length || 10
  const ratings = items.map((item) => item.rating).filter((value) => value > 0)
  const average = ratings.length
    ? (ratings.reduce((sum, value) => sum + value, 0) / ratings.length)
    : 0
  const score = average ? average.toFixed(1) : ''

  return {
    ...data,
    query_ok: data.query_ok !== false,
    items,
    total: Number.isFinite(total) ? total : items.length,
    page,
    page_size: pageSize,
    has_more: data.has_more != null
      ? Boolean(data.has_more)
      : (Number.isFinite(total) ? page * pageSize < total : false),
    summary: data.summary && typeof data.summary === 'object'
      ? data.summary
      : (Number.isFinite(total) && total > 0
        ? {
            title: '综合评分',
            score: score || '—',
            score_value: average || null,
            star_count: average ? Math.round(average) : 0,
            total_label: `${total}条评价`,
          }
        : null),
    empty: data.empty || ((Number.isFinite(total) ? total === 0 : items.length === 0)
      ? { title: '暂无商品评价', description: '有评价后将在此展示' }
      : null),
  }
}
