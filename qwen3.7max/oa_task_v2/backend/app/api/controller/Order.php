<?php

namespace app\api\controller;

use app\api\service\OrderAppService;
use app\common\controller\ApiController;
use think\facade\Request;

/**
 * 订单控制器
 *
 * 职责：接收请求参数 → 调用应用服务 → 返回响应
 * 禁止：任何 Db::table() 调用、权限规则、业务计算
 */
class Order extends ApiController
{
    protected OrderAppService $appService;

    protected function initialize()
    {
        parent::initialize();
        $this->appService = new OrderAppService();
    }

    /**
     * 订单列表
     */
    public function index()
    {
        $params = Request::get();
        $result = $this->appService->getOrderList($params, $this->user());
        return $this->success($result);
    }

    /**
     * 创建订单
     */
    public function save()
    {
        try {
            $detail = $this->appService->createOrder($this->requestData(), $this->user());
            return $this->success($detail, '订单已创建', 201);
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    /**
     * 订单详情
     */
    public function read($id)
    {
        try {
            $detail = $this->appService->getOrderDetail((int)$id, $this->user());
        } catch (\Throwable $e) {
            $this->errorResponse($e->getMessage(), 404);
        }
        // 权限检查（在 try-catch 外，失败时返回 403 而非 404）
        if (!$this->appService->checkOrderPermission($detail['order'], $this->user())) {
            $this->errorResponse('暂无权限查看该订单', 403);
        }
        return $this->success($detail);
    }

    /**
     * 更新订单
     */
    public function update($id)
    {
        try {
            $detail = $this->appService->updateOrder((int)$id, $this->requestData(), $this->user());
            return $this->success($detail);
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    /**
     * 添加费用
     */
    public function addCost($id)
    {
        try {
            $this->appService->addCost((int)$id, $this->requestData(), $this->user());
            return $this->success([], '费用已记录');
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    /**
     * 上传文档
     */
    public function addDocument($id)
    {
        try {
            $result = $this->appService->addDocument((int)$id, $this->requestData(), $this->user());
            return $this->success($result, '文件已上传');
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    /**
     * 订单进度
     */
    public function progress($id)
    {
        try {
            $result = $this->appService->getOrderProgress((int)$id, $this->user());
            return $this->success($result);
        } catch (\Throwable $e) {
            return $this->errorResponse($e->getMessage(), 404);
        }
    }
}
