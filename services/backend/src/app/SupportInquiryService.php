<?php
declare(strict_types=1);
namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

/** General customer-service inquiries (tickets) without requiring an order. */
final class SupportInquiryService
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    public static function available(PDO $db): bool
    {
        return (int)self::q($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='consumer_support_inquiries'")->fetchColumn() === 1;
    }

    public static function listForBuyer(PDO $db, int $buyerId, int $page, int $size): array
    {
        if (!self::available($db)) {
            throw new DomainException('SUPPORT_DISABLED');
        }
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM consumer_support_inquiries WHERE buyer_id=?', [$buyerId])->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT public_id, inquiry_key, category_code, subject, state, order_public_id, created_at
             FROM consumer_support_inquiries WHERE buyer_id=? ORDER BY id DESC LIMIT '.$size.' OFFSET '.$offset,
            [$buyerId]
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'page' => $page, 'page_size' => $size, 'total' => $total];
    }

    public static function create(PDO $db, int $buyerId, array $body): array
    {
        if (!self::available($db)) {
            throw new DomainException('SUPPORT_DISABLED');
        }
        $key = $body['inquiry_key'] ?? $body['ticket_key'] ?? null;
        $category = $body['category_code'] ?? 'general';
        $subject = isset($body['subject']) && is_string($body['subject']) ? trim($body['subject']) : '';
        $text = isset($body['body_text']) && is_string($body['body_text']) ? trim($body['body_text']) : '';
        $order = isset($body['order_public_id']) && is_string($body['order_public_id']) ? strtolower(trim($body['order_public_id'])) : '';
        if (!is_string($key) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $key)
            || !is_string($category) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $category)
            || $subject === '' || mb_strlen($subject, 'UTF-8') > 200
            || mb_strlen($text, 'UTF-8') > 2000) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if ($order !== '' && !preg_match('/^[A-Za-z0-9_-]{8,36}$/D', $order)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $prior = self::q($db, 'SELECT public_id, state, subject, category_code FROM consumer_support_inquiries WHERE buyer_id=? AND inquiry_key=?', [$buyerId, $key])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if ($prior['subject'] !== $subject || $prior['category_code'] !== $category) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            return ['public_id' => $prior['public_id'], 'state' => $prior['state'], 'replayed' => true];
        }
        $public = bin2hex(random_bytes(16));
        self::q(
            $db,
            'INSERT INTO consumer_support_inquiries(buyer_id,public_id,inquiry_key,category_code,subject,body_text,order_public_id,state)
             VALUES (?,?,?,?,?,?,?,\'submitted\')',
            [$buyerId, $public, $key, $category, $subject, $text === '' ? null : $text, $order === '' ? null : $order]
        );
        $id = (int)$db->lastInsertId();
        if ($text !== '') {
            self::q(
                $db,
                'INSERT INTO consumer_support_inquiry_posts(inquiry_id,sender_user_id,message_key,body_text) VALUES (?,?,?,?)',
                [$id, $buyerId, 'create-'.$key, $text]
            );
        }
        return ['public_id' => $public, 'state' => 'submitted', 'replayed' => false];
    }

    public static function detail(PDO $db, int $buyerId, string $publicId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, public_id, inquiry_key, category_code, subject, body_text, order_public_id, state, created_at
             FROM consumer_support_inquiries WHERE buyer_id=? AND public_id=?',
            [$buyerId, $publicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        $posts = self::q(
            $db,
            'SELECT message_key, body_text, created_at FROM consumer_support_inquiry_posts WHERE inquiry_id=CAST(? AS UNSIGNED) ORDER BY id',
            [$row['id']]
        )->fetchAll(PDO::FETCH_ASSOC);
        $row['posts'] = $posts;
        return $row;
    }

    public static function addBuyerPost(PDO $db, int $buyerId, string $publicId, array $body): array
    {
        $detail = self::detail($db, $buyerId, $publicId);
        $key = $body['message_key'] ?? null;
        $text = isset($body['body_text']) && is_string($body['body_text']) ? trim($body['body_text']) : '';
        if (!is_string($key) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $key) || $text === '' || mb_strlen($text, 'UTF-8') > 2000) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $prior = self::q($db, 'SELECT id FROM consumer_support_inquiry_posts WHERE inquiry_id=CAST(? AS UNSIGNED) AND message_key=?', [$detail['id'], $key])->fetchColumn();
        if ($prior === false) {
            self::q(
                $db,
                'INSERT INTO consumer_support_inquiry_posts(inquiry_id,sender_user_id,message_key,body_text) VALUES (?,?,?,?)',
                [(int)$detail['id'], $buyerId, $key, $text]
            );
            self::q($db, 'UPDATE consumer_support_inquiries SET state=\'submitted\', updated_at=UTC_TIMESTAMP() WHERE id=CAST(? AS UNSIGNED)', [$detail['id']]);
        }
        return self::detail($db, $buyerId, $publicId);
    }

    public static function listAll(PDO $db, int $page, int $size): array
    {
        if (!self::available($db)) {
            throw new DomainException('SUPPORT_DISABLED');
        }
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM consumer_support_inquiries')->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS id, i.public_id, i.inquiry_key, i.category_code, i.subject, i.state, i.order_public_id, i.created_at, i.updated_at,
                    CAST(i.buyer_id AS CHAR) AS buyer_id, u.public_id AS buyer_public_id
             FROM consumer_support_inquiries i
             JOIN users u ON u.id=i.buyer_id
             ORDER BY i.id DESC LIMIT '.$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'page' => $page, 'page_size' => $size, 'total' => $total];
    }

    public static function adminDetail(PDO $db, string $publicId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS id, i.public_id, i.inquiry_key, i.category_code, i.subject, i.body_text, i.order_public_id, i.state, i.created_at, i.updated_at,
                    CAST(i.buyer_id AS CHAR) AS buyer_id
             FROM consumer_support_inquiries i WHERE i.public_id=?',
            [$publicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        $row['posts'] = self::q(
            $db,
            'SELECT CAST(p.id AS CHAR) AS id, p.message_key, p.body_text, p.created_at, CAST(p.sender_user_id AS CHAR) AS sender_user_id
             FROM consumer_support_inquiry_posts p WHERE p.inquiry_id=CAST(? AS UNSIGNED) ORDER BY p.id',
            [$row['id']]
        )->fetchAll(PDO::FETCH_ASSOC);
        return $row;
    }

    public static function reply(PDO $db, int $actorId, string $publicId, array $body): array
    {
        $detail = self::adminDetail($db, $publicId);
        $text = isset($body['body_text']) && is_string($body['body_text']) ? trim($body['body_text']) : '';
        $key = isset($body['message_key']) && is_string($body['message_key']) ? $body['message_key'] : ('admin-'.bin2hex(random_bytes(8)));
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $key) || $text === '' || mb_strlen($text, 'UTF-8') > 2000) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $prior = self::q($db, 'SELECT id FROM consumer_support_inquiry_posts WHERE inquiry_id=CAST(? AS UNSIGNED) AND message_key=?', [$detail['id'], $key])->fetchColumn();
        if ($prior === false) {
            self::q(
                $db,
                'INSERT INTO consumer_support_inquiry_posts(inquiry_id,sender_user_id,message_key,body_text) VALUES (?,?,?,?)',
                [(int)$detail['id'], $actorId, $key, $text]
            );
            self::q($db, 'UPDATE consumer_support_inquiries SET state=\'replied\', updated_at=UTC_TIMESTAMP() WHERE id=CAST(? AS UNSIGNED)', [$detail['id']]);
        }
        return self::adminDetail($db, $publicId);
    }
}
