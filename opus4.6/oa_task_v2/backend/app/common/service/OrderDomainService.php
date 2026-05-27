<?php

namespace app\common\service;

use think\facade\Db;

class OrderDomainService
{
    public function createOrder(array $payload, int $userId): int
    {
        $now = date('Y-m-d H:i:s');
        return Db::table('orders')->insertGetId([
            'pi_number'            => $payload['pi_number'],
            'customer_id'          => $payload['customer_id'] ?? null,
            'customer_name'        => $payload['customer_name'],
            'status'               => 'in_progress',
            'initiator_id'         => $userId,
            'sales_owner_id'       => $payload['sales_owner_id'] ?? $userId,
            'currency'             => $payload['currency'] ?? 'CNY',
            'expected_delivery_at' => $payload['expected_delivery_at'] ?? null,
            'requirement_text'     => $payload['requirement_text'] ?? null,
            'remark'               => $payload['remark'] ?? null,
            'attachment_count'     => !empty($payload['attachments']) ? count($payload['attachments']) : 0,
            'created_at'           => $now,
            'updated_at'           => $now,
        ]);
    }

    public function createProducts(int $orderId, array $products): void
    {
        $rows = [];
        foreach ($products as $product) {
            $rows[] = [
                'order_id'     => $orderId,
                'product_name' => $product['product_name'],
                'model'        => $product['model'] ?? null,
                'voltage'      => $product['voltage'] ?? null,
                'quantity'     => $product['quantity'] ?? 1,
                'unit_price'   => $product['unit_price'] ?? 0,
                'currency'     => $product['currency'] ?? 'CNY',
                'requirements' => $product['requirements'] ?? null,
                'notes'        => $product['notes'] ?? null,
            ];
        }
        Db::table('order_products')->insertAll($rows);
    }

    public function syncDocuments(int $orderId, array $attachments, int $userId): void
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

    public function updateOrder(int $orderId, array $fields): void
    {
        $fields['updated_at'] = date('Y-m-d H:i:s');
        Db::table('orders')->where('id', $orderId)->update($fields);
    }

    public function addCost(int $orderId, array $row): void
    {
        $row['order_id'] = $orderId;
        $row['created_at'] = date('Y-m-d H:i:s');
        Db::table('order_costs')->insert($row);
    }

    public function addOrUpdateDocument(int $orderId, string $docType, int $mediaId, int $userId): void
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
    }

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
}
