<?php

namespace app\common\service;

/**
 * 订单领域服务 — 负责订单相关的核心业务规则
 *
 * 职责：
 * - 参数校验（创建订单的必填字段）
 * - 文档进度摘要计算
 * - 权限判定（用户是否可查看订单）
 * - 初始任务规格生成（产品采购 + 工作流任务定义）
 */
class OrderDomainService
{
    /**
     * 校验订单创建参数
     */
    public function validateCreatePayload(array $payload): void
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

    /**
     * 返回订单所需的全部文档类型
     */
    public function documentTypes(): array
    {
        return [
            'pi',
            'commercial_invoice',
            'customs_declaration',
            'bill_of_lading',
            'freight_invoice',
            'payment_receipt',
        ];
    }

    /**
     * 根据已上传文档计算文档进度摘要
     */
    public function buildDocumentSummary(array $documents, string $orderStatus = ''): array
    {
        $types = $this->documentTypes();
        $uploadedTypes = array_values(array_unique(array_filter(array_map(
            static function ($doc) {
                return (string)($doc['doc_type'] ?? '');
            },
            $documents
        ))));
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
     * 判断用户是否有权查看订单
     */
    public function canUserViewOrder(array $order, array $user): bool
    {
        if (\user_belongs_to_admin_dept($user)) {
            return true;
        }
        return (int)$order['initiator_id'] === (int)$user['id'];
    }

    /**
     * 根据订单产品和用户自定义工作流，生成初始任务规格列表
     *
     * 返回纯数据数组，每项包含 taskParams 和 extra，
     * 由应用服务逐条调用 TaskDomainService::createTask() 持久化。
     *
     * @param array $order          订单记录
     * @param array $products       已入库的产品记录（含自增 id）
     * @param array $payload        原始请求数据
     * @param array $user           当前用户
     * @return array 任务规格列表
     */
    public function generateInitialTaskSpecs(array $order, array $products, array $payload, array $user): array
    {
        $orderId = (int)$order['id'];
        $specs = [];

        $productPayloads = array_values($payload['products']);

        // ---- 每个产品生成采购任务（+ 可选的内部工厂任务）----
        foreach ($products as $index => $product) {
            $productPayload = $productPayloads[$index] ?? [];
            $supplierType = $productPayload['supplier_type'] ?? 'external';

            $procurementParams = [
                'order_id'         => $orderId,
                'order_product_id' => $product['id'],
                'type'             => 'procurement',
                'title'            => sprintf('采购任务-%s', $product['product_name']),
                'description'      => $product['requirements'] ?? '',
                'assigned_to'      => $productPayload['assignee_id'] ?? null,
                'created_by'       => $user['id'],
                'need_audit'       => 0,
                'status'           => 'pending',
                'due_at'           => $productPayload['delivery_date']
                    ?? ($payload['delivery_date'] ?? null),
                'payload'          => array_filter([
                    'supplier_type'    => $productPayload['supplier_type'] ?? null,
                    'factory_owner_id' => $productPayload['factory_owner_id'] ?? null,
                ], static fn($v) => !is_null($v)),
            ];
            $procurementExtra = [
                'supplier_id'     => $productPayload['supplier_id'] ?? null,
                'supplier_name'   => $productPayload['supplier_name'] ?? null,
                'purchase_price'  => $productPayload['purchase_price'] ?? null,
                'currency'        => $productPayload['currency']
                    ?? ($payload['currency'] ?? 'CNY'),
                'source_location' => $productPayload['source_location']
                    ?? ($payload['source_location'] ?? null),
                'purchase_status' => 'not_ordered',
            ];

            $specs[] = [
                'taskParams' => $procurementParams,
                'extra'      => $procurementExtra,
            ];

            // 内部供应商 → 自动追加工厂订单子任务
            if ($supplierType === 'internal'
                && !empty($productPayload['factory_owner_id'])
            ) {
                $specs[] = [
                    'taskParams' => [
                        'order_id'         => $orderId,
                        'order_product_id' => $product['id'],
                        'parent_task_id'   => null, // 应用服务在创建采购任务后回填
                        'type'             => 'factory_order',
                        'title'            => sprintf('工厂订单-%s', $product['product_name']),
                        'description'      => $productPayload['factory_instruction']
                            ?? '请同步工厂负责人跟进生产排期',
                        'assigned_to'      => $productPayload['factory_owner_id'],
                        'created_by'       => $user['id'],
                        'status'           => 'pending',
                        'start_at'         => $productPayload['production_start_at'] ?? null,
                        'due_at'           => $productPayload['production_due_at'] ?? null,
                        'payload'          => [
                            'source'              => 'auto_factory_task',
                            'procurement_task_id' => null, // 应用服务回填
                            'supplier_type'       => 'internal',
                        ],
                    ],
                    'extra' => [],
                    'link'  => [
                        'type'         => 'factory_of_procurement',
                        'productIndex' => $index,
                    ],
                ];
            }
        }

        // ---- 订单级工作流任务（铭牌、机器数据、验收、打包、发货 …）----
        $flowDefinition = $this->resolveWorkflowDefinition($payload['workflow'] ?? []);

        foreach ($flowDefinition as $taskDefinition) {
            $specs[] = [
                'taskParams' => [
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
                ],
                'extra' => $taskDefinition['extra'] ?? [],
            ];
        }

        return $specs;
    }

    /**
     * 合并默认工作流与用户自定义覆盖，返回最终任务定义列表
     */
    protected function resolveWorkflowDefinition(array $workflow): array
    {
        $defaultFlow = [
            ['type' => 'nameplate',     'title' => '订单铭牌制作',   'need_audit' => 1],
            ['type' => 'machine_data',  'title' => '机器数据上传',   'need_audit' => 1],
            ['type' => 'acceptance',    'title' => '机器验收任务',   'need_audit' => 1],
            ['type' => 'packaging',     'title' => '打包及唛头',     'need_audit' => 0],
            ['type' => 'shipment',      'title' => '装柜发货',       'need_audit' => 1],
        ];

        if (empty($workflow) || !is_array($workflow)) {
            return $defaultFlow;
        }

        foreach ($workflow as $taskDefinition) {
            if (!is_array($taskDefinition) || empty($taskDefinition['type'])) {
                continue;
            }
            $type = $taskDefinition['type'];
            $matched = false;
            foreach ($defaultFlow as $idx => $definition) {
                if (($definition['type'] ?? null) === $type) {
                    $defaultFlow[$idx] = array_merge($defaultFlow[$idx], $taskDefinition);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $defaultFlow[] = $taskDefinition;
            }
        }

        return $defaultFlow;
    }
}
