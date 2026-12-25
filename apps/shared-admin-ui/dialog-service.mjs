/**
 * 价值电商统一业务弹窗。
 *
 * 普通确认：await dialog.confirm(...)
 * 危险操作：await dialog.danger(...)
 * 浏览器 beforeunload 安全提醒不在替换范围。
 */

export function createDialogService(modal, message) {
  function confirm(options) {
    const config = typeof options === 'string'
      ? {content: options}
      : options || {};

    return new Promise((resolve, reject) => {
      let settled = false;

      function finish(value) {
        if (settled) return;
        settled = true;
        resolve(value);
      }

      try {
        modal.confirm({
          title: config.title || '操作确认',
          content: config.content || '确定执行当前操作吗？',

          centered: true,
          width: 420,

          maskClosable: false,
          keyboard: true,
          closable: false,

          okText: config.okText || '确定',
          cancelText: config.cancelText || '取消',

          autoFocusButton: 'cancel',

          okButtonProps: {
            danger: config.danger === true,
          },

          onOk: () => finish(true),
          onCancel: () => finish(false),
          afterClose: () => finish(false),
        });
      } catch (error) {
        reject(error);
      }
    });
  }

  function danger(options) {
    const config = typeof options === 'string'
      ? {content: options}
      : options || {};

    return confirm({
      ...config,
      danger: true,
      title: config.title || '危险操作确认',
    });
  }

  function info(content, title = '操作提示') {
    modal.info({
      title,
      content,
      centered: true,
      width: 420,
      okText: '我知道了',
      maskClosable: false,
    });
  }

  function leave(content) {
    return confirm({
      title: '存在未保存修改',
      content: content ||
        '离开当前页面将丢失尚未保存的内容。',
      okText: '放弃修改',
      cancelText: '继续编辑',
      danger: true,
    });
  }

  return Object.freeze({
    confirm,
    danger,
    info,
    leave,

    success: content =>
      message.success(content),

    error: content =>
      message.error(content),

    warning: content =>
      message.warning(content),
  });
}
