<?php

namespace app\api\service;

use app\common\exception\BusinessException;
use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;
use think\facade\Db;

class OrderAppService
{
    protected OrderDomainService $orderDomain;
    protected TaskDomainService $taskDomain;

    public function __construct()
    {
        $this->orderDomain = new OrderDomainService();
        $this->taskDomain = new TaskDomainService();
    }

    public function create(array $payload, array $user): array
    {
        if (empty($payload['pi_number'])) {
            throw new BusinessException('PI 号码不能为空', 422);
        }
        if (empty($payload['customer_name'])) {
            throw new BusinessException('客户名称不能为空', 422);
        }
        if (empty($payload['products']) || !is_array($payload['products'])) {
            throw new BusinessException('至少需要一个产品', 422);
        }

        $orderId = Db::transaction(function () use ($payload, $user) {
            $orderId = $this->orderDomain->createOrder($payload, $user['id']);
            $this->orderDomain->createProducts($orderId, $payload['products']);
            $this->createInitialTasks($orderId, $payload, $user);

            if (!empty($payload['attachments'])) {
                $this->orderDomain->syncDocuments($orderId, $payload['attachments'], $user['id']);
            }

            return $orderId;
        });

        return $this->fetchDetail($orderId, $user);
    }

    public function fetchDetail(int $orderId, ?array $viewer = null): array
    {
        $order = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id')
            ->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->where('o.id', $orderId)
            ->find();
        if (!$order) {
            throw new BusinessException('订单不存在', 404);
        }
        $products = Db::table('order_products')->where('order_id', $orderId)->select()->toArray();
        $taskRows = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id')
            ->field([
                't.*',
                'o.pi_number as order_pi_number',
                'o.customer_name as order_customer_name',
                'au.name as assignee_name',
                'cu.name as creator_name',
                'tp.supplier_id',
                'tp.supplier_name',
                'tp.purchase_price',
                'tp.currency as procurement_currency',
                'tp.source_location',
                'tp.purchase_status',
                'tp.delivery_date',
            ])
            ->where('t.order_id', $orderId)
            ->order('t.id asc')
            ->select()
            ->toArray();
        $canSeeProcurement = $viewer ? \user_belongs_to_admin_dept($viewer) : true;
        $tasks = $this->taskDomain->formatTaskList($taskRows, $canSeeProcurement);
        $costs = Db::table('order_costs')->where('order_id', $orderId)->select()->toArray();
        $documents = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->select()
            ->toArray();

        return [
            'order'      => $order,
            'products'   => $products,
            'tasks'      => $tasks,
            'costs'      => $costs,
            'documents'  => $documents,
            'permissions'=> [
                'can_view_procurement' => $canSeeProcurement,
            ],
        ];
    }

    public function listOrders(array $filters, array $user, int $page, int $pageSize): array
    {
        $query = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id');

        if (!empty($filters['status'])) {
            $query->where('o.status', $filters['status']);
        }
        if (!empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('o.pi_number', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }
        if (!empty($filters['sales_owner_id'])) {
            $query->where('o.sales_owner_id', (int)$filters['sales_owner_id']);
        }
        if (!empty($filters['initiator_id'])) {
            $query->where('o.initiator_id', (int)$filters['initiator_id']);
        }
        if (!empty($filters['sales_keyword'])) {
            $salesKeyword = $filters['sales_keyword'];
            $query->where(function ($q) use ($salesKeyword) {
                $q->whereLike('su.name', "%{$salesKeyword}%")
                    ->whereOr('su.nickname', 'like', "%{$salesKeyword}%");
            });
        }
        if (!empty($filters['start_date'])) {
            $query->where('o.created_at', '>=', "{$filters['start_date']} 00:00:00");
        }
        if (!empty($filters['end_date'])) {
            $query->where('o.created_at', '<=', "{$filters['end_date']} 23:59:59");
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
                $orderId = (int)$row['order_id'];
                if (!isset($documentsByOrder[$orderId])) {
                    $documentsByOrder[$orderId] = [];
                }
                $documentsByOrder[$orderId][] = $row;
            }
            $productRows = Db::table('order_products')
                ->whereIn('order_id', $orderIds)
                ->order('id asc')
                ->select()
                ->toArray();
            foreach ($productRows as $product) {
                $orderId = (int)$product['order_id'];
                if (!isset($productNames[$orderId])) {
                    $productNames[$orderId] = $product['product_name'];
                }
            }
        }

        foreach ($list as &$item) {
            $orderId = (int)$item['id'];
            $documents = $documentsByOrder[$orderId] ?? [];
            $item['document_summary'] = $this->orderDomain->buildDocumentSummary($documents, $item['status'] ?? '');
            $item['product_name'] = $productNames[$orderId] ?? null;
        }
        unset($item);

        return [
            'items' => $list,
            'meta'  => [
                'page'      => $page,
                'page_size' => $pageSize,
                'total'     => $total,
            ],
        ];
    }

    public function getProgress(int $orderId, array $user): array
    {
        $detail = $this->fetchDetail($orderId, $user);
        $this->assertOrderPermission($detail['order'], $user);
        $tasks = $detail['tasks'];
        $completed = array_sum(array_map(function ($task) {
            return $task['status'] === 'completed' ? 1 : 0;
        }, $tasks));
        $progress = $tasks ? round($completed / count($tasks) * 100, 2) : 0;
        return [
            'order_status' => $detail['order']['status'],
            'tasks'        => $tasks,
            'progress'     => $progress,
        ];
    }

