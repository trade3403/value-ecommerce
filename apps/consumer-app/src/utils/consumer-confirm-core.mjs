export function createConsumerConfirm(setOptions) {
  let pending = null
  let disposed = false

  function deliver(options, result, resolve) {
    try {
      options.success?.(result)
    } finally {
      try {
        options.complete?.(result)
      } finally {
        resolve(result)
      }
    }
  }

  function show(options = {}) {
    return new Promise(resolve => {
      if (disposed || pending) {
        deliver(
          options,
          { confirm: false, cancel: true },
          resolve
        )
        return
      }

      pending = { options, resolve }
      setOptions(options)
    })
  }

  function choose(confirmed) {
    if (!pending) return

    const current = pending
    pending = null
    setOptions(null)

    const result = {
      confirm: confirmed === true,
      cancel: confirmed !== true
    }

    deliver(
      current.options,
      result,
      current.resolve
    )
  }

  function dispose() {
    disposed = true
    choose(false)
  }

  return { show, choose, dispose }
}
