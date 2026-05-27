<?php

namespace app\common\service;

use think\facade\Db;

/**
 * 订单领域服务
 *
 * 职责：封装订单相关的核心业务规则，包括订单、产品、费用、文档的 CRUD
 * 以及订单状态刷新逻辑（从 TaskService 迁入 - 订单何时完成是订单领域的业务规则）。
 *
 * 严格边界：只操作订单相关的表（orders, order_products, order_costs, order_documents, departments, users, suppliers）。
 * 不跨域写入 tasks 表。
 */
class OrderDomainService
{
    /**
     * 创建订单（含产品）。返回新订单 ID。不含任务创建（任务由 AppService 编排）。
     */
    public function createOrder(array $payload, array $user): int
    {
        $now = date('Y-m-d H:i:s');
        return Db::transaction(function () use ($payload, $user, $now) {
            $orderId = Db::table('orders')->insertGetId([
                'pi_number'          => $payload['pi_number'],
                'customer_id'        => $payload['customer_id'] ?? null,
                'customer_name'      => $payload['customer_name'],
                'status'             => 'in_progress',
                'initiator_id'       => $user['id'],
                'sales_owner_id'     => $payload['sales_owner_id'] ?? $user['id'],
                'currency'           => $payload['currency'] ?? 'CNY',
                'expected_delivery_at'=> $payload['expected_delivery_at'] ?? null,
                'requirement_text'   => $payload['requirement_text'] ?? null,
                'remark'             => $payload['remark'] ?? null,
                'attachment_count'   => !empty($payload['attachments']) ? count($payload['attachments']) : 0,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
            $this->createProducts($orderId, $payload['products']);
            return $orderId;
        });
    }

    protected function createProducts(int $orderId, array $products): void
    {
        $rows = [];
        foreach ($products as $product) {
            $rows[] = [
                'order_id'      => $orderId,
                'product_name'  => $product['product_name'],
                'model'         => $product['model'] ?? null,
                'voltage'       => $product['voltage'] ?? null,
                'quantity'      => $product['quantity'] ?? 1,
                'unit_price'    => $product['unit_price'] ?? 0,
                'currency'      => $product['currency'] ?? 'CNY',
                'requirements'  => $product['requirements'] ?? null,
                'notes'         => $product['notes'] ?? null,
            ];
        }
        Db::table('order_products')->insertAll($rows);
    }

    /**
     * 更新订单基础字段（不含状态）。
     */
    public function updateOrderFields(int $orderId, array $fields): void
    {
        $update = array_filter($fields, fn($v) => !is_null($v));
        if ($update) {
            $update['updated_at'] = date('Y-m-d H:i:s');
            Db::table('orders')->where('id', $orderId)->update($update);
        }
    }

    /**
     * 更新订单状态。
     */
    public function updateOrderStatus(int $orderId, string $status): void
    {
        Db::table('orders')->where('id', $orderId)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 查询单个订单（含 initiator/sales_owner 用户名 JOIN）。
     */
    public function fetchOrderBase(int $orderId): ?array
    {
        return Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id')
            ->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->where('o.id', $orderId)
            ->find();
    }

    public function fetchProductsByOrder(int $orderId): array
    {
        return Db::table('order_products')->where('order_id', $orderId)->select()->toArray();
    }

    public function fetchCostsByOrder(int $orderId): array
    {
        return Db::table('order_costs')->where('order_id', $orderId)->select()->toArray();
    }

    public function fetchDocumentsByOrder(int $orderId): array
    {
        return Db::table('order_documents')->where('order_id', $orderId)->select()->toArray();
    }

    /**
     * 新增费用。
     */
    public function addCost(int $orderId, array $data, int $userId): void
    {
        Db::table('order_costs')->insert([
            'order_id'         => $orderId,
            'order_product_id' => $data['order_product_id'] ?? null,
            'cost_scope'       => $data['cost_scope'],
            'category'         => $data['category'],
            'amount'           => $data['amount'] ?? 0,
            'currency'         => $data['currency'] ?? 'CNY',
            'description'      => $data['description'] ?? null,
            'created_by'       => $userId,
            'created_at'       => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Upsert 文档（按 doc_type）。返回该订单的所有文档。
     */
    public function upsertDocument(int $orderId, string $docType, int $mediaId, int $userId): array
    {
        $row = [
            'doc_type'    => $docType,
            'media_id'    => $mediaId,
            'uploaded_by' => $userId,
            'uploaded_at' => date('Y-m-d H:i:s'),
        ];
        $existing = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->where('doc_type', $docType)
            ->find();
        if ($existing) {
            Db::table('order_documents')->where('id', $existing['id'])->update($row);
        } else {
            $row['order_id'] = $orderId;
            Db::table('order_documents')->insert($row);
        }
        return $this->fetchDocumentsByOrder($orderId);
    }

    /**
     * 批量插入文档（订单创建时使用）。
     */
    public function bulkInsertDocuments(int $orderId, array $attachments, int $userId): void
    {
        $rows = [];
        foreach ($attachments as $doc) {
            if (empty($doc['media_id']) || empty($doc['doc_type'])) {
                continue;
            }
            $rows[] = [
                'order_id'    => $orderId,
                'doc_type'    => $doc['doc_type'],
                'media_id'    => $doc['media_id'],
                'uploaded_by' => $userId,
                'uploaded_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($rows) {
            Db::table('order_documents')->insertAll($rows);
        }
    }

    /**
     * 文档上传状态汇总（从 Order Controller 迁入）。
     */
    public function documentTypes(): array
    {
        return ['pi', 'commercial_invoice', 'customs_declaration', 'bill_of_lading', 'freight_invoice', 'payment_receipt'];
    }

    public function buildDocumentSummary(array $documents, string $orderStatus = ''): array
    {
        $types = $this->documentTypes();
        $uploadedTypes = array_values(array_unique(array_filter(array_map(static function ($doc) {
            return (string)($doc['doc_type'] ?? '');
        }, $documents))));
        $uploadedCount = count($uploadedTypes);
        $totalRequired = count($types);
        $status = 'upload';
        $statusLabel = $uploadedCount > 0 ? '继续上传' : '待上传文件';
        if ($totalRequired > 0 && $uploadedCount >= $totalRequired) {
            $status = 'audit';
            $statusLabel = '待管理员审核';
        }
        if ($orderStatus === 'cancelled') {
            $status = 'reupload';
            $statusLabel = '审核驳回';
        }
        return [
            'required_total' => $totalRequired,
            'uploaded'       => $uploadedCount,
            'status'         => $status,
            'status_label'   => $statusLabel,
            'types'          => $uploadedTypes,
        ];
    }

    /**
     * 订单查看权限检查。
     */
    public function checkOrderPermission(array $order, array $user): bool
    {
        if (\user_belongs_to_admin_dept($user)) {
            return true;
        }
        return (int)$order['initiator_id'] === (int)$user['id'];
    }

    /**
     * 订单分页列表（从 Order Controller::index 迁入）。
     * 返回 ['items' => [...], 'meta' => ['page' => ..., 'page_size' => ..., 'total' => ...]]
     */
    public function queryOrderList(array $params, array $user): array
    {
        $page = isset($params['page']) ? (int)$params['page'] : 1;
        $pageSize = isset($params['page_size']) ? (int)$params['page_size'] : 15;
        $query = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id');

        if (!empty($params['status'])) {
            $query->where('o.status', $params['status']);
        }
        if (!empty($params['keyword'])) {
            $keyword = $params['keyword'];
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('o.pi_number', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }
        $salesOwnerId = $params['sales_owner_id'] ?? ($params['owner_id'] ?? null);
        if ($salesOwnerId) {
            $query->where('o.sales_owner_id', (int)$salesOwnerId);
        }
        if (!empty($params['initiator_id'])) {
            $query->where('o.initiator_id', (int)$params['initiator_id']);
        }
        if (!empty($params['sales_keyword'])) {
            $salesKeyword = $params['sales_keyword'];
            $query->where(function ($q) use ($salesKeyword) {
                $q->whereLike('su.name', "%{$salesKeyword}%")
                    ->whereOr('su.nickname', 'like', "%{$salesKeyword}%");
            });
        }
        if (!empty($params['start_date'])) {
            $query->where('o.created_at', '>=', "{$params['start_date']} 00:00:00");
        }
        if (!empty($params['end_date'])) {
            $query->where('o.created_at', '<=', "{$params['end_date']} 23:59:59");
        }
        if (!\user_belongs_to_admin_dept($user)) {
            $userId = (int)$user['id'];
            $query->where('o.initiator_id', $userId);
        }

        $countQuery = clone $query;
        $total = $countQuery->count();
        $list = $query->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->order('o.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $orderIds = array_column($list, 'id');
        $documentsByOrder = [];
        $productNames = [];
        if ($orderIds) {
            $documentRows = Db::table('order_documents')
                ->whereIn('order_id', $orderIds)
                ->select()
                ->toArray();
            foreach ($documentRows as $row) {
                $oid = (int)$row['order_id'];
                if (!isset($documentsByOrder[$oid])) {
                    $documentsByOrder[$oid] = [];
                }
                $documentsByOrder[$oid][] = $row;
            }
            $productRows = Db::table('order_products')
                ->whereIn('order_id', $orderIds)
                ->order('id asc')
                ->select()
                ->toArray();
            foreach ($productRows as $product) {
                $oid = (int)$product['order_id'];
                if (!isset($productNames[$oid])) {
                    $productNames[$oid] = $product['product_name'];
                }
            }
        }

        foreach ($list as &$item) {
            $oid = (int)$item['id'];
            $documents = $documentsByOrder[$oid] ?? [];
            $item['document_summary'] = $this->buildDocumentSummary($documents, $item['status'] ?? '');
            $item['product_name'] = $productNames[$oid] ?? null;
        }
        unset($item);

        return [
            'items' => $list,
            'meta'  => [
                'page'       => $page,
                'page_size'  => $pageSize,
                'total'      => $total,
            ],
        ];
    }

    /**
     * 根据未完成任务数刷新订单状态。
     * 从旧 TaskService 迁入 - 这是订单的业务规则，归属于 Order 领域。
     */
    public function refreshOrderStatus(?int $orderId): void
    {
        if (empty($orderId)) {
            return;
        }
        $unfinished = Db::table('tasks')
            ->where('order_id', $orderId)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->count();
        $newStatus = $unfinished > 0 ? 'in_progress' : 'completed';
        Db::table('orders')
            ->where('id', $orderId)
            ->update([
                'status'     => $newStatus,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }
}
