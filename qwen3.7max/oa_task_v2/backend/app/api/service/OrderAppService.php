<?php

namespace app\api\service;

use app\common\exception\ForbiddenException;
use app\common\exception\NotFoundException;
use app\common\exception\ValidationException;
use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;
use think\facade\Db;

/**
 * 订单应用服务
 *
 * 职责：编排订单相关的跨领域业务流程，包括：
 * - 订单创建（协调订单、产品、任务、文档的创建）
 * - 详情聚合（组合订单、任务、费用、文档信息）
 * - 列表查询
 *
 * 不包含核心业务规则，只负责流程编排。
 */
class OrderAppService
{
    protected OrderDomainService $orderDomain;
    protected TaskDomainService $taskDomain;

    public function __construct()
    {
        $this->orderDomain = new OrderDomainService();
        $this->taskDomain = new TaskDomainService($this->orderDomain);
    }

    /**
     * 创建订单（完整编排：校验→订单+产品→任务工作流→文档→返回详情）
     */
    public function createOrder(array $payload, array $user): array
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

        $orderId = Db::transaction(function () use ($payload, $user) {
            $orderId = $this->orderDomain->createOrder($payload, $user);

            // 为每个产品创建采购任务（+可选的工厂订单子任务）
            $products = $this->orderDomain->fetchProductsByOrder($orderId);
            $productPayloads = array_values($payload['products']);

            foreach ($products as $index => $product) {
                $pp = $productPayloads[$index] ?? [];

                $procurementPayload = [
                    'supplier_type'    => $pp['supplier_type'] ?? null,
                    'factory_owner_id' => $pp['factory_owner_id'] ?? null,
                ];
                $procurementExtra = [
                    'supplier_id'     => $pp['supplier_id'] ?? null,
                    'supplier_name'   => $pp['supplier_name'] ?? null,
                    'purchase_price'  => $pp['purchase_price'] ?? null,
                    'currency'        => $pp['currency'] ?? ($payload['currency'] ?? 'CNY'),
                    'source_location' => $pp['source_location'] ?? ($payload['source_location'] ?? null),
                    'purchase_status' => 'not_ordered',
                ];

                $procTaskId = $this->taskDomain->createTask([
                    'order_id'         => $orderId,
                    'order_product_id' => $product['id'],
                    'type'             => 'procurement',
                    'title'            => sprintf('采购任务-%s', $product['product_name']),
                    'description'      => $product['requirements'] ?? '',
                    'assigned_to'      => $pp['assignee_id'] ?? null,
                    'created_by'       => $user['id'],
                    'need_audit'       => 0,
                    'status'           => 'pending',
                    'due_at'           => $pp['delivery_date'] ?? ($payload['delivery_date'] ?? null),
                    'payload'          => array_filter($procurementPayload, static fn($v) => !is_null($v)),
                ], $procurementExtra);

                // 内部供应商 + 指定了工厂负责人 → 自动创建工厂订单子任务
                if (($procurementPayload['supplier_type'] ?? 'external') === 'internal'
                    && !empty($procurementPayload['factory_owner_id'])) {
                    $this->taskDomain->createTask([
                        'order_id'         => $orderId,
                        'order_product_id' => $product['id'],
                        'parent_task_id'   => $procTaskId,
                        'type'             => 'factory_order',
                        'title'            => sprintf('工厂订单-%s', $product['product_name']),
                        'description'      => $pp['factory_instruction'] ?? '请同步工厂负责人跟进生产排期',
                        'assigned_to'      => $procurementPayload['factory_owner_id'],
                        'created_by'       => $user['id'],
                        'status'           => 'pending',
                        'start_at'         => $pp['production_start_at'] ?? null,
                        'due_at'           => $pp['production_due_at'] ?? null,
                        'payload'          => [
                            'source'              => 'auto_factory_task',
                            'procurement_task_id' => $procTaskId,
                            'supplier_type'       => $procurementPayload['supplier_type'],
                        ],
                    ]);
                }
            }

            // 默认工作流任务
            $defaultFlow = [
                ['type' => 'nameplate',    'title' => '订单铭牌制作', 'need_audit' => 1],
                ['type' => 'machine_data', 'title' => '机器数据上传', 'need_audit' => 1],
                ['type' => 'acceptance',   'title' => '机器验收任务', 'need_audit' => 1],
                ['type' => 'packaging',    'title' => '打包及唛头',   'need_audit' => 0],
                ['type' => 'shipment',     'title' => '装柜发货',     'need_audit' => 1],
            ];
            $flowDefinition = $this->mergeWorkflow($defaultFlow, $payload['workflow'] ?? []);

            foreach ($flowDefinition as $def) {
                $this->taskDomain->createTask([
                    'order_id'    => $orderId,
                    'type'        => $def['type'],
                    'title'       => $def['title'],
                    'description' => $def['description'] ?? '',
                    'assigned_to' => $def['assigned_to'] ?? null,
                    'start_at'    => $def['start_at'] ?? null,
                    'due_at'      => $def['due_at'] ?? null,
                    'status'      => 'pending',
                    'need_audit'  => $def['need_audit'] ?? 0,
                    'created_by'  => $user['id'],
                ], $def['extra'] ?? []);
            }

            // 文档
            if (!empty($payload['attachments'])) {
                $this->orderDomain->bulkInsertDocuments($orderId, $payload['attachments'], $user['id']);
            }

            return $orderId;
        });

