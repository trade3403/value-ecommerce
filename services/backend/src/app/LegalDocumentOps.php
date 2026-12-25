<?php
declare(strict_types=1);
namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Admin-configurable legal documents shown on the consumer app. */
final class LegalDocumentOps
{
    private const KEYS = ['agreement', 'privacy'];

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    public static function available(PDO $db): bool
    {
        return (int)self::q($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='legal_documents'")->fetchColumn() === 1;
    }

    public static function ensureSeeded(PDO $db): void
    {
        if (!self::available($db)) {
            throw new DomainException('LEGAL_DISABLED');
        }
        foreach (self::defaults() as $row) {
            $exists = self::q($db, 'SELECT doc_key FROM legal_documents WHERE doc_key=?', [$row['doc_key']])->fetchColumn();
            if ($exists !== false) {
                continue;
            }
            try {
                self::q(
                    $db,
                    'INSERT INTO legal_documents(doc_key,title,version_label,body_text,published,actor_user_id) VALUES (?,?,?,?,1,NULL)',
                    [$row['doc_key'], $row['title'], $row['version_label'], $row['body_text']]
                );
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
    }

    public static function publicRead(PDO $db, string $docKey): array
    {
        self::assertKey($docKey);
        self::ensureSeeded($db);
        $row = self::q(
            $db,
            'SELECT doc_key, title, version_label, body_text, published, updated_at FROM legal_documents WHERE doc_key=?',
            [$docKey]
        )->fetch(PDO::FETCH_ASSOC);
        $title = $docKey === 'privacy' ? '隐私政策' : '用户协议';
        if (!$row) {
            return [
                'query_ok' => true,
                'item' => [
                    'doc_type' => $docKey,
                    'title' => $title,
                    'version' => '',
                    'updated_at' => '',
                    'published' => false,
                    'body' => '',
                    'empty_message' => '正式文本尚未发布，请等待后台配置。',
                ],
            ];
        }
        $published = (int)$row['published'] === 1 && trim((string)$row['body_text']) !== '';
        return [
            'query_ok' => true,
            'item' => [
                'doc_type' => $row['doc_key'],
                'title' => (string)$row['title'],
                'version' => (string)$row['version_label'],
                'updated_at' => (string)$row['updated_at'],
                'published' => $published,
                'body' => $published ? (string)$row['body_text'] : '',
                'empty_message' => $published ? '' : '正式文本尚未发布，请等待后台配置。',
            ],
        ];
    }

    public static function adminList(PDO $db): array
    {
        self::ensureSeeded($db);
        $rows = self::q(
            $db,
            'SELECT doc_key, title, version_label, published, updated_at, CHAR_LENGTH(body_text) AS body_length FROM legal_documents ORDER BY FIELD(doc_key,\'agreement\',\'privacy\')'
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'doc_key' => $row['doc_key'],
                'title' => $row['title'],
                'version_label' => $row['version_label'],
                'published' => (int)$row['published'] === 1,
                'updated_at' => $row['updated_at'],
                'body_length' => (int)$row['body_length'],
            ];
        }
        return ['items' => $items];
    }

    public static function adminDetail(PDO $db, string $docKey): array
    {
        self::assertKey($docKey);
        self::ensureSeeded($db);
        $row = self::q(
            $db,
            'SELECT doc_key, title, version_label, body_text, published, updated_at FROM legal_documents WHERE doc_key=?',
            [$docKey]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        return [
            'doc_key' => $row['doc_key'],
            'title' => $row['title'],
            'version_label' => $row['version_label'],
            'body_text' => $row['body_text'],
            'published' => (int)$row['published'] === 1,
            'updated_at' => $row['updated_at'],
        ];
    }

    public static function adminSave(PDO $db, int $actorId, array $body): array
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $docKey = isset($body['doc_key']) && is_string($body['doc_key']) ? $body['doc_key'] : '';
        self::assertKey($docKey);
        $title = isset($body['title']) && is_string($body['title']) ? trim($body['title']) : '';
        $version = isset($body['version_label']) && is_string($body['version_label']) ? trim($body['version_label']) : '';
        $text = isset($body['body_text']) && is_string($body['body_text']) ? self::normalizeBody($body['body_text']) : '';
        $published = !empty($body['published']);
        if ($title === '' || mb_strlen($title) > 80) {
            throw new InvalidArgumentException('INVALID_TITLE');
        }
        if ($version === '' || !preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $version)) {
            throw new InvalidArgumentException('INVALID_VERSION');
        }
        if ($text === '' || mb_strlen($text) > 20000) {
            throw new InvalidArgumentException('INVALID_BODY');
        }
        self::ensureSeeded($db);
        $exists = self::q($db, 'SELECT doc_key FROM legal_documents WHERE doc_key=? FOR UPDATE', [$docKey])->fetchColumn();
        if ($exists === false) {
            self::q(
                $db,
                'INSERT INTO legal_documents(doc_key,title,version_label,body_text,published,actor_user_id) VALUES (?,?,?,?,?,?)',
                [$docKey, $title, $version, $text, $published ? 1 : 0, $actorId]
            );
        } else {
            self::q(
                $db,
                'UPDATE legal_documents SET title=?, version_label=?, body_text=?, published=?, actor_user_id=?, updated_at=UTC_TIMESTAMP() WHERE doc_key=?',
                [$title, $version, $text, $published ? 1 : 0, $actorId, $docKey]
            );
        }
        return self::adminDetail($db, $docKey);
    }

    private static function assertKey(string $docKey): void
    {
        if (!in_array($docKey, self::KEYS, true)) {
            throw new InvalidArgumentException('INVALID_DOC');
        }
    }

    private static function normalizeBody(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        return trim($text);
    }

    /** @return list<array{doc_key:string,title:string,version_label:string,body_text:string}> */
    private static function defaults(): array
    {
        $agreement = <<<'TXT'
一、协议范围
本协议是您与价值电商平台之间关于注册、登录、浏览商品、下单及相关服务的约定。您勾选同意并完成注册或继续使用本服务，即视为已阅读并接受本协议。

二、账号
1. 您应使用真实、有效的信息注册账号，并对账号下的操作负责。
2. 请妥善保管登录密码。发现账号被盗用时，请立即通过客服中心提交工单。
3. 平台有权在发现违规使用、虚假注册或危害交易安全时，限制或停用相关账号。

三、商品与订单
1. 商品名称、价格、库存、运费以提交订单时页面展示及服务端核验结果为准。
2. 订单提交成功后，请按页面提示完成支付。未完成支付的订单可能被关闭。
3. 发货、物流与确认收货以订单详情中的实际状态为准。

四、支付与售后
1. 应付金额以服务端结算结果为准，页面展示仅供核对。
2. 如需退款或售后，请在订单售后入口提交申请，并按平台审核结果处理。
3. 消费值、消费券为平台内部权益，具体发放、使用与冲正以平台已发布规则和后台配置为准，不构成现金承诺。

五、用户行为规范
您不得利用本平台从事违法违规活动，不得干扰系统运行，不得侵犯他人合法权益。因此造成的损失由行为人自行承担。

六、协议变更
平台可根据业务需要更新本协议，更新后的文本以本页展示的版本与时间为准。若您不同意更新内容，应停止使用相关服务。

七、联系方式
如对本协议有疑问，请通过消费者端「客服中心」提交站内工单。
TXT;
        $privacy = <<<'TXT'
一、我们收集的信息
为提供注册登录、收货、订单、售后与客服服务，价值电商可能收集您主动提交的账号、联系方式、收货地址、订单与售后记录。

二、信息使用
上述信息仅用于完成交易履约、账户安全、客户服务及法律法规要求的必要处理，不会出售给无关第三方。

三、信息存储与保护
我们采取合理的技术与管理措施保护您的信息。请您妥善保管账号密码，避免在公共设备上保持登录。

四、信息共享
仅在完成支付、物流、售后所必需，或法律法规要求时，才会向必要的合作方或主管机关提供相关信息。

五、您的权利
您可以在账户设置中查看、更正部分资料，或申请注销账号。注销后，法律法规要求保留的交易记录仍可能继续保存。

六、政策更新
本政策更新后以本页展示的版本与时间为准。继续使用服务即表示您了解更新后的处理方式。

七、联系我们
如对个人信息处理有疑问，请通过消费者端「客服中心」提交站内工单。
TXT;
        return [
            ['doc_key' => 'agreement', 'title' => '用户协议', 'version_label' => '2026.12.21', 'body_text' => $agreement],
            ['doc_key' => 'privacy', 'title' => '隐私政策', 'version_label' => '2026.12.21', 'body_text' => $privacy],
        ];
    }
}
