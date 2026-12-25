<?php
declare(strict_types=1);

namespace app\consumer;

use think\Request;
use think\Response;

final class ConsumerHelpController
{
    private const FAQ_CATEGORIES = [
        ['key' => 'all', 'label' => '全部'],
        ['key' => 'after_sales', 'label' => '订单售后'],
        ['key' => 'account', 'label' => '账户安全'],
        ['key' => 'other', 'label' => '其他'],
    ];

    private const FAQ_ITEMS = [
        ['id' => 'faq-001', 'title' => '如何查看订单？', 'category' => 'after_sales', 'body' => "进入「我的」打开订单列表，选择订单进入详情。\n订单状态以服务端返回为准。\n支付渠道尚未接入时，订单会停留在草稿，不能当作已支付。"],
        ['id' => 'faq-002', 'title' => '如何申请售后？', 'category' => 'after_sales', 'body' => "在符合条件的订单详情中提交售后申请。\n是否可申请、金额与进度以服务端核验结果为准。\n未支付订单不能申请售后。"],
        ['id' => 'faq-003', 'title' => '如何修改收货地址？', 'category' => 'account', 'body' => "进入「我的」→「收货地址」可管理地址。\n已提交订单的地址修改以订单状态和服务端规则为准。"],
        ['id' => 'faq-004', 'title' => '如何查看消费券记录？', 'category' => 'other', 'body' => "在「我的」资产入口进入消费券列表。\n当前仅展示服务端返回的规划记录，不代表已发放或可核销。"],
        ['id' => 'faq-005', 'title' => '如何联系客服？', 'category' => 'other', 'body' => "可从「我的」→「客服中心」进入。\n已登录用户可提交工单或意见反馈。\n请勿在反馈中填写密码或完整证件号。"],
        ['id' => 'faq-006', 'title' => '如何查看消费值？', 'category' => 'other', 'body' => "进入消费值页面可查看本人账户与明细。\n任务、激励视频、礼包与商家让利可按规定入账；支付与下单抵现仍未开放。"],
        ['id' => 'faq-007', 'title' => '如何确认收货？', 'category' => 'after_sales', 'body' => "商家发货后，可在订单中确认收货。\n确认收货只更新订单收货状态，不代表承运商已核验签收。"],
        ['id' => 'faq-008', 'title' => '如何修改登录密码？', 'category' => 'account', 'body' => "登录后进入账户安全，验证当前密码后设置新密码。\n短信找回密码尚未接入。"],
        ['id' => 'faq-009', 'title' => '如何申请发票？', 'category' => 'after_sales', 'body' => "在订单中提交个人电子发票申请。\n申请只保存草稿，不代表发票已开具。"],
        ['id' => 'faq-010', 'title' => '如何评价商品？', 'category' => 'after_sales', 'body' => "订单发货后可提交评价。\n评价提交后进入待审核，未审核前不会公开展示。"],
    ];

    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    /** @return array<string,mixed> */
    private static function query(Request $request, array $allowed): array
    {
        $query = $request->get(false);
        if (!is_array($query) || trim((string) $request->getContent()) !== '') {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        foreach (['empty', 'query_failed', 'unavailable', 'long'] as $flag) {
            unset($query[$flag]);
        }
        if (array_diff(array_keys($query), $allowed) !== []) {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        return $query;
    }

    private static function paragraphs(string $body): array
    {
        $text = trim(preg_replace('/<[^>]*>/', '', $body) ?? '');
        if ($text === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/\n+/', $text) ?: [])));
    }

    public static function faqList(Request $request): Response
    {
        try {
            $query = self::query($request, ['page', 'page_size', 'keyword', 'category']);
            $page = max(1, (int) ($query['page'] ?? 1));
            $size = min(50, max(1, (int) ($query['page_size'] ?? 6)));
            $keyword = trim((string) ($query['keyword'] ?? ''));
            $category = (string) ($query['category'] ?? 'all');
            $allowed = array_column(self::FAQ_CATEGORIES, 'key');
            if (!in_array($category, $allowed, true)) {
                $category = 'all';
            }
            $rows = self::FAQ_ITEMS;
            if ($category !== 'all') {
                $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['category'] === $category));
            }
            if ($keyword !== '') {
                $rows = array_values(array_filter($rows, static fn(array $row): bool => mb_stripos($row['title'], $keyword) !== false));
            }
            $total = count($rows);
            $slice = array_slice($rows, ($page - 1) * $size, $size);
            $labels = [];
            foreach (self::FAQ_CATEGORIES as $cat) {
                if ($cat['key'] !== 'all') {
                    $labels[$cat['key']] = $cat['label'];
                }
            }
            $items = [];
            foreach ($slice as $row) {
                $items[] = [
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'category' => $row['category'],
                    'detail' => [
                        'available' => true,
                        'path' => '/pages/faq-detail/index?id=' . rawurlencode($row['id']),
                        'message' => '',
                    ],
                ];
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'policy_confirmed' => false,
                'categories' => self::FAQ_CATEGORIES,
                'filter' => ['keyword' => $keyword, 'category' => $category],
                'section_title' => '问题列表',
                'items' => $items,
                'page' => $page,
                'page_size' => $size,
                'total' => $total,
                'has_more' => $page * $size < $total,
                'empty' => $total === 0 ? ['title' => '暂无相关问题', 'description' => '试试其他关键词或分类', 'action_label' => '清除筛选'] : null,
                'more_label' => '上拉加载更多',
                'end_label' => '没有更多问题',
                'loading_more_label' => '正在加载更多…',
                'note' => '帮助内容用于说明当前已开放能力，非正式客服政策文本。',
            ]]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        }
    }