    public function updateOrder(int $orderId, array $data): void
    {
        $update = [
            'customer_name'        => $data['customer_name'] ?? null,
            'status'               => $data['status'] ?? null,
            'expected_delivery_at' => $data['expected_delivery_at'] ?? null,
            'requirement_text'     => $data['requirement_text'] ?? null,
            'remark'               => $data['remark'] ?? null,
        ];
        $update = array_filter($update, fn($value) => !is_null($value));
        if ($update) {
            $this->orderDomain->updateOrder($orderId, $update);
        }
    }

    public function addCost(int $orderId, array $data, array $user): void
    {
        if (empty($data['cost_scope']) || empty($data['category'])) {
            throw new BusinessException('费用类型不完整', 400);
        }
        $this->orderDomain->addCost($orderId, [
            'order_product_id' => $data['order_product_id'] ?? null,
            'cost_scope'       => $data['cost_scope'],
            'category'         => $data['category'],
            'amount'           => $data['amount'] ?? 0,
            'currency'         => $data['currency'] ?? 'CNY',
            'description'      => $data['description'] ?? null,
            'created_by'       => $user['id'],
        ]);
    }

    public function addDocument(int $orderId, array $data, array $user): array
    {
        $order = Db::table('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new BusinessException('订单不存在', 404);
        }
        if (empty($data['doc_type']) || empty($data['media_id'])) {
            throw new BusinessException('请选择文件和类型', 400);
        }
        $this->orderDomain->addOrUpdateDocument($orderId, (string)$data['doc_type'], $data['media_id'], $user['id']);
        $documents = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->select()
            ->toArray();
        return [
            'documents'        => $documents,
            'document_summary' => $this->orderDomain->buildDocumentSummary($documents, $order['status'] ?? ''),
        ];
    }

    public function buildDocumentSummary(array $documents, string $orderStatus = ''): array
    {
        return $this->orderDomain->buildDocumentSummary($documents, $orderStatus);
    }

    public function assertOrderPermission(array $order, array $user): void
    {
        if (\user_belongs_to_admin_dept($user)) {
            return;
        }
        $userId = (int)$user['id'];
        if ((int)$order['initiator_id'] === $userId) {
            return;
        }
        throw new BusinessException('暂无权限查看该订单', 403);
    }

    protected function createInitialTasks(int $orderId, array $payload, array $user): void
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
            $procurementTaskId = $this->taskDomain->createTask([
                'order_id'        => $orderId,
                'order_product_id'=> $product['id'],
                'type'            => 'procurement',
                'title'           => sprintf('采购任务-%s', $product['product_name']),
                'description'     => $product['requirements'] ?? '',
                'assigned_to'     => $productPayload['assignee_id'] ?? null,
                'created_by'      => $user['id'],
                'need_audit'      => 0,
                'status'          => 'pending',
                'due_at'          => $productPayload['delivery_date'] ?? ($payload['delivery_date'] ?? null),
                'payload'         => array_filter($procurementPayload, static fn($value) => !is_null($value)),
            ], array_merge($procurementExtra, [
                'purchase_status' => 'not_ordered',
            ]));

            if (($procurementPayload['supplier_type'] ?? 'external') === 'internal' && !empty($procurementPayload['factory_owner_id'])) {
                $this->taskDomain->createTask([
                    'order_id'        => $orderId,
                    'order_product_id'=> $product['id'],
                    'parent_task_id'  => $procurementTaskId,
                    'type'            => 'factory_order',
                    'title'           => sprintf('工厂订单-%s', $product['product_name']),
                    'description'     => $productPayload['factory_instruction'] ?? '请同步工厂负责人跟进生产排期',
                    'assigned_to'     => $procurementPayload['factory_owner_id'],
                    'created_by'      => $user['id'],
                    'status'          => 'pending',
                    'start_at'        => $productPayload['production_start_at'] ?? null,
                    'due_at'          => $productPayload['production_due_at'] ?? null,
                    'payload'         => [
                        'source'               => 'auto_factory_task',
                        'procurement_task_id'  => $procurementTaskId,
                        'supplier_type'        => $procurementPayload['supplier_type'],
                    ],
                ]);
            }
        }

        $workflow = $payload['workflow'] ?? [];
        $defaultFlow = [
            [
                'type'       => 'nameplate',
                'title'      => '订单铭牌制作',
                'need_audit' => 1,
            ],
            [
                'type'       => 'machine_data',
                'title'      => '机器数据上传',
                'need_audit' => 1,
            ],
            [
                'type'       => 'acceptance',
                'title'      => '机器验收任务',
                'need_audit' => 1,
            ],
            [
                'type'       => 'packaging',
                'title'      => '打包及唛头',
                'need_audit' => 0,
            ],
            [
                'type'       => 'shipment',
                'title'      => '装柜发货',
                'need_audit' => 1,
            ],
        ];
        $flowDefinition = $defaultFlow;
        if (!empty($workflow) && is_array($workflow)) {
            foreach ($workflow as $taskDefinition) {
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
        foreach ($flowDefinition as $taskDefinition) {
            $this->taskDomain->createTask([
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
}