        return $this->getOrderDetail($orderId, $user);
    }

    /**
     * 获取订单完整详情（聚合所有子数据 + 权限 + 文档摘要）
     */
    public function getOrderDetail(int $orderId, array $user): array
    {
        $order = $this->orderDomain->fetchOrderBase($orderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $products  = $this->orderDomain->fetchProductsByOrder($orderId);
        $costs     = $this->orderDomain->fetchCostsByOrder($orderId);
        $documents = $this->orderDomain->fetchDocumentsByOrder($orderId);

        // 查询该订单下的所有任务（使用统一的 JOIN 查询）
        $taskRows = $this->taskDomain->queryWithJoins(
            ['order_id' => $orderId],
            []
        );
        $canSeeProcurement = \user_belongs_to_admin_dept($user);
        $tasks = $this->taskDomain->formatTaskList($taskRows, $canSeeProcurement);

        return [
            'order'     => $order,
            'products'  => $products,
            'tasks'     => $tasks,
            'costs'     => $costs,
            'documents' => $documents,
            'permissions' => [
                'can_view_procurement' => $canSeeProcurement,
            ],
            'document_summary' => $this->orderDomain->buildDocumentSummary(
                $documents,
                $order['status'] ?? ''
            ),
        ];
    }

    /**
     * 更新订单
     */
    public function updateOrder(int $orderId, array $data, array $user): array
    {
        $order = $this->orderDomain->fetchOrderBase($orderId);
        if (!$order) {
            throw new NotFoundException('订单不存在');
        }
        if (!$this->orderDomain->checkOrderPermission($order, $user)) {
            throw new ForbiddenException('暂无权限修改此订单');
        }

        $update = [
            'customer_name'       => $data['customer_name'] ?? null,
            'status'              => $data['status'] ?? null,
            'expected_delivery_at'=> $data['expected_delivery_at'] ?? null,
            'requirement_text'    => $data['requirement_text'] ?? null,
            'remark'              => $data['remark'] ?? null,
        ];

        $this->orderDomain->updateOrderFields($orderId, $update);

        return $this->getOrderDetail($orderId, $user);
    }

    /**
     * 添加费用
     */
    public function addCost(int $orderId, array $data, array $user): void
    {
        $order = $this->orderDomain->fetchOrderBase($orderId);
        if (!$order) {
            throw new NotFoundException('订单不存在');
        }
        if (!$this->orderDomain->checkOrderPermission($order, $user)) {
            throw new ForbiddenException('暂无权限添加费用');
        }
        if (empty($data['cost_scope']) || empty($data['category'])) {
            throw new ValidationException('费用类型不完整');
        }
        $this->orderDomain->addCost($orderId, $data, $user['id']);
    }

    /**
     * 添加文档（upsert by doc_type）
     */
    public function addDocument(int $orderId, array $data, array $user): array
    {
        $order = $this->orderDomain->fetchOrderBase($orderId);
        if (!$order) {
            throw new NotFoundException('订单不存在');
        }
        if (!$this->orderDomain->checkOrderPermission($order, $user)) {
            throw new ForbiddenException('暂无权限上传文档');
        }
        if (empty($data['doc_type']) || empty($data['media_id'])) {
            throw new ValidationException('请选择文件和类型');
        }

        $docType = (string)$data['doc_type'];
        $mediaId = (int)$data['media_id'];

        $documents = $this->orderDomain->upsertDocument($orderId, $docType, $mediaId, $user['id']);

        return [
            'documents'        => $documents,
            'document_summary' => $this->orderDomain->buildDocumentSummary($documents, $order['status'] ?? ''),
        ];
    }

    /**
     * 获取订单进度
     */
    public function getOrderProgress(int $orderId, array $user): array
    {
        $order = $this->orderDomain->fetchOrderBase($orderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        if (!$this->orderDomain->checkOrderPermission($order, $user)) {
            throw new \RuntimeException('暂无权限查看该订单');
        }

        $taskRows = $this->taskDomain->queryWithJoins(
            ['order_id' => $orderId],
            []
        );
        $isAdminDept = \user_belongs_to_admin_dept($user);
        $tasks = $this->taskDomain->formatTaskList($taskRows, $isAdminDept);

        $completed = array_sum(array_map(function ($task) {
            return $task['status'] === 'completed' ? 1 : 0;
        }, $tasks));
        $progress = $tasks ? round($completed / count($tasks) * 100, 2) : 0;

        return [
            'order_status' => $order['status'],
            'tasks'        => $tasks,
            'progress'     => $progress,
        ];
    }

    /**
     * 订单列表
     */
    public function getOrderList(array $params, array $user): array
    {
        return $this->orderDomain->queryOrderList($params, $user);
    }

    /**
     * 权限检查（委托给领域服务）
     */
    public function checkOrderPermission(array $order, array $user): bool
    {
        return $this->orderDomain->checkOrderPermission($order, $user);
    }

    /**
     * 合并自定义工作流定义
     */
    protected function mergeWorkflow(array $default, array $custom): array
    {
        if (empty($custom) || !is_array($custom)) {
            return $default;
        }
        foreach ($custom as $taskDef) {
            if (!is_array($taskDef) || empty($taskDef['type'])) {
                continue;
            }
            $found = false;
            foreach ($default as $idx => $d) {
                if (($d['type'] ?? null) === $taskDef['type']) {
                    $default[$idx] = array_merge($d, $taskDef);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $default[] = $taskDef;
            }
        }
        return $default;
    }
}
