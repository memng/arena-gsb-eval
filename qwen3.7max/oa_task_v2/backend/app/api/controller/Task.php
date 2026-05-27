<?php

namespace app\api\controller;

use app\api\service\TaskAppService;
use app\common\controller\ApiController;
use think\facade\Request;

/**
 * 任务控制器
 *
 * 职责：接收请求参数 → 调用应用服务 → 返回响应
 * 禁止：任何 Db::table() 调用、权限规则、业务计算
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
     * 任务列表
     */
    public function index()
    {
        $tasks = $this->appService->getTaskList(Request::get(), $this->user());
        return $this->success(['items' => $tasks]);
    }

    /**
     * 创建任务
     */
    public function save()
    {
        try {
            $result = $this->appService->createTask($this->requestData(), $this->user());
            return $this->success($result, '任务已创建', 201);
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * 任务详情
     */
    public function read($id)
    {
        $detail = $this->appService->getTaskDetail((int)$id, $this->user());
        return $this->success($detail);
    }

    /**
     * 更新任务状态
     */
    public function updateStatus($id)
    {
        $this->appService->updateTaskStatus((int)$id, $this->requestData(), $this->user());
        return $this->success([], '任务状态已更新');
    }

    /**
     * 更新采购信息
     */
    public function updateProcurement($id)
    {
        $result = $this->appService->updateProcurement(
            (int)$id,
            $this->requestData(),
            $this->user()
        );
        return $this->success($result);
    }

    /**
     * 分配任务
     */
    public function assign($id)
    {
        $detail = $this->appService->assignTask((int)$id, $this->requestData(), $this->user());
        return $this->success($detail);
    }
}
