<?php

namespace app\api\controller;

use app\api\service\OrderAppService;
use app\common\controller\ApiController;
use think\facade\Request;

/**
 * 订单控制器 — 仅负责收参、调用应用服务、返回响应
 *
 * 所有业务编排由 OrderAppService 完成，
 * 核心业务规则由 OrderDomainService 完成。
 */
class Order extends ApiController
{
    protected OrderAppService $service;

    protected function initialize()
    {
        parent::initialize();
        $this->service = new OrderAppService();
    }

    /**
     * GET /api/orders — 订单列表
     */
    public function index()
    {
        $result = $this->service->list(Request::get(), $this->user());

        return $this->success($result);
    }

    /**
     * POST /api/orders — 创建订单
     */
    public function save()
    {
        try {
            $detail = $this->service->create($this->requestData(), $this->user());
        } catch (\Throwable $e) {
            $this->errorResponse($e->getMessage(), 422);
        }

        return $this->success($detail, '订单已创建', 201);
    }

    /**
     * GET /api/orders/:id — 订单详情
     */
    public function read($id)
    {
        try {
            $detail = $this->service->detail((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('订单不存在', 404);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }

        return $this->success($detail);
    }

    /**
     * PUT /api/orders/:id — 更新订单
     */
    public function update($id)
    {
        try {
            $detail = $this->service->update((int)$id, $this->requestData(), $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('订单不存在', 404);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }

        return $this->success($detail);
    }

    /**
     * POST /api/orders/:id/costs — 新增费用
     */
    public function addCost($id)
    {
        try {
            $this->service->addCost((int)$id, $this->requestData(), $this->user());
        } catch (\Throwable $e) {
            $this->errorResponse($e->getMessage());
        }

        return $this->success([], '费用已记录');
    }

    /**
     * POST /api/orders/:id/documents — 上传/覆盖文档
     */
    public function addDocument($id)
    {
        try {
            $result = $this->service->addDocument((int)$id, $this->requestData(), $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('订单不存在', 404);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }

        return $this->success($result, '文件已上传');
    }

    /**
     * GET /api/orders/:id/progress — 订单进度
     */
    public function progress($id)
    {
        try {
            $result = $this->service->progress((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('订单不存在', 404);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }

        return $this->success($result);
    }
}
