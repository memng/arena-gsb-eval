<?php

namespace app\api\service;

use app\common\service\TaskDomainService;
use think\facade\Db;

/**
 * 任务应用服务 — 负责任务用例的业务编排
 *
 * 职责：
 * - 列表查询（筛选条件拼装、分页、关联查询、数据格式化）
 * - 详情查询（单任务聚合 + 权限校验 + 附件 + 日志）
 * - 各操作入口的参数组装与跨服务调用编排
 *
 * 不含核心业务规则（状态流转、级联、日志等），
 * 这些委托给 TaskDomainService 完成。
 */
class TaskAppService
{
    protected TaskDomainService $domainService;

    public function __construct()
    {
        $this->domainService = new TaskDomainService();
    }

    /**
     * 任务列表查询
     */
    public function list(array $filters, array $user): array
    {
        $isAdminDept = \user_belongs_to_admin_dept($user);

        $query = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id');

        // ---- 精确筛选 ----
        if ($status = ($filters['status'] ?? null)) {
            $query->where('t.status', $status);
        }
        if ($type = ($filters['type'] ?? null)) {
            $query->where('t.type', $type);
        }
        if ($assigned = ($filters['assigned_to'] ?? null)) {
            $query->where('t.assigned_to', $assigned);
        }
        if ($orderId = ($filters['order_id'] ?? null)) {
            $query->where('t.order_id', $orderId);
        }
        if ($createdBy = ($filters['created_by'] ?? ($filters['initiator_id'] ?? null))) {
            $query->where('t.created_by', $createdBy);
        }
        if (array_key_exists('need_audit', $filters)) {
            $query->where('t.need_audit', (int)$filters['need_audit']);
        }

        // ---- 关键词搜索 ----
        if ($keyword = ($filters['keyword'] ?? null)) {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('t.title', "%{$keyword}%")
                    ->whereOr('t.description', 'like', "%{$keyword}%")
                    ->whereOr('o.pi_number', 'like', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }

        // ---- 日期范围 ----
        if ($createdFrom = ($filters['created_from'] ?? null)) {
            $query->where('t.created_at', '>=', "{$createdFrom} 00:00:00");
        }
        if ($createdTo = ($filters['created_to'] ?? null)) {
            $query->where('t.created_at', '<=', "{$createdTo} 23:59:59");
        }
        if ($dueFrom = ($filters['due_from'] ?? null)) {
            $query->where('t.due_at', '>=', "{$dueFrom} 00:00:00");
        }
        if ($dueTo = ($filters['due_to'] ?? null)) {
            $query->where('t.due_at', '<=', "{$dueTo} 23:59:59");
        }

        // ---- 分类快捷筛选 ----
        if ($category = ($filters['category'] ?? null)) {
            switch ($category) {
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

        // ---- 范围（我发起 / 我负责 / 待审核）----
        $scope = $filters['scope'] ?? null;
        if ($scope === 'initiated') {
            $query->where('t.created_by', $user['id']);
        } elseif ($scope === 'assigned') {
            $query->where('t.assigned_to', $user['id']);
        } elseif ($scope === 'review') {
            $query->where('t.need_audit', 1)
                ->where('t.status', 'waiting_audit');
        }

        // ---- 非管理员数据隔离 ----
        if (!$isAdminDept) {
            $query->where(function ($q) use ($user) {
                $q->where('t.created_by', $user['id'])
                    ->whereOr('t.assigned_to', $user['id'])
                    ->whereOr(function ($sub) use ($user) {
                        $sub->whereRaw(
                            '(o.initiator_id = ? OR o.sales_owner_id = ?)',
                            [$user['id'], $user['id']]
                        );
                    });
            });
        }

        $rows = $query->field([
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
            ->order('t.due_at', 'asc')
            ->order('t.id', 'desc')
            ->select()
            ->toArray();

        return $this->domainService->formatTaskList($rows, $isAdminDept);
    }

    /**
     * 任务详情（含日志、附件）
     *
     * @throws \RuntimeException 任务不存在
     * @throws \InvalidArgumentException 无权限
     */
    public function detail(int $taskId, array $user): array
    {
        $row = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id')
            ->field([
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
            ])
            ->where('t.id', $taskId)
            ->find();

        if (!$row) {
            throw new \RuntimeException('任务不存在');
        }

        $isAdminDept = \user_belongs_to_admin_dept($user);
        if (!$this->domainService->canViewTask($row, $user)) {
            throw new \InvalidArgumentException('暂无权限查看该任务');
        }

        $task = $this->domainService->formatTaskList([$row], $isAdminDept);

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

        $attachmentList = array_map(static function ($row) {
            $url = null;
            if (!empty($row['storage_path'])) {
                $path = ltrim($row['storage_path'], '/');
                $url = '/storage/' . $path;
            }
            return [
                'id'         => (int)$row['id'],
                'media_id'   => (int)$row['media_id'],
                'file_name'  => $row['file_name'],
                'file_type'  => $row['file_type'],
                'url'        => $url,
                'created_at' => $row['created_at'],
            ];
        }, $attachments);

        return [
            'task'        => $task[0],
            'logs'        => $logs,
            'attachments' => $attachmentList,
        ];
    }

    /**
     * 从前端请求创建任务
     */
    public function createFromRequest(array $data, array $user): int
    {
        $params = [
            'order_id'         => $data['order_id'] ?? null,
            'order_product_id' => $data['order_product_id'] ?? null,
            'type'             => $data['type'],
            'title'            => $data['title'],
            'description'      => $data['description'] ?? '',
            'assigned_to'      => $data['assigned_to'] ?? null,
            'start_at'         => $data['start_at'] ?? null,
            'due_at'           => $data['due_at'] ?? null,
            'need_audit'       => $data['need_audit'] ?? 0,
            'attachments'      => $data['attachments'] ?? [],
            'created_by'       => $user['id'],
            'payload'          => $data['payload'] ?? null,
        ];

        return $this->domainService->createTask($params, $data['extra'] ?? []);
    }

    /**
     * 更新任务状态（含评论、附件追加）
     */
    public function updateStatus(int $taskId, array $data, array $user): void
    {
        $changes = ['status' => $data['status']];

        if (!empty($data['completed_at'])) {
            $changes['completed_at'] = $data['completed_at'];
        } elseif ($data['status'] === 'completed') {
            $changes['completed_at'] = date('Y-m-d H:i:s');
        }
        if (!empty($data['due_at'])) {
            $changes['due_at'] = $data['due_at'];
        }
        if (!empty($data['start_at'])) {
            $changes['start_at'] = $data['start_at'];
        }

        // 评论写入日志（由应用服务编排，领域服务负责常规操作日志）
        if (!empty($data['comment'])) {
            Db::table('task_logs')->insert([
                'task_id'    => $taskId,
                'user_id'    => $user['id'],
                'action'     => 'comment',
                'message'    => $data['comment'],
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $this->domainService->updateTask($taskId, $changes, $user['id']);

        if (!empty($data['attachments'])) {
            $this->domainService->appendAttachments($taskId, $data['attachments']);
        }
    }

    /**
     * 更新采购任务信息
     *
     * 前置校验（存在性 / 类型 / 权限）由控制器完成，
     * 本方法仅负责数据组装与持久化编排。
     */
    public function updateProcurement(int $taskId, array $payload, array $user): array
    {
        // 组装采购数据
        $procurementPayload = array_filter([
            'supplier_id'     => $payload['supplier_id'] ?? null,
            'supplier_name'   => $payload['supplier_name'] ?? null,
            'purchase_price'  => $payload['purchase_price'] ?? null,
            'currency'        => $payload['currency'] ?? null,
            'delivery_date'   => $payload['delivery_date'] ?? null,
            'purchase_status' => $payload['purchase_status'] ?? null,
            'source_location' => $payload['source_location'] ?? null,
        ], static fn($value) => $value !== null && $value !== '');

        $this->domainService->updateProcurement($taskId, $procurementPayload);

        if (!empty($payload['status'])) {
            $this->domainService->updateTask($taskId, [
                'status' => $payload['status'],
            ], $user['id']);
        }

        return $this->detail($taskId, $user);
    }

    /**
     * 分配任务负责人
     *
     * @throws \RuntimeException 任务不存在
     * @throws \InvalidArgumentException 无分配权限 或 未指定负责人
     */
    public function assign(int $taskId, array $payload, array $user): array
    {
        $taskRow = Db::table('tasks')->where('id', $taskId)->find();
        if (!$taskRow) {
            throw new \RuntimeException('任务不存在');
        }

        $canAssign = (int)$taskRow['created_by'] === (int)$user['id']
            || \user_belongs_to_admin_dept($user);
        if (!$canAssign) {
            throw new \InvalidArgumentException('仅任务发起人或管理员可分配任务');
        }

        $assignedTo = isset($payload['assigned_to']) ? (int)$payload['assigned_to'] : 0;
        if ($assignedTo <= 0) {
            throw new \InvalidArgumentException('请选择分配的负责人');
        }

        $changes = ['assigned_to' => $assignedTo];

        if (!empty($payload['start_at'])) {
            $changes['start_at'] = $payload['start_at'];
        }
        if (($taskRow['status'] ?? '') === 'pending') {
            $changes['status'] = 'in_progress';
        }

        $logContext = [];
        $assigneeName = Db::table('users')->where('id', $assignedTo)->value('name');
        if ($assigneeName) {
            $logContext['assigned_to_name'] = $assigneeName;
        }

        $this->domainService->updateTask($taskId, $changes, $user['id'], $logContext);

        return $this->detail($taskId, $user);
    }
}