    public static function faqDetail(Request $request): Response
    {
        try {
            self::query($request, []);
            $id = $request->route('id');
            if (!is_string($id) || !preg_match('/\A[a-z0-9-]{1,32}\z/D', $id)) {
                return self::error('NOT_FOUND', 404);
            }
            $row = null;
            foreach (self::FAQ_ITEMS as $item) {
                if ($item['id'] === $id) {
                    $row = $item;
                    break;
                }
            }
            if ($row === null) {
                return self::reply(['data' => [
                    'query_ok' => false,
                    'item' => null,
                    'error' => ['title' => '问题不存在或未发布', 'description' => '请返回列表重新选择。', 'retryable' => false, 'code' => 'NOT_FOUND'],
                ]]);
            }
            $label = '其他';
            foreach (self::FAQ_CATEGORIES as $cat) {
                if ($cat['key'] === $row['category']) {
                    $label = $cat['label'];
                }
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'policy_confirmed' => false,
                'item' => [
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'category' => $row['category'],
                    'category_label' => $label,
                    'subtitle' => $label,
                    'body' => $row['body'],
                    'paragraphs' => self::paragraphs($row['body']),
                    'support' => [
                        'available' => true,
                        'title' => '仍有疑问？',
                        'subtitle' => '前往客服中心',
                        'path' => '/pages/support/index',
                    ],
                ],
            ]]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        }
    }

    public static function feedbackMeta(Request $request): Response
    {
        try {
            self::query($request, []);
            return self::reply(['data' => [
                'contract_ready' => true,
                'types' => [
                    ['key' => 'product', 'label' => '功能建议'],
                    ['key' => 'bug', 'label' => '问题反馈'],
                    ['key' => 'service', 'label' => '服务体验'],
                    ['key' => 'other', 'label' => '其他'],
                ],
                'content_max' => 500,
                'content_min' => 5,
                'contact_max' => 40,
                'image_max' => 0,
                'tip' => '请勿填写密码、完整证件号等敏感信息。提交结果以服务端确认为准。',
                'submit_label' => '提交反馈',
                'records_label' => '我的反馈',
                'records_path' => '/pages/feedback-records/index',
            ]]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        }
    }

    private static function feedbackReady(\PDO $db): bool
    {
        return (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='consumer_feedback'")->fetchColumn() === 1;
    }

    public static function feedbackList(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $query = self::query($request, ['page', 'page_size', 'status']);
            $page = max(1, (int) ($query['page'] ?? 1));
            $size = min(50, max(1, (int) ($query['page_size'] ?? 5)));
            $status = (string) ($query['status'] ?? 'all');
            if (!in_array($status, ['all', 'pending', 'processing', 'replied', 'closed'], true)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db = $ctx['db'];
            if (!self::feedbackReady($db)) {
                return self::error('SERVICE_UNAVAILABLE', 503);
            }
            $buyer = (string) $ctx['session']['user_id'];
            $where = ' FROM consumer_feedback WHERE user_id=CAST(? AS UNSIGNED)';
            $args = [$buyer];
            if ($status !== 'all') {
                $where .= ' AND state=?';
                $args[] = $status;
            }
            $count = $db->prepare('SELECT COUNT(*)' . $where);
            $count->execute($args);
            $total = (int) $count->fetchColumn();
            $list = $db->prepare('SELECT public_id,type_code,content,state,created_at,updated_at' . $where . ' ORDER BY id DESC LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size));
            $list->execute($args);
            $labels = ['product' => '功能建议', 'bug' => '问题反馈', 'service' => '服务体验', 'other' => '其他'];
            $statusLabel = ['pending' => '待处理', 'processing' => '处理中', 'replied' => '已回复', 'closed' => '已关闭'];
            $items = [];
            foreach ($list->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $items[] = [
                    'id' => $row['public_id'],
                    'type' => $row['type_code'],
                    'type_label' => $labels[$row['type_code']] ?? '其他',
                    'content' => $row['content'],
                    'status' => $row['state'],
                    'status_label' => $statusLabel[$row['state']] ?? $row['state'],
                    'status_tone' => $row['state'],
                    'created_at' => $row['created_at'],
                    'created_at_label' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                    'detail' => [
                        'available' => true,
                        'path' => '/pages/feedback-detail/index?id=' . rawurlencode((string) $row['public_id']),
                    ],
                ];
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'create_path' => '/pages/feedback/index',
                'create_label' => '去反馈',
                'filters' => [
                    ['id' => 'all', 'label' => '全部'],
                    ['id' => 'pending', 'label' => '待处理'],
                    ['id' => 'processing', 'label' => '处理中'],
                    ['id' => 'replied', 'label' => '已回复'],
                    ['id' => 'closed', 'label' => '已关闭'],
                ],
                'active_filter' => $status,
                'items' => $items,
                'page' => $page,
                'page_size' => $size,
                'total' => $total,
                'has_more' => $page * $size < $total,
                'empty' => $total === 0 ? [
                    'title' => '暂无反馈记录',
                    'description' => '提交意见后可在此查看进度',
                    'action_label' => '去反馈',
                    'action_path' => '/pages/feedback/index',
                ] : null,
            ]]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function feedbackDetail(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            self::query($request, []);
            $id = $request->route('id');
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
                return self::error('NOT_FOUND', 404);
            }
            $db = $ctx['db'];
            if (!self::feedbackReady($db)) {
                return self::error('SERVICE_UNAVAILABLE', 503);
            }
            $q = $db->prepare('SELECT public_id,type_code,content,contact,state,created_at,updated_at FROM consumer_feedback WHERE user_id=CAST(? AS UNSIGNED) AND public_id=?');
            $q->execute([(string) $ctx['session']['user_id'], $id]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return self::error('NOT_FOUND', 404);
            }
            $labels = ['product' => '功能建议', 'bug' => '问题反馈', 'service' => '服务体验', 'other' => '其他'];
            $statusLabel = ['pending' => '待处理', 'processing' => '处理中', 'replied' => '已回复', 'closed' => '已关闭'];
            return self::reply(['data' => [
                'query_ok' => true,
                'item' => [
                    'id' => $row['public_id'],
                    'type' => $row['type_code'],
                    'type_label' => $labels[$row['type_code']] ?? '其他',
                    'content' => $row['content'],
                    'contact' => $row['contact'] ?? '',
                    'images' => [],
                    'status' => $row['state'],
                    'status_label' => $statusLabel[$row['state']] ?? $row['state'],
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                    'timeline' => [
                        ['id' => 't1', 'title' => '已提交', 'time' => $row['created_at'], 'description' => '反馈已收到，等待处理。', 'done' => true],
                    ],
                ],
            ]]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function feedbackSubmit(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), ['type', 'content', 'contact', 'images']) !== []) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $kind = (string) ($body['type'] ?? '');
            $content = trim((string) ($body['content'] ?? ''));
            $contact = trim((string) ($body['contact'] ?? ''));
            if (!in_array($kind, ['product', 'bug', 'service', 'other'], true) || mb_strlen($content) < 5 || mb_strlen($content) > 500 || mb_strlen($contact) > 40) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db = $ctx['db'];
            if (!self::feedbackReady($db)) {
                return self::error('SERVICE_UNAVAILABLE', 503);
            }
            $public = bin2hex(random_bytes(16));
            $ins = $db->prepare('INSERT INTO consumer_feedback(public_id,user_id,type_code,content,contact,state,created_at,updated_at) VALUES(?,?,?,?,?,\'pending\',UTC_TIMESTAMP(),UTC_TIMESTAMP())');
            $ins->execute([$public, (string) $ctx['session']['user_id'], $kind, $content, $contact === '' ? null : $contact]);
            return self::reply(['data' => [
                'ok' => true,
                'confirmed' => true,
                'id' => $public,
                'message' => '反馈已提交',
                'detail_path' => '/pages/feedback-detail/index?id=' . $public,
                'records_path' => '/pages/feedback-records/index',
            ]]);
        } catch (\JsonException|\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
