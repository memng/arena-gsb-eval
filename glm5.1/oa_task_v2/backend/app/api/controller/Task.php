<?php

namespace app\api\controller;

use app\api\service\TaskAppService;
use app\common\controller\ApiController;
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
            'status'       => Request::get('status'),
            'type'         => Request::get('type'),
            'assigned_to'  => Request::get('assigned_to'),
            'order_id'     => Request::get('order_id'),
            'created_by'   => Request::get('created_by', Request::get('initiator_id')),
            'keyword'      => Request::get('keyword'),
            'need_audit'   => Request::has('need_audit') ? Request::get('need_audit') : null,
            'created_from' => Request::get('created_from'),
            'created_to'   => Request::get('created_to'),
            'due_from'     => Request::get('due_from'),
            'due_to'       => Request::get('due_to'),
            'category'     => Request::get('category'),
            'scope'        => Request::get('scope'),
        ];
        $result = $this->appService->listTasks($filters, $this->user());
        return $this->success($result);
    }

    public function save()
    {
        $data = $this->requestData();
        try {
            $taskId = $this->appService->createTask($data, $this->user()['id']);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success(['task_id' => $taskId], '任务创建成功', 201);
    }

    public function updateStatus($id)
    {
        $data = $this->requestData();
        try {
            $this->appService->updateTaskStatus((int)$id, $data, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success([], '任务状态已更新');
    }

    public function updateProcurement($id)
    {
        $data = $this->requestData();
        try {
            $result = $this->appService->updateProcurement((int)$id, $data, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\LogicException $e) {
            $this->errorResponse($e->getMessage(), 400);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success($result);
    }

    public function assign($id)
    {
        $data = $this->requestData();
        try {
            $result = $this->appService->assignTask((int)$id, $data, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success($result);
    }

    public function read($id)
    {
        try {
            $result = $this->appService->fetchTaskDetail((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }
        return $this->success($result);
    }
}
