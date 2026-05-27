<?php

namespace app\common\service;

use think\facade\Db;

class OrderDomainService
{
    public function validateCreation(array $payload): void
    {
        if (empty($payload['pi_number'])) {
            throw new \InvalidArgumentException('PI 号码不能为空');
        }
        if (empty($payload['customer_name'])) {
            throw new \InvalidArgumentException('客户名称不能为空');
        }
        if (empty($payload['products']) || !is_array($payload['products'])) {
            throw new \InvalidArgumentException('至少需要一个产品');
        }
    }

    public function createOrder(array $payload, array $user): int
    {
        $now = date('Y-m-d H:i:s');
        return Db::table('orders')->insertGetId([
            'pi_number'           => $payload['pi_number'],
            'customer_id'         => $payload['customer_id'] ?? null,
            'customer_name'       => $payload['customer_name'],
            'status'              => 'in_progress',
            'initiator_id'        => $user['id'],
            'sales_owner_id'      => $payload['sales_owner_id'] ?? $user['id'],
            'currency'            => $payload['currency'] ?? 'CNY',
            'expected_delivery_at'=> $payload['expected_delivery_at'] ?? null,
            'requirement_text'    => $payload['requirement_text'] ?? null,
            'remark'              => $payload['remark'] ?? null,
            'attachment_count'    => !empty($payload['attachments']) ? count($payload['attachments']) : 0,
            'created_at'          => $now,
            'updated_at'          => $now,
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

    public function createInitialTasks(int $orderId, array $payload, array $user, TaskDomainService $taskDomain): void
    {
        $products = Db::table('order_products')->where('order_id', $orderId)->select()->toArray();
        $productPayloads = array_values($payload['products']);
        foreach ($products as $index => $product) {
            $productPayload = $productPayloads[$index] ?? [];
            $procurementPayload = [
                'supplier_type'    => $productPayload['supplier_type'] ?? null,
                'factory_owner_id' => $productPayload['factory_owner_id'] ?? null,
            ];
            $procurementExtra = [
                'supplier_id'     => $productPayload['supplier_id'] ?? null,
                'supplier_name'   => $productPayload['supplier_name'] ?? null,
                'purchase_price'  => $productPayload['purchase_price'] ?? null,
                'currency'        => $productPayload['currency'] ?? ($payload['currency'] ?? 'CNY'),
                'source_location' => $productPayload['source_location'] ?? ($payload['source_location'] ?? null),
            ];
            $procurementTaskId = $taskDomain->createTask([
                'order_id'         => $orderId,
                'order_product_id' => $product['id'],
                'type'             => 'procurement',
                'title'            => sprintf('采购任务-%s', $product['product_name']),
                'description'      => $product['requirements'] ?? '',
                'assigned_to'      => $productPayload['assignee_id'] ?? null,
                'created_by'       => $user['id'],
                'need_audit'       => 0,
                'status'           => 'pending',
                'due_at'           => $productPayload['delivery_date'] ?? ($payload['delivery_date'] ?? null),
                'payload'          => array_filter($procurementPayload, static fn($value) => !is_null($value)),
            ], array_merge($procurementExtra, [
                'purchase_status' => 'not_ordered',
            ]));

            if (($procurementPayload['supplier_type'] ?? 'external') === 'internal' && !empty($procurementPayload['factory_owner_id'])) {
                $taskDomain->createTask([
                    'order_id'         => $orderId,
                    'order_product_id' => $product['id'],
                    'parent_task_id'   => $procurementTaskId,
                    'type'             => 'factory_order',
                    'title'            => sprintf('工厂订单-%s', $product['product_name']),
                    'description'      => $productPayload['factory_instruction'] ?? '请同步工厂负责人跟进生产排期',
                    'assigned_to'      => $procurementPayload['factory_owner_id'],
                    'created_by'       => $user['id'],
                    'status'           => 'pending',
                    'start_at'         => $productPayload['production_start_at'] ?? null,
                    'due_at'           => $productPayload['production_due_at'] ?? null,
                    'payload'          => [
                        'source'              => 'auto_factory_task',
                        'procurement_task_id' => $procurementTaskId,
                        'supplier_type'       => $procurementPayload['supplier_type'],
                    ],
                ]);
            }
        }

        $workflow = $payload['workflow'] ?? [];
        $flowDefinition = $this->mergeWorkflow($this->defaultWorkflow(), $workflow);
        foreach ($flowDefinition as $taskDefinition) {
            $taskDomain->createTask([
                'order_id'    => $orderId,
                'type'        => $taskDefinition['type'],
                'title'       => $taskDefinition['title'],
                'description' => $taskDefinition['description'] ?? '',
                'assigned_to' => $taskDefinition['assigned_to'] ?? null,
                'start_at'    => $taskDefinition['start_at'] ?? null,
                'due_at'      => $taskDefinition['due_at'] ?? null,
                'status'      => 'pending',
                'need_audit'  => $taskDefinition['need_audit'] ?? 0,
                'created_by'  => $user['id'],
            ], $taskDefinition['extra'] ?? []);
        }
    }

    public function defaultWorkflow(): array
    {
        return [
            ['type' => 'nameplate', 'title' => '订单铭牌制作', 'need_audit' => 1],
            ['type' => 'machine_data', 'title' => '机器数据上传', 'need_audit' => 1],
            ['type' => 'acceptance', 'title' => '机器验收任务', 'need_audit' => 1],
            ['type' => 'packaging', 'title' => '打包及唛头', 'need_audit' => 0],
            ['type' => 'shipment', 'title' => '装柜发货', 'need_audit' => 1],
        ];
    }

    public function mergeWorkflow(array $defaultFlow, array $customWorkflow): array
    {
        $flowDefinition = $defaultFlow;
        if (!empty($customWorkflow) && is_array($customWorkflow)) {
            foreach ($customWorkflow as $taskDefinition) {
                if (!is_array($taskDefinition) || empty($taskDefinition['type'])) {
                    continue;
                }
                $type = $taskDefinition['type'];
                $index = null;
                foreach ($flowDefinition as $idx => $definition) {
                    if (($definition['type'] ?? null) === $type) {
                        $index = $idx;
                        break;
                    }
                }
                if ($index !== null) {
                    $flowDefinition[$index] = array_merge($flowDefinition[$index], $taskDefinition);
                } else {
                    $flowDefinition[] = $taskDefinition;
                }
            }
        }
        return $flowDefinition;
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

    public function updateOrder(int $orderId, array $data): void
    {
        $update = [
            'customer_name'       => $data['customer_name'] ?? null,
            'status'              => $data['status'] ?? null,
            'expected_delivery_at'=> $data['expected_delivery_at'] ?? null,
            'requirement_text'    => $data['requirement_text'] ?? null,
            'remark'              => $data['remark'] ?? null,
            'updated_at'          => date('Y-m-d H:i:s'),
        ];
        $update = array_filter($update, fn($value) => !is_null($value));
        if ($update) {
            Db::table('orders')->where('id', $orderId)->update($update);
        }
    }

    public function addCost(int $orderId, array $data, int $userId): void
    {
        if (empty($data['cost_scope']) || empty($data['category'])) {
            throw new \InvalidArgumentException('费用类型不完整');
        }
        Db::table('order_costs')->insert([
            'order_id'         => (int)$orderId,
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

    public function addDocument(int $orderId, string $docType, int $mediaId, int $userId): array
    {
        $order = Db::table('orders')->where('id', (int)$orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        $row = [
            'doc_type'    => $docType,
            'media_id'    => $mediaId,
            'uploaded_by' => $userId,
            'uploaded_at' => date('Y-m-d H:i:s'),
        ];
        $existing = Db::table('order_documents')
            ->where('order_id', (int)$orderId)
            ->where('doc_type', $docType)
            ->find();
        if ($existing) {
            Db::table('order_documents')->where('id', $existing['id'])->update($row);
        } else {
            $row['order_id'] = (int)$orderId;
            Db::table('order_documents')->insert($row);
        }
        $documents = Db::table('order_documents')
            ->where('order_id', (int)$orderId)
            ->select()
            ->toArray();
        return [
            'documents' => $documents,
            'document_summary' => $this->buildDocumentSummary($documents, $order['status'] ?? ''),
        ];
    }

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

    public function calculateProgress(array $tasks): float
    {
        $completed = array_sum(array_map(function ($task) {
            return $task['status'] === 'completed' ? 1 : 0;
        }, $tasks));
        return $tasks ? round($completed / count($tasks) * 100, 2) : 0;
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

    public function documentTypes(): array
    {
        return ['pi', 'commercial_invoice', 'customs_declaration', 'bill_of_lading', 'freight_invoice', 'payment_receipt'];
    }
}
