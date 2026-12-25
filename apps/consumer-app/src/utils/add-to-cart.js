import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js'

function productIdOf(product) {
  return product?.id == null ? '' : String(product.id).trim()
}

function sellableSkus(detail) {
  const rows = Array.isArray(detail?.skus) ? detail.skus : []
  return rows.filter((sku) => sku?.id != null && sku?.store_id != null && String(sku.id).trim() && String(sku.store_id).trim())
}

/**
 * 列表加购：单规格写入真实购物车；多规格进详情选规格。
 * 已在购物车的同一 SKU 按现有数量加 1，避免绝对写入把数量重置为 1。
 */
export async function addCatalogProductToCart(product) {
  if (product?.preview) {
    return { ok: false, message: '预览样例，非正式商品' }
  }
  if (!getConsumerToken()) {
    return { ok: false, login: true }
  }
  const productId = productIdOf(product)
  if (!productId) {
    return { ok: false, message: '商品信息无效' }
  }

  const detail = await consumerApi.products.detail(productId)
  const skus = sellableSkus(detail)
  if (!skus.length) {
    return { ok: false, message: '当前商品缺少可售规格或门店' }
  }
  if (skus.length > 1) {
    return { ok: false, chooseSku: true, productId }
  }

  const sku = skus[0]
  const skuId = String(sku.id)
  const storeId = String(sku.store_id)
  const cart = await consumerApi.cart.get({ page: 1, page_size: 100 })
  const existing = (Array.isArray(cart?.items) ? cart.items : []).find((item) => (
    String(item?.sku_id) === skuId && String(item?.store_id) === storeId
  ))

  if (existing?.id) {
    const next = Math.min(1000, Math.max(1, Number(existing.quantity) || 0) + 1)
    await consumerApi.cart.updateItem(String(existing.id), { quantity: next })
  } else {
    await consumerApi.cart.putItem({
      sku_id: skuId,
      store_id: storeId,
      quantity: 1,
      selected: true,
    })
  }
  return { ok: true, message: '已加入购物车' }
}

export async function runCatalogAddToCart(product, { toast, goLogin, goDetail } = {}) {
  try {
    const result = await addCatalogProductToCart(product)
    if (result.login) {
      if (typeof goLogin === 'function') goLogin()
      else uni.navigateTo({ url: '/pages/account/index' })
      return result
    }
    if (result.chooseSku) {
      if (typeof goDetail === 'function') goDetail(result.productId)
      else uni.navigateTo({ url: `/pages/detail/index?id=${encodeURIComponent(result.productId)}` })
      return result
    }
    if (typeof toast === 'function') toast(result.message || (result.ok ? '已加入购物车' : '加入购物车失败'))
    return result
  } catch (error) {
    const message = error?.message || '加入购物车失败'
    if (typeof toast === 'function') toast(message)
    return { ok: false, message }
  }
}
