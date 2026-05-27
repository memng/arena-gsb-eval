<?php

namespace app\api\controller;

use app\api\service\TaskAppService;
use app\common\controller\ApiController;
use app\common\exception\BusinessException;
use think\facade\Request;

class Task extends ApiController
{
    protected TaskAppService $appService;

    protected function initialize()
    {
        parent::initialize();
        $this->appService = new TaskAppService();
    }

    public function index()
    {
        $filters = [
            'status'      => Request::get('status'),
            'type'        => Request::get('type'),
            'assigned_to' => Request::get('assigned_to'),
            'order_id'    => Request::get('order_id'),
            'created_by'  => Request::get('created_by', Request::get('initiator_id')),
            'keyword'     => Request::get('keyword'),
            'need_audit'  => Request::has('need_audit') ? Request::get('need_audit') : null,
            'created_from'=> Request::get('created_from'),
            'created_to'  => Request::get('created_to'),
            'due_from'    => Request::get('due_from'),
            'due_to'      => Request::get('due_to'),
            'category'    => Request::get('category'),
            'scope'       => Request::get('scope'),
        ];

        $result = $this->appService->listTasks($filters, $this->user());
        return $this->success($result);
    }

    public function save()
    {
        $data = $this->requestData();
        if (empty($data['title']) || empty($data['type'])) {
            $this->errorResponse('任务标题或类型不能为空');
        }
        $taskId = $this->appService->createTask($data, $this->user());
        return $this->success(['task_id' => $taskId], '任务创建成功', 201);
    }

    public function updateStatus($id)
    {
        $data = $this->requestData();
        if (empty($data['status'])) {
            $this->errorResponse('状态不能为空');
        }
        $this->appService->updateStatus((int)$id, $data, $this->user());
        return $this->success([], '任务状态已更新');
    }

    public function updateProcurement($id)
    {
        $payload = $this->requestData();
        try {
            $detail = $this->appService->updateProcurement((int)$id, $payload, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($detail);
    }

    public function assign($id)
    {
        $payload = $this->requestData();
        try {
            $detail = $this->appService->assignTask((int)$id, $payload, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($detail);
    }

    public function read($id)
    {
        try {
            $detail = $this->appService->getTaskDetail((int)$id, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($detail);
    }
}
