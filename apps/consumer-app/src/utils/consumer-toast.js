let activeToast = null
let hideTimer = null

function removeToast() {
  if (hideTimer !== null) {
    clearTimeout(hideTimer)
    hideTimer = null
  }

  activeToast?.remove()
  activeToast = null
}

export function normalizeToast(options = {}) {
  const duration = Number(options.duration)

  return {
    title: String(options.title ?? ''),
    icon: ['success', 'error', 'fail'].includes(
      options.icon
    ) ? options.icon : 'none',
    duration: Number.isFinite(duration)
      ? Math.min(10000, Math.max(800, duration))
      : 2000
  }
}

export function showConsumerToast(options = {}) {
  // #ifdef H5
  if (
    typeof document !== 'undefined' &&
    document.body &&
    !options.mask &&
    !options.image &&
    !options.position &&
    !options.success &&
    !options.fail &&
    !options.complete &&
    options.icon !== 'loading'
  ) {
    const data = normalizeToast(options)

    removeToast()

    const host = document.createElement('div')

    host.setAttribute(
      'role',
      data.icon === 'error' ||
      data.icon === 'fail'
        ? 'alert'
        : 'status'
    )

    host.style.cssText = [
      'position:fixed',
      'left:50%',
      'top:50%',
      'transform:translate(-50%,-50%)',
      'z-index:2147483000',
      'max-width:calc(100vw - 64px)',
      'min-width:104px',
      'box-sizing:border-box',
      'padding:16px 20px',
      'border-radius:14px',
      'background:rgba(30,30,30,.90)',
      'color:#fff',
      'text-align:center',
      'font-size:14px',
      'line-height:1.65',
      'white-space:pre-wrap',
      'overflow-wrap:anywhere',
      'pointer-events:none',
      'box-shadow:0 6px 24px rgba(0,0,0,.12)'
    ].join(';')

    if (data.icon !== 'none') {
      const symbol = document.createElement('div')

      symbol.textContent =
        data.icon === 'success' ? '✓' : '×'

      symbol.setAttribute('aria-hidden', 'true')

      symbol.style.cssText = [
        'display:flex',
        'align-items:center',
        'justify-content:center',
        'width:34px',
        'height:34px',
        'margin:0 auto 10px',
        'border:2px solid currentColor',
        'border-radius:50%',
        'font-size:25px',
        'font-weight:600',
        'color:' + (
          data.icon === 'success'
            ? '#54d88b'
            : '#ff7777'
        )
      ].join(';')

      host.appendChild(symbol)
    }

    const text = document.createElement('div')

    text.textContent = data.title

    host.appendChild(text)
    document.body.appendChild(host)

    activeToast = host

    hideTimer = setTimeout(
      removeToast,
      data.duration
    )

    return
  }
  // #endif

  // 原生APP及特殊提示保留uni-app兼容能力。
  return uni.showToast(options)
}

export function hideConsumerToast() {
  // #ifdef H5
  removeToast()
  // #endif

  return uni.hideToast()
}
