<?php

namespace app\api\service;

use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;
use think\facade\Db;

class TaskAppService
{
    protected TaskDomainService $taskDomain;
    protected OrderDomainService $orderDomain;

    public function __construct()
    {
        $this->taskDomain = new TaskDomainService();
        $this->orderDomain = new OrderDomainService();
    }

    public function listTasks(array $filters, array $user): array
    {
        $isAdminDept = \user_belongs_to_admin_dept($user);
        $query = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id');

        if (!empty($filters['status'])) {
            $query->where('t.status', $filters['status']);
        }
        if (!empty($filters['type'])) {
            $query->where('t.type', $filters['type']);
        }
        if (!empty($filters['assigned_to'])) {
            $query->where('t.assigned_to', $filters['assigned_to']);
        }
        if (!empty($filters['order_id'])) {
            $query->where('t.order_id', $filters['order_id']);
        }
        if (!empty($filters['created_by'])) {
            $query->where('t.created_by', $filters['created_by']);
        }
        if (!empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('t.title', "%{$keyword}%")
                    ->whereOr('t.description', 'like', "%{$keyword}%")
                    ->whereOr('o.pi_number', 'like', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }
        if (isset($filters['need_audit']) && $filters['need_audit'] !== null && $filters['need_audit'] !== '') {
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

        $scope = $filters['scope'] ?? null;
        if ($scope === 'initiated') {
            $query->where('t.created_by', $user['id']);
        } elseif ($scope === 'assigned') {
            $query->where('t.assigned_to', $user['id']);
        } elseif ($scope === 'review') {
            $query->where('t.need_audit', 1)
                ->where('t.status', 'waiting_audit');
        }

        if (!$isAdminDept) {
            $query->where(function ($q) use ($user) {
                $q->where('t.created_by', $user['id'])
                    ->whereOr('t.assigned_to', $user['id'])
                    ->whereOr(function ($sub) use ($user) {
                        $sub->whereRaw('(o.initiator_id = ? OR o.sales_owner_id = ?)', [$user['id'], $user['id']]);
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

        $tasks = $this->taskDomain->formatTaskList($rows, $isAdminDept);

        return ['items' => $tasks];
    }

    public function createTask(array $data, int $userId): int
    {
        if (empty($data['title']) || empty($data['type'])) {
            throw new \InvalidArgumentException('任务标题或类型不能为空');
        }
        $payload = [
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
            'created_by'       => $userId,
            'payload'          => $data['payload'] ?? null,
        ];
        $taskId = $this->taskDomain->createTask($payload, $data['extra'] ?? []);
        $this->refreshStatusForTaskOrder($taskId);
        return $taskId;
    }

    public function updateTaskStatus(int $taskId, array $data, array $user): void
    {
        $row = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->field([
                't.*',
                'o.initiator_id as order_initiator_id',
                'o.sales_owner_id as order_sales_owner_id',
            ])
            ->where('t.id', $taskId)
            ->find();
        if (!$row) {
            throw new \RuntimeException('任务不存在');
        }
        if (!$this->canViewTask($row, $user)) {
            throw new \DomainException('暂无权限操作该任务');
        }
        if (empty($data['status'])) {
            throw new \InvalidArgumentException('状态不能为空');
        }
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
        if (!empty($data['comment'])) {
            $this->taskDomain->addLog($taskId, (int)$user['id'], 'comment', $data['comment']);
        }

        $this->taskDomain->updateTask($taskId, $changes, (int)$user['id']);

        if (!empty($data['attachments'])) {
            $this->taskDomain->appendAttachments($taskId, $data['attachments']);
        }

        $this->refreshStatusForTaskOrder($taskId);
    }

    public function updateProcurement(int $taskId, array $data, array $user): array
    {
        $row = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->field([
                't.*',
                'o.initiator_id as order_initiator_id',
                'o.sales_owner_id as order_sales_owner_id',
            ])
            ->where('t.id', $taskId)
            ->find();
        if (!$row) {
            throw new \RuntimeException('任务不存在');
        }
        if ($row['type'] !== 'procurement') {
            throw new \LogicException('仅采购任务支持该操作');
        }
        if (!$this->canViewTask($row, $user)) {
            throw new \DomainException('暂无权限处理该任务');
        }

        $procurementPayload = array_filter([
            'supplier_id'     => $data['supplier_id'] ?? null,
            'supplier_name'   => $data['supplier_name'] ?? null,
            'purchase_price'  => $data['purchase_price'] ?? null,
            'currency'        => $data['currency'] ?? null,
            'delivery_date'   => $data['delivery_date'] ?? null,
            'purchase_status' => $data['purchase_status'] ?? null,
            'source_location' => $data['source_location'] ?? null,
        ], static fn($value) => $value !== null && $value !== '');
        $this->taskDomain->updateProcurement($taskId, $procurementPayload);

        if (!empty($data['status'])) {
            $this->taskDomain->updateTask($taskId, [
                'status' => $data['status'],
            ], (int)$user['id']);
        }

        $this->refreshStatusForTaskOrder($taskId);

        return $this->fetchTaskDetail($taskId, $user);
    }

    public function assignTask(int $taskId, array $data, array $user): array
    {
        $taskRow = Db::table('tasks')->where('id', $taskId)->find();
        if (!$taskRow) {
            throw new \RuntimeException('任务不存在');
        }
        $canAssign = (int)$taskRow['created_by'] === (int)$user['id'] || \user_belongs_to_admin_dept($user);
        if (!$canAssign) {
            throw new \DomainException('仅任务发起人或管理员可分配任务');
        }
        $assignedTo = isset($data['assigned_to']) ? (int)$data['assigned_to'] : 0;
        if ($assignedTo <= 0) {
            throw new \InvalidArgumentException('请选择分配的负责人');
        }
        $changes = [
            'assigned_to' => $assignedTo,
        ];
        $startAt = $data['start_at'] ?? null;
        if (!empty($startAt)) {
            $changes['start_at'] = $startAt;
        }
        if (($taskRow['status'] ?? '') === 'pending') {
            $changes['status'] = 'in_progress';
        }
        $logContext = [];
        $assigneeName = Db::table('users')->where('id', $assignedTo)->value('name');
        if ($assigneeName) {
            $logContext['assigned_to_name'] = $assigneeName;
        }
        $this->taskDomain->updateTask($taskId, $changes, (int)$user['id'], $logContext);

        $this->refreshStatusForTaskOrder($taskId);

        return $this->fetchTaskDetail($taskId, $user);
    }

    public function fetchTaskDetail(int $taskId, array $user): array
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
        if (!$this->canViewTask($row, $user)) {
            throw new \DomainException('暂无权限查看该任务');
        }

        $task = $this->taskDomain->formatTaskList([$row], \user_belongs_to_admin_dept($user));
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

    public function canViewTask(array $taskRow, array $user): bool
    {
        if (\user_belongs_to_admin_dept($user)) {
            return true;
        }
        $userId = (int)$user['id'];
        if ((int)$taskRow['created_by'] === $userId || (int)($taskRow['assigned_to'] ?? 0) === $userId) {
            return true;
        }
        if (!empty($taskRow['order_id'])) {
            if ((int)($taskRow['order_initiator_id'] ?? 0) === $userId || (int)($taskRow['order_sales_owner_id'] ?? 0) === $userId) {
                return true;
            }
        }
        return false;
    }

    protected function refreshStatusForTaskOrder(int $taskId): void
    {
        $orderId = Db::table('tasks')->where('id', $taskId)->value('order_id');
        if ($orderId) {
            $this->orderDomain->refreshOrderStatus((int)$orderId);
        }
    }
}
