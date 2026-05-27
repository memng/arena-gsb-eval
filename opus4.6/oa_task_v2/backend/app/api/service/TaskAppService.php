<?php

namespace app\api\service;

use app\common\exception\BusinessException;
use app\common\service\TaskDomainService;
use think\facade\Db;

class TaskAppService
{
    protected TaskDomainService $domainService;

    public function __construct()
    {
        $this->domainService = new TaskDomainService();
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
                default:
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

        return [
            'items' => $this->domainService->formatTaskList($rows, $isAdminDept),
        ];
    }

    public function getTaskDetail(int $taskId, array $user): array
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
            throw new BusinessException('任务不存在', 404);
        }
        if (!$this->canViewTask($row, $user)) {
            throw new BusinessException('暂无权限查看该任务', 403);
        }
        $task = $this->domainService->formatTaskList([$row], \user_belongs_to_admin_dept($user));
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

    public function createTask(array $data, array $user): int
    {
        $payload = [
            'order_id'        => $data['order_id'] ?? null,
            'order_product_id'=> $data['order_product_id'] ?? null,
            'type'            => $data['type'],
            'title'           => $data['title'],
            'description'     => $data['description'] ?? '',
            'assigned_to'     => $data['assigned_to'] ?? null,
            'start_at'        => $data['start_at'] ?? null,
            'due_at'          => $data['due_at'] ?? null,
            'need_audit'      => $data['need_audit'] ?? 0,
            'attachments'     => $data['attachments'] ?? [],
            'created_by'      => $user['id'],
            'payload'         => $data['payload'] ?? null,
        ];
        return $this->domainService->createTask($payload, $data['extra'] ?? []);
    }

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

    public function updateProcurement(int $taskId, array $payload, array $user): array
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
            throw new BusinessException('任务不存在', 404);
        }
        if ($row['type'] !== 'procurement') {
            throw new BusinessException('仅采购任务支持该操作', 400);
        }
        if (!$this->canViewTask($row, $user)) {
            throw new BusinessException('暂无权限处理该任务', 403);
        }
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

        return $this->getTaskDetail($taskId, $user);
    }

    public function assignTask(int $taskId, array $payload, array $user): array
    {
        $taskRow = Db::table('tasks')->where('id', $taskId)->find();
        if (!$taskRow) {
            throw new BusinessException('任务不存在', 404);
        }
        $canAssign = (int)$taskRow['created_by'] === (int)$user['id'] || \user_belongs_to_admin_dept($user);
        if (!$canAssign) {
            throw new BusinessException('仅任务发起人或管理员可分配任务', 403);
        }
        $assignedTo = isset($payload['assigned_to']) ? (int)$payload['assigned_to'] : 0;
        if ($assignedTo <= 0) {
            throw new BusinessException('请选择分配的负责人', 400);
        }
        $changes = [
            'assigned_to' => $assignedTo,
        ];
        $startAt = $payload['start_at'] ?? null;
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
        $this->domainService->updateTask($taskId, $changes, $user['id'], $logContext);

        return $this->getTaskDetail($taskId, $user);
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
}
