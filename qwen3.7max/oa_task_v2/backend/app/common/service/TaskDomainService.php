<?php

namespace app\common\service;

use think\facade\Db;

/**
 * 任务领域服务
 *
 * 职责：封装任务相关的核心业务规则，包括任务、扩展字段、附件、日志的 CRUD，
 * 任务格式化、权限检查，以及工厂订单任务的自动创建。
 *
 * 边界规则：
 * - 不写 orders 表（订单状态刷新通过注入 OrderDomainService 实现）
 * - 不处理请求参数解析和响应构建
 */
class TaskDomainService
{
    protected $orderDomainService;

    public function __construct(OrderDomainService $orderDomainService)
    {
        $this->orderDomainService = $orderDomainService;
    }

    /**
     * 创建任务（含扩展字段、附件、日志）。
     * 自动触发所属订单的状态刷新。
     */
    public function createTask(array $data, array $extra = []): int
    {
        $now = date('Y-m-d H:i:s');
        $taskId = Db::table('tasks')->insertGetId([
            'order_id'        => $data['order_id'] ?? null,
            'order_product_id'=> $data['order_product_id'] ?? null,
            'parent_task_id'  => $data['parent_task_id'] ?? null,
            'type'            => $data['type'],
            'title'           => $data['title'],
            'description'     => $data['description'] ?? '',
            'assigned_to'     => $data['assigned_to'] ?? null,
            'created_by'      => $data['created_by'],
            'start_at'        => $data['start_at'] ?? null,
            'due_at'          => $data['due_at'] ?? null,
            'status'          => $data['status'] ?? 'pending',
            'need_audit'      => $data['need_audit'] ?? 0,
            'priority'        => $data['priority'] ?? 3,
            'payload'         => isset($data['payload']) ? json_encode($data['payload'], JSON_UNESCAPED_UNICODE) : null,
            'created_at'      => $data['created_at'] ?? $now,
            'updated_at'      => $data['updated_at'] ?? $now,
        ]);

        if (!empty($extra)) {
            $this->syncTaskExtensions($taskId, $data['type'], $extra);
        }

        if (!empty($data['attachments'])) {
            $this->syncAttachments($taskId, $data['attachments']);
        }

        $this->addTaskLog($taskId, $data['created_by'], 'created', $data['title']);

        if (!empty($data['order_id'])) {
            $this->orderDomainService->refreshOrderStatus((int)$data['order_id']);
        }

        return $taskId;
    }

    /**
     * 更新任务（含日志）。
     * 自动触发所属订单的状态刷新。
     * 返回 order_id（如果任务关联了订单）。
     */
    public function updateTask(int $taskId, array $changes, int $operatorId, array $logContext = []): ?int
    {
        $update = $changes;
        $update['updated_at'] = date('Y-m-d H:i:s');
        Db::table('tasks')->where('id', $taskId)->update($update);

        $logPayload = array_merge($changes, $logContext);
        $this->addTaskLog($taskId, $operatorId, 'updated', json_encode($logPayload, JSON_UNESCAPED_UNICODE));

        $orderId = Db::table('tasks')->where('id', $taskId)->value('order_id');
        if ($orderId) {
            $this->orderDomainService->refreshOrderStatus((int)$orderId);
        }

        return $orderId ? (int)$orderId : null;
    }

