<?php

namespace app\api\controller;

use app\api\service\TaskAppService;
use app\common\controller\ApiController;
use think\facade\Request;

/**
 * 任务控制器 — 仅负责收参、调用应用服务、返回响应
 *
 * 所有业务编排由 TaskAppService 完成，
 * 核心业务规则由 TaskDomainService 完成。
 */
class Task extends ApiController
{
    protected TaskAppService $appService;

    protected function initialize()
    {
        parent::initialize();
        $this->appService = new TaskAppService();
    }

    /**
     * GET /api/tasks — 任务列表
     */
    public function index()
    {
        $tasks = $this->appService->list(Request::get(), $this->user());

        return $this->success(['items' => $tasks]);
    }

    /**
     * POST /api/tasks — 创建任务
     */
    public function save()
    {
        $data = $this->requestData();
        if (empty($data['title']) || empty($data['type'])) {
            $this->errorResponse('任务标题或类型不能为空');
        }

        $taskId = $this->appService->createFromRequest($data, $this->user());

        return $this->success(['task_id' => $taskId], '任务创建成功', 201);
    }

    /**
     * GET /api/tasks/:id — 任务详情
     */
    public function read($id)
    {
        try {
            $result = $this->appService->detail((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('任务不存在', 404);
            return;
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage(), 403);
            return;
        }

        return $this->success($result);
    }

    /**
     * POST /api/tasks/:id/status — 更新任务状态
     */
    public function updateStatus($id)
    {
        $data = $this->requestData();
        if (empty($data['status'])) {
            $this->errorResponse('状态不能为空');
        }

        $this->appService->updateStatus((int)$id, $data, $this->user());

        return $this->success([], '任务状态已更新');
    }

    /**
     * POST /api/tasks/:id/procurement — 更新采购信息
     */
    public function updateProcurement($id)
    {
        $taskId = (int)$id;
        $user = $this->user();

        // 前置校验：存在性 → 404，类型 → 400（与原始实现一致）
        $row = \think\facade\Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->field([
                't.*',
                'o.initiator_id as order_initiator_id',
                'o.sales_owner_id as order_sales_owner_id',
            ])
            ->where('t.id', $taskId)
            ->find();
        if (!$row) {
            $this->errorResponse('任务不存在', 404);
            return;
        }
        if ($row['type'] !== 'procurement') {
            $this->errorResponse('仅采购任务支持该操作');
            return;
        }
        // 前置校验：权限 → 403
        $taskDomainService = new \app\common\service\TaskDomainService();
        if (!$taskDomainService->canViewTask($row, $user)) {
            $this->errorResponse('暂无权限处理该任务', 403);
            return;
        }

        $result = $this->appService->updateProcurement(
            $taskId,
            $this->requestData(),
            $user
        );

        return $this->success($result);
    }

    /**
     * POST /api/tasks/:id/assign — 分配任务
     */
    public function assign($id)
    {
        try {
            $result = $this->appService->assign(
                (int)$id,
                $this->requestData(),
                $this->user()
            );
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
            return;
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
            return;
        }

        return $this->success($result);
    }
}
