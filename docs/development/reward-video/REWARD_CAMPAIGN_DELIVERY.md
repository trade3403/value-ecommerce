# 激励视频广告模块交付报告（最终收尾）

日期：2026-12-26  
状态：已有观看会话资格校验与恢复播放竞态已收尾，隔离测试、Chromium 播放验收及 8181 增量部署完成。未提交 GitHub，未跑 CI。本阶段技术研发到此结束。

真实入账和广告投放继续关闭。即使误开环境开关，正式环境仍因真实支付核验渠道未确认而拒绝入账和投放。隔离测试适配器未用于 8181。

## 本轮收尾结果

### 1. 已有观看会话投放资格
- `RewardCampaignWatch::start` 的重复开始与恢复、`reissue`、`authorizeMedia`、`progress`，以及 `RewardCampaignLifecycle::assertClaimable`，统一走 `assertExistingWatch`。
- 恢复会话检查当前投放门禁、平台授权、广告状态、投放有效期、素材有效性和合法冻结资金，不再检查可用余额。
- 投放关闭后：恢复、进度、媒体访问和领取被拒绝；失败恢复会取消会话并释放冻结。取消、超时清理仍可执行，不依赖投放开关。
- 已覆盖政策撤销后恢复、投放关闭后恢复、广告过期后访问媒体。

### 2. 消费者恢复播放
- `RewardVideoPage.vue` 使用明确的恢复状态，等待实际 seek 完成后再清除标记，并设置 8 秒超时。
- 播放器无法恢复位置时取消原会话，避免错误计时。
- 页面刷新保留会话并自动恢复；返回或打开记录仍取消并释放资金。
- Chromium 已验证：正常观看、暂停恢复、页面刷新恢复、恢复位置不误判快进、用户快进仍受限、网络异常后恢复或安全释放资金。

### 3. 测试证据
历史 41 项与上一轮 66 项 HTTP 日志已保留。本轮最终有效日志、测试程序、源码 SHA256 和执行时间见备份目录 `EVIDENCE.md`。

## 测试

隔离库名模式：`ve_budget_reserve_test_[0-9]+_[0-9]+`，结束后已删除。

- 原资金并发回归：23/23
- 上轮审查修复回归：40/40
- 上轮并发竞争：8/8
- 本轮服务端修复：59/59
- 本轮隔离 HTTP 闭环：66/66
- 本轮 HTTP 授权失效：7/7
- 本轮 HTTP 资格校验：15/15
- Chromium 播放验收：15/15
- 消费者 npm test：55/55
- 消费者 H5 构建成功

最终证据目录：`/home/lankoy/value-ecommerce-ui-backups/reward-video-final-20261226-100619-1451196`

本环境 Chromium 无 H.264，隔离浏览器验收使用产品已支持的 WebM/VP8；HTTP 闭环仍使用 MP4。

## 部署

- 备份：`/home/lankoy/value-ecommerce-ui-backups/reward-video-final-20261226-100619-1451196`
- 消费者前端：`index-DLUwBdML.js`，观看页 `pages-reward-video-reward-video.DObCi61I.js`
- 本地 8181 与 mall.test 入口 200；运行文件与源码 SHA256 一致
- 清理定时器持续运行，最近结果为 0 释放、0 超时、0 错误
- 未登录激励视频目录 401；伪造播放凭证 401
- 预览库快照：users 269，merchants 25，campaigns 0，资金账户 0，消费值合计 116068

## 开关

8181 仍未设置：

- `VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED`
- `VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED`
- `VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING`

## 业务阻塞

真实支付到账渠道仍未确认。不得用模拟支付、测试适配器或人工改余额绕过。

## 待人工验收

- 登录后 8181 真实广告观看：投放关闭，无法在预览环境做正式观看
- 人工视觉对照
- 真机验收
- 正式资金来源接入
- 首页参考图本环境仍无法解码