    /**
     * 更新采购信息（含自动创建工厂订单任务）。
     */
    public function updateProcurement(int $taskId, array $payload): void
    {
        $record = Db::table('task_procurements')->where('task_id', $taskId)->find();
        $update = [];
        $selectedSupplier = null;

        if (array_key_exists('supplier_id', $payload)) {
            $supplierId = $payload['supplier_id'] ? (int)$payload['supplier_id'] : null;
            $update['supplier_id'] = $supplierId;
            if ($supplierId) {
                $selectedSupplier = Db::table('suppliers')->where('id', $supplierId)->find();
                $update['supplier_name'] = $payload['supplier_name'] ?? ($selectedSupplier['name'] ?? null);
            } else {
                $update['supplier_name'] = $payload['supplier_name'] ?? null;
            }
        }
        if (array_key_exists('purchase_price', $payload)) {
            $price = $payload['purchase_price'];
            if ($price === '' || $price === null) {
                $update['purchase_price'] = null;
            } elseif (!is_numeric($price)) {
                throw new \InvalidArgumentException('采购价格格式不正确');
            } else {
                $update['purchase_price'] = round((float)$price, 2);
            }
        }
        if (array_key_exists('currency', $payload)) {
            $update['currency'] = $payload['currency'] ?: 'CNY';
        }
        if (array_key_exists('delivery_date', $payload)) {
            $update['delivery_date'] = $payload['delivery_date'] ?: null;
        }
        if (array_key_exists('purchase_status', $payload)) {
            $status = $payload['purchase_status'] ?: 'not_ordered';
            $allowed = ['not_ordered', 'ordered', 'arrived'];
            if (!in_array($status, $allowed, true)) {
                throw new \InvalidArgumentException('采购状态不正确');
            }
            $update['purchase_status'] = $status;
        }
        if (array_key_exists('source_location', $payload)) {
            $update['source_location'] = $payload['source_location'] ?: null;
        }

        if (empty($record)) {
            $update['task_id'] = $taskId;
            $update = array_merge([
                'supplier_id'     => null,
                'supplier_name'   => null,
                'purchase_status' => 'not_ordered',
                'currency'        => 'CNY',
                'is_confidential' => 1,
            ], $update);
            Db::table('task_procurements')->insert($update);
        } elseif (!empty($update)) {
            Db::table('task_procurements')->where('task_id', $taskId)->update($update);
        }

        // 检查是否需要创建工厂订单任务
        if (!$selectedSupplier) {
            $supplierId = Db::table('task_procurements')->where('task_id', $taskId)->value('supplier_id');
            if ($supplierId) {
                $selectedSupplier = Db::table('suppliers')->where('id', $supplierId)->find();
            }
        }
        if ($selectedSupplier && (int)($selectedSupplier['is_internal'] ?? 0) === 1 && !empty($selectedSupplier['factory_owner_id'])) {
            $this->ensureFactoryOrderTask($taskId, (int)$selectedSupplier['factory_owner_id']);
        }
    }

    /**
     * 追加附件。
     */
    public function appendAttachments(int $taskId, array $attachments): void
    {
        if (!$attachments) {
            return;
        }
        $this->syncAttachments($taskId, $attachments);
    }

