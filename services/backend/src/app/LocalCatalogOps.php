<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

/** Local 8181 helpers: transfer accepted drafts, create unpublished products, prepare sale stock. */
final class LocalCatalogOps
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    private static function id(mixed $v): string
    {
        if (!is_string($v) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $v) || (strlen($v) === 20 && strcmp($v, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return $v;
    }

    public static function admitApprovedMerchant(PDO $db, string $merchantId): void
    {
        $ownerRole = self::q($db, "SELECT id FROM roles WHERE scope='merchant' AND code='merchant-owner'")->fetchColumn();
        if ($ownerRole === false) {
            self::q($db, "INSERT INTO roles(code,scope) VALUES ('merchant-owner','merchant')");
            $ownerRole = $db->lastInsertId();
        }
        $applicant = self::q($db, 'SELECT CAST(applicant_user_id AS CHAR) FROM merchant_onboarding_requests WHERE merchant_id=? AND review_status=\'approved\' ORDER BY id DESC LIMIT 1', [$merchantId])->fetchColumn();
        if (is_string($applicant) && $applicant !== '') {
            $exists = self::q($db, 'SELECT 1 FROM merchant_members WHERE merchant_id=? AND user_id=? AND role_id=?', [$merchantId, $applicant, $ownerRole])->fetchColumn();
            if ($exists === false) {
                self::q($db, 'INSERT INTO merchant_members(merchant_id,user_id,role_id) VALUES (?,?,?)', [$merchantId, $applicant, $ownerRole]);
            }
        }
        if (self::q($db, 'SELECT id FROM stores WHERE merchant_id=? LIMIT 1', [$merchantId])->fetchColumn() === false) {
            $name = (string) self::q($db, 'SELECT name FROM merchants WHERE id=?', [$merchantId])->fetchColumn();
            self::q($db, 'INSERT INTO stores(merchant_id,name,status) VALUES (?,?,1)', [$merchantId, $name.'-中心店']);
        }
        // Products use platform categories only; merchant shop categories are unused.
    }

    public static function transfer(PDO $db, string $sessionHash, string $merchant, string $candidate, string $revision): array
    {
        require_once __DIR__.'/MerchantCatalogDraftTransfer.php';
        $policy = static fn (array $v): bool => ($v['merchant_id'] ?? null) === $merchant
            && ($v['candidate_id'] ?? null) === $candidate
            && ($v['revision'] ?? null) === $revision;
        return MerchantCatalogDraftTransfer::transfer($db, $sessionHash, $merchant, $candidate, $revision, $policy);
    }

    public static function createFromDraft(PDO $db, string $actor, string $sessionHash, string $merchantPublic, string $draft, string $revision): array
    {
        require_once __DIR__.'/CatalogProductCreation.php';
        require_once __DIR__.'/CatalogCreationReceiptIssuer.php';
        $merchant = self::q($db, 'SELECT CAST(id AS CHAR) FROM merchants WHERE public_id=? AND status=1', [$merchantPublic])->fetchColumn();
        if (!is_string($merchant)) {
            throw new DomainException('NOT_FOUND');
        }
        $db->beginTransaction();
        try {
            $scope = CatalogProductCreation::inspect($db, $merchant, $draft, $revision);
            $key = bin2hex(random_bytes(16));
            $issued = CatalogCreationReceiptIssuer::issue($db, $sessionHash, $merchant, $draft, $revision, $scope['fingerprint'], $key, static fn (array $v): bool => ($v['merchant_id'] ?? null) === $merchant && ($v['draft_id'] ?? null) === $draft);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $created = CatalogProductCreation::execute($db, $actor, $merchant, $draft, $revision, $scope['fingerprint'], $key, $issued['receipt_ref'], $sessionHash);
        self::prepareSale($db, $merchant, $created['product_id'], '20');
        return $created + ['sale_prepared' => true, 'publication_allowed' => false];
    }

    public static function prepareSale(PDO $db, string $merchant, string $product, string $quantity): array
    {
        self::id($merchant);
        self::id($product);
        if (!preg_match('/\A[1-9][0-9]{0,6}\z/D', $quantity)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $store = self::q($db, 'SELECT CAST(id AS CHAR) FROM stores WHERE merchant_id=? AND status=1 AND closed_at IS NULL ORDER BY id LIMIT 1 FOR UPDATE', [$merchant])->fetchColumn();
            if (!is_string($store)) {
                throw new DomainException('SALE_NOT_READY');
            }
            $skus = self::q($db, 'SELECT CAST(id AS CHAR) FROM product_skus WHERE merchant_id=? AND product_id=? AND archived_at IS NULL FOR UPDATE', [$merchant, $product])->fetchAll(PDO::FETCH_COLUMN);
            if ($skus === []) {
                throw new DomainException('NOT_FOUND');
            }
            foreach ($skus as $sku) {
                self::q($db, 'UPDATE product_skus SET sale_status=1,updated_at=UTC_TIMESTAMP() WHERE merchant_id=? AND id=?', [$merchant, $sku]);
                $row = self::q($db, 'SELECT quantity FROM inventory WHERE merchant_id=? AND store_id=? AND sku_id=? FOR UPDATE', [$merchant, $store, $sku])->fetchColumn();
                if ($row === false) {
                    self::q($db, 'INSERT INTO inventory(merchant_id,store_id,sku_id,quantity,reserved_quantity) VALUES (?,?,?,?,0)', [$merchant, $store, $sku, $quantity]);
                } elseif ((int) $row < (int) $quantity) {
                    self::q($db, 'UPDATE inventory SET quantity=? WHERE merchant_id=? AND store_id=? AND sku_id=?', [$quantity, $merchant, $store, $sku]);
                }
            }
            if ($own) {
                $db->commit();
            }
            return ['product_id' => $product, 'store_id' => $store, 'sku_count' => (string) count($skus), 'quantity' => $quantity];
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
