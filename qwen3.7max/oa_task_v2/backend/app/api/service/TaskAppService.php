<?php

namespace app\api\service;

use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;

/**
 * 任务应用服务
 *
 * 职责：编排任务相关的业务流程，包括：
 * - 任务创建/更新的状态流转编排
 * - 采购信息更新的编排（含可选的任务状态变更）
 * - 任务分配的编排
 *
 * 不包含核心业务规则，只负责流程编排。
 */
class TaskAppService
{
    protected OrderDomainService $orderDomain;
    protected TaskDomainService $taskDomain;

    public function __construct()
    {
        $this->orderDomain = new OrderDomainService();
        $this->taskDomain = new TaskDomainService($this->orderDomain);
    }

    /**
     * 创建任务
     */
    public function createTask(array $data, array $user): array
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
            'created_by'       => $user['id'],
            'payload'          => $data['payload'] ?? null,
        ];

        $taskId = $this->taskDomain->createTask($payload, $data['extra'] ?? []);

        return ['task_id' => $taskId];
    }

    /**
     * 任务列表
     */
    public function getTaskList(array $params, array $user): array
    {
        $isAdminDept = \user_belongs_to_admin_dept($user);

        // 构建通用过滤条件
        $filters = [];
        if (!empty($params['status']))        $filters['status'] = $params['status'];
        if (!empty($params['type']))          $filters['type'] = $params['type'];
        if (!empty($params['assigned_to']))   $filters['assigned_to'] = $params['assigned_to'];
        if (!empty($params['order_id']))      $filters['order_id'] = $params['order_id'];
        if (!empty($params['created_by']))    $filters['created_by'] = $params['created_by'];
        elseif (!empty($params['initiator_id'])) $filters['created_by'] = $params['initiator_id'];
        if (!empty($params['keyword']))       $filters['keyword'] = $params['keyword'];
        if (isset($params['need_audit']))     $filters['need_audit'] = $params['need_audit'];
        if (!empty($params['created_from']))  $filters['created_from'] = $params['created_from'];
        if (!empty($params['created_to']))    $filters['created_to'] = $params['created_to'];
        if (!empty($params['due_from']))      $filters['due_from'] = $params['due_from'];
        if (!empty($params['due_to']))        $filters['due_to'] = $params['due_to'];
        if (!empty($params['category']))      $filters['category'] = $params['category'];

        // scope 过滤（用户相关）
        $scope = [];
        $scopeType = $params['scope'] ?? null;
        if ($scopeType) {
            $scope['type'] = $scopeType;
            $scope['user_id'] = $user['id'];
        }

        // 非管理员只能看相关任务
        if (!$isAdminDept) {
            $scope['restrict_to_user'] = $user['id'];
        }

        $rows = $this->taskDomain->queryWithJoins($filters, $scope);

        return $this->taskDomain->formatTaskList($rows, $isAdminDept);
    }

    /**
     * 获取任务详情（先查行、再校验权限、再格式化）
     */
    public function getTaskDetail(int $taskId, array $user): array
    {
        $row = $this->taskDomain->findTaskRow($taskId);
        if (!$row) {
            throw new \RuntimeException('任务不存在');
        }
        if (!$this->taskDomain->checkTaskPermission($row, $user)) {
            throw new \RuntimeException('暂无权限查看该任务');
        }
        return $this->taskDomain->fetchTaskDetail($taskId, $user);
    }

    /**
     * 权限检查（委托给领域服务）
     */
    public function checkTaskPermission(array $task, array $user): bool
    {
        return $this->taskDomain->checkTaskPermission($task, $user);
    }

    /**
     * 更新任务状态（编排：状态变更 + completed_at 自动化 + 评论日志 + 附件）
     */
    public function updateTaskStatus(int $taskId, array $data, array $user): void
    {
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

        // 可选的评论日志
        if (!empty($data['comment'])) {
            $this->taskDomain->addTaskLog($taskId, $user['id'], 'comment', $data['comment']);
        }

        $this->taskDomain->updateTask($taskId, $changes, $user['id']);

        // 可选的附件追加
        if (!empty($data['attachments'])) {
            $this->taskDomain->appendAttachments($taskId, $data['attachments']);
        }
    }

    /**
     * 更新采购信息（编排：权限检查 → 数据清洗 → 采购更新 → 可选的状态变更 → 返回详情）
     */
    public function updateProcurement(int $taskId, array $payload, array $user): array
    {
        // 查询任务并校验
        $row = $this->taskDomain->queryWithJoins(['task_id' => $taskId], []);
        if (empty($row)) {
            throw new \RuntimeException('任务不存在');
        }
        $row = $row[0];

        if ($row['type'] !== 'procurement') {
            throw new \InvalidArgumentException('仅采购任务支持该操作');
        }

        if (!$this->taskDomain->checkTaskPermission($row, $user)) {
            throw new \RuntimeException('暂无权限处理该任务');
        }

        // 清洗采购数据（不含 status，status 是任务状态不是采购字段）
        $procurementPayload = array_filter([
            'supplier_id'     => $payload['supplier_id'] ?? null,
            'supplier_name'   => $payload['supplier_name'] ?? null,
            'purchase_price'  => $payload['purchase_price'] ?? null,
            'currency'        => $payload['currency'] ?? null,
            'delivery_date'   => $payload['delivery_date'] ?? null,
            'purchase_status' => $payload['purchase_status'] ?? null,
            'source_location' => $payload['source_location'] ?? null,
        ], static fn($value) => $value !== null && $value !== '');

        $this->taskDomain->updateProcurement($taskId, $procurementPayload);

        // 可选的任务状态变更（status 在同一次请求中一起提交）
        if (!empty($payload['status'])) {
            $this->taskDomain->updateTask($taskId, ['status' => $payload['status']], $user['id']);
        }

        // 返回详情
        return $this->getTaskDetail($taskId, $user);
    }

    /**
     * 分配任务（编排：权限检查 → 数据构建 → 更新 + 日志 → 返回详情）
     */
    public function assignTask(int $taskId, array $data, array $user): array
    {
        $row = $this->taskDomain->queryWithJoins(['task_id' => $taskId], []);
        if (empty($row)) {
            throw new \RuntimeException('任务不存在');
        }
        $row = $row[0];

        $canAssign = (int)$row['created_by'] === (int)$user['id'] || \user_belongs_to_admin_dept($user);
        if (!$canAssign) {
            throw new \RuntimeException('仅任务发起人或管理员可分配任务');
        }

        $assignedTo = isset($data['assigned_to']) ? (int)$data['assigned_to'] : 0;
        if ($assignedTo <= 0) {
            throw new \InvalidArgumentException('请选择分配的负责人');
        }

        $changes = ['assigned_to' => $assignedTo];
        if (!empty($data['start_at'])) {
            $changes['start_at'] = $data['start_at'];
        }
        if (($row['status'] ?? '') === 'pending') {
            $changes['status'] = 'in_progress';
        }

        // 构建日志上下文
        $logContext = [];
        $assigneeName = $this->taskDomain->getUserNameById($assignedTo);
        if ($assigneeName) {
            $logContext['assigned_to_name'] = $assigneeName;
        }

        $this->taskDomain->updateTask($taskId, $changes, $user['id'], $logContext);

        // 返回详情
        return $this->getTaskDetail($taskId, $user);
    }
}