    /**
     * 写入任务日志。
     */
    public function addTaskLog(int $taskId, int $userId, string $action, string $message = ''): void
    {
        Db::table('task_logs')->insert([
            'task_id'    => $taskId,
            'user_id'    => $userId,
            'action'     => $action,
            'message'    => $message,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 通用的 4 表 JOIN 查询。
     * - 单任务查询：filters['task_id']
     * - 按订单查询：filters['order_id']
     * - 列表查询：全部 filters + scope
     */
    public function queryWithJoins(array $filters, array $scope): array
    {
        $query = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id');

        $this->applyFilters($query, $filters, $scope);

        $fields = [
            't.*',
            'o.pi_number as order_pi_number',
            'o.customer_name as order_customer_name',
            'o.initiator_id as order_initiator_id',
            'o.sales_owner_id as order_sales_owner_id',
            'au.name as assignee_name',
            'cu.name as creator_name',
            'tp.supplier_id',
            'tp.supplier_name',
            'tp.purchase_price',
            'tp.currency as procurement_currency',
            'tp.source_location',
            'tp.purchase_status',
            'tp.delivery_date',
        ];

        if (empty($filters['task_id'])) {
            $query->order('t.due_at', 'asc')->order('t.id', 'desc');
        }

        return $query->field($fields)->select()->toArray();
    }

    /**
     * 查询单条任务详情（含日志、附件、扩展字段）。
     */
    public function fetchTaskDetail(int $taskId, array $user): ?array
    {
        $row = $this->queryWithJoins(['task_id' => $taskId], []);
        if (empty($row)) {
            return null;
        }
        $row = $row[0];

        $canSee = $this->checkTaskPermission($row, $user);
        if (!$canSee) {
            return null; // 权限不足时返回 null，由调用方决定如何处理
        }

        $isAdminDept = \user_belongs_to_admin_dept($user);
        $formatted = $this->formatTaskList([$row], $isAdminDept);

        $logs = Db::table('task_logs')
            ->where('task_id', $taskId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $attachments = Db::table('task_attachments')->alias('ta')
            ->leftJoin('media_assets ma', 'ma.id = ta.media_id')
            ->field([
                'ta.id',
                'ta.media_id',
                'ta.created_at',
                'ma.file_name',
                'ma.file_type',
                'ma.storage_path',
            ])
            ->where('ta.task_id', $taskId)
            ->order('ta.id', 'desc')
            ->select()
            ->toArray();

        $attachmentList = array_map(function ($a) {
            $url = null;
            if (!empty($a['storage_path'])) {
                $path = ltrim($a['storage_path'], '/');
                $url = '/storage/' . $path;
            }
            return [
                'id'         => (int)$a['id'],
                'media_id'   => (int)$a['media_id'],
                'file_name'  => $a['file_name'],
                'file_type'  => $a['file_type'],
                'url'        => $url,
                'created_at' => $a['created_at'],
            ];
        }, $attachments);

        return [
            'task'        => $formatted[0] ?? [],
            'logs'        => $logs,
            'attachments' => $attachmentList,
        ];
    }

    /**
     * 格式化任务列表（供展示）。
     */
    public function formatTaskList(array $rows, bool $canSeeProcurement = false): array
    {
        $statusMap = [
            'pending'       => '待开始',
            'in_progress'   => '进行中',
            'waiting_audit' => '待审核',
            'rejected'      => '已驳回',
            'completed'     => '已完成',
            'cancelled'     => '已取消',
        ];
        $typeMap = [
            'procurement'   => '采购任务',
            'nameplate'     => '铭牌制作',
            'machine_data'  => '机器数据',
            'acceptance'    => '机器验收',
            'packaging'     => '打包唛头',
            'shipment'      => '装柜发货',
            'inspection'    => '客户验厂',
            'temporary'     => '临时任务',
            'factory_order' => '工厂订单',
            'fee'           => '费用',
            'document'      => '资料',
            'announcement'  => '公告',
            'other'         => '其他任务',
        ];

        return array_map(function ($row) use ($statusMap, $typeMap, $canSeeProcurement) {
            $payload = [];
            if (!empty($row['payload'])) {
                $decoded = json_decode($row['payload'], true);
                $payload = is_array($decoded) ? $decoded : [];
            }

            $orderId = isset($row['order_id']) ? (int)$row['order_id'] : null;
            $orderProductId = isset($row['order_product_id']) ? (int)$row['order_product_id'] : null;
            $parentTaskId = isset($row['parent_task_id']) ? (int)$row['parent_task_id'] : null;

            $task = [
                'id'               => (int)$row['id'],
                'order_id'         => $orderId,
                'order_product_id' => $orderProductId,
                'parent_task_id'   => $parentTaskId,
                'type'             => $row['type'],
                'title'            => $row['title'],
                'description'      => $row['description'],
                'assigned_to'      => $row['assigned_to'],
                'assignee_name'    => $row['assignee_name'] ?? null,
                'created_by'       => $row['created_by'],
                'creator_name'     => $row['creator_name'] ?? null,
                'start_at'         => $row['start_at'],
                'due_at'           => $row['due_at'],
                'completed_at'     => $row['completed_at'],
                'status'           => $row['status'],
                'need_audit'       => (int)($row['need_audit'] ?? 0),
                'priority'         => (int)($row['priority'] ?? 3),
                'payload'          => $payload,
                'status_label'     => $statusMap[$row['status']] ?? $row['status'],
                'type_label'       => $typeMap[$row['type']] ?? $row['type'],
                'pi_number'        => $row['order_pi_number'] ?? null,
                'customer_name'    => $row['order_customer_name'] ?? null,
                'created_at'       => $row['created_at'],
                'updated_at'       => $row['updated_at'],
                'order'            => $orderId ? [
                    'id'            => $orderId,
                    'pi_number'     => $row['order_pi_number'] ?? null,
                    'customer_name' => $row['order_customer_name'] ?? null,
                ] : null,
            ];

            if (!empty($row['due_at'])) {
                $task['deadline'] = $row['due_at'];
            }

            if ($row['type'] === 'procurement') {
                $procurement = [
                    'supplier_id'     => $row['supplier_id'] ?? null,
                    'supplier_name'   => $row['supplier_name'] ?? null,
                    'purchase_price'  => $row['purchase_price'] ?? null,
                    'currency'        => $row['procurement_currency'] ?? null,
                    'source_location' => $row['source_location'] ?? null,
                    'purchase_status' => $row['purchase_status'] ?? null,
                    'delivery_date'   => $row['delivery_date'] ?? null,
                ];
                $hasSensitive = ($procurement['supplier_name'] ?? null) || ($procurement['purchase_price'] !== null);
                if ($canSeeProcurement) {
                    $task['procurement']        = $procurement;
                    $task['procurement_hidden'] = false;
                } else {
                    $task['procurement_hidden'] = (bool)$hasSensitive;
                }
            }

            return $task;
        }, $rows);
    }

    /**
     * 任务查看权限检查。
     */
    public function checkTaskPermission(array $taskRow, array $user): bool
    {
        if (\user_belongs_to_admin_dept($user)) {
            return true;
        }
        $userId = (int)$user['id'];
        if ((int)$taskRow['created_by'] === $userId || (int)($taskRow['assigned_to'] ?? 0) === $userId) {
            return true;
        }
        // 订单的发起人或 sales owner 也可查看
        if (!empty($taskRow['order_initiator_id']) && (int)$taskRow['order_initiator_id'] === $userId) {
            return true;
        }
        if (!empty($taskRow['order_sales_owner_id']) && (int)$taskRow['order_sales_owner_id'] === $userId) {
            return true;
        }
        return false;
    }

    /**
     * 查找任务原始行（含 JOIN 字段），不做格式化和权限检查。
     * 用于上层先判断存在性和权限，再决定是否格式化。
     */
    public function findTaskRow(int $taskId): ?array
    {
        $rows = $this->queryWithJoins(['task_id' => $taskId], []);
        return $rows[0] ?? null;
    }

    /**
     * 根据用户 ID 获取用户名。
     */
    public function getUserNameById(int $userId): ?string
    {
        return Db::table('users')->where('id', $userId)->value('name');
    }

    /**
     * 自动创建工厂订单任务（当供应商为内部且指定了 factory owner）。
     */
    protected function ensureFactoryOrderTask(int $procurementTaskId, int $factoryOwnerId): void
    {
        if ($factoryOwnerId <= 0) {
            return;
        }

        $existing = Db::table('tasks')
            ->where('parent_task_id', $procurementTaskId)
            ->where('type', 'factory_order')
            ->find();

        if ($existing) {
            if ((int)($existing['assigned_to'] ?? 0) !== $factoryOwnerId) {
                Db::table('tasks')
                    ->where('id', $existing['id'])
                    ->update(['assigned_to' => $factoryOwnerId, 'updated_at' => date('Y-m-d H:i:s')]);
            }
            return;
        }

        $procTask = Db::table('tasks')->where('id', $procurementTaskId)->find();
        if (!$procTask) {
            return;
        }

        $productName = null;
        if (!empty($procTask['order_product_id'])) {
            $productName = Db::table('order_products')->where('id', $procTask['order_product_id'])->value('product_name');
        }

        $title = '工厂订单';
        if ($productName) {
            $title .= '-' . $productName;
        }

        $this->createTask([
            'order_id'        => $procTask['order_id'],
            'order_product_id'=> $procTask['order_product_id'],
            'parent_task_id'  => $procurementTaskId,
            'type'            => 'factory_order',
            'title'           => $title,
            'description'     => '系统根据供应商信息自动创建，请跟进生产排期。',
            'assigned_to'     => $factoryOwnerId,
            'created_by'      => $procTask['created_by'],
            'status'          => 'pending',
            'payload'         => [
                'source'              => 'auto_factory_task',
                'procurement_task_id' => $procurementTaskId,
                'supplier_type'       => 'internal',
            ],
        ]);
    }

    /**
     * 同步任务扩展字段表。
     */
    protected function syncTaskExtensions(int $taskId, string $type, array $extra): void
    {
        switch ($type) {
            case 'procurement':
                Db::table('task_procurements')->insert([
                    'task_id'         => $taskId,
                    'supplier_id'     => $extra['supplier_id'] ?? null,
                    'supplier_name'   => $extra['supplier_name'] ?? null,
                    'purchase_status' => $extra['purchase_status'] ?? 'not_ordered',
                    'purchase_date'   => $extra['purchase_date'] ?? null,
                    'delivery_date'   => $extra['delivery_date'] ?? null,
                    'source_location' => $extra['source_location'] ?? null,
                    'purchase_price'  => $extra['purchase_price'] ?? null,
                    'currency'        => $extra['currency'] ?? 'CNY',
                    'is_confidential' => $extra['is_confidential'] ?? 1,
                ]);
                break;
            case 'nameplate':
                Db::table('task_nameplates')->insert([
                    'task_id'          => $taskId,
                    'template_version' => $extra['template_version'] ?? null,
                    'requirement'      => $extra['requirement'] ?? null,
                ]);
                break;
            case 'machine_data':
                Db::table('task_machine_data')->insert([
                    'task_id'     => $taskId,
                    'requirement' => $extra['requirement'] ?? null,
                ]);
                break;
            case 'acceptance':
                Db::table('task_acceptances')->insert([
                    'task_id'     => $taskId,
                    'requirement' => $extra['requirement'] ?? null,
                ]);
                break;
            case 'packaging':
                Db::table('task_packaging')->insert([
                    'task_id'     => $taskId,
                    'requirement' => $extra['requirement'] ?? null,
                    'reviewer_id' => $extra['reviewer_id'] ?? null,
                ]);
                break;
            case 'shipment':
                Db::table('task_shipments')->insert([
                    'task_id'      => $taskId,
                    'requirement'  => $extra['requirement'] ?? null,
                    'container_no' => $extra['container_no'] ?? null,
                    'seal_no'      => $extra['seal_no'] ?? null,
                ]);
                break;
            default:
                break;
        }
    }

    /**
     * 批量创建附件记录。
     */
    protected function syncAttachments(int $taskId, array $attachments): void
    {
        $rows = [];
        foreach ($attachments as $attachmentId) {
            $rows[] = [
                'task_id'    => $taskId,
                'media_id'   => $attachmentId,
                'created_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($rows) {
            Db::table('task_attachments')->insertAll($rows);
        }
    }

    /**
     * 应用查询过滤条件。
     */
    protected function applyFilters($query, array $filters, array $scope): void
    {
        // 精确匹配
        if (!empty($filters['task_id'])) {
            $query->where('t.id', $filters['task_id']);
        }
        if (!empty($filters['order_id'])) {
            $query->where('t.order_id', $filters['order_id']);
        }
        if (!empty($filters['status'])) {
            $query->where('t.status', $filters['status']);
        }
        if (!empty($filters['type'])) {
            $query->where('t.type', $filters['type']);
        }
        if (!empty($filters['assigned_to'])) {
            $query->where('t.assigned_to', $filters['assigned_to']);
        }
        if (!empty($filters['created_by'])) {
            $query->where('t.created_by', $filters['created_by']);
        }
        if (!empty($filters['keyword'])) {
            $kw = $filters['keyword'];
            $query->where(function ($q) use ($kw) {
                $q->whereLike('t.title', "%{$kw}%")
                   ->whereOr('t.description', 'like', "%{$kw}%")
                   ->whereOr('o.pi_number', 'like', "%{$kw}%")
                   ->whereOr('o.customer_name', 'like', "%{$kw}%");
            });
        }
        if (isset($filters['need_audit'])) {
            $query->where('t.need_audit', (int)$filters['need_audit']);
        }
        if (!empty($filters['created_from'])) {
            $query->where('t.created_at', '>=', "{$filters['created_from']} 00:00:00");
        }
        if (!empty($filters['created_to'])) {
            $query->where('t.created_at', '<=', "{$filters['created_to']} 23:59:59");
        }
        if (!empty($filters['due_from'])) {
            $query->where('t.due_at', '>=', "{$filters['due_from']} 00:00:00");
        }
        if (!empty($filters['due_to'])) {
            $query->where('t.due_at', '<=', "{$filters['due_to']} 23:59:59");
        }
        if (!empty($filters['category'])) {
            switch ($filters['category']) {
                case 'order':
                    $query->whereNotNull('t.order_id');
                    break;
                case 'inspection':
                    $query->where('t.type', 'inspection');
                    break;
                case 'temporary':
                    $query->where('t.type', 'temporary');
                    break;
                case 'factory':
                    $query->where('t.type', 'factory_order');
                    break;
            }
        }

        // scope 过滤（用户相关）
        if (!empty($scope['type']) && !empty($scope['user_id'])) {
            switch ($scope['type']) {
                case 'initiated':
                    $query->where('t.created_by', $scope['user_id']);
                    break;
                case 'assigned':
                    $query->where('t.assigned_to', $scope['user_id']);
                    break;
                case 'review':
                    $query->where('t.need_audit', 1)->where('t.status', 'waiting_audit');
                    break;
            }
        }

        // visibility 过滤（非管理员只能看相关任务）
        if (!empty($scope['restrict_to_user'])) {
            $uid = (int)$scope['restrict_to_user'];
            $query->where(function ($q) use ($uid) {
                $q->where('t.created_by', $uid)
                  ->whereOr('t.assigned_to', $uid)
                  ->whereOr(function ($sub) use ($uid) {
                      $sub->whereRaw('(o.initiator_id = ? OR o.sales_owner_id = ?)', [$uid, $uid]);
                  });
            });
        }
    }
}
