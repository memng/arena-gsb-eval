<?php

namespace app\api\controller;

use app\api\service\OrderAppService;
use app\common\controller\ApiController;
use think\facade\Request;

class Order extends ApiController
{
    protected OrderAppService $appService;

    protected function initialize()
    {
        parent::initialize();
        $this->appService = new OrderAppService();
    }

    public function index()
    {
        $filters = [
            'status'          => Request::get('status'),
            'keyword'         => Request::get('keyword'),
            'sales_owner_id'  => Request::get('sales_owner_id', Request::get('owner_id')),
            'initiator_id'    => Request::get('initiator_id'),
            'sales_keyword'   => Request::get('sales_keyword'),
            'start_date'      => Request::get('start_date'),
            'end_date'        => Request::get('end_date'),
            'page'            => (int)Request::get('page', 1),
            'page_size'       => (int)Request::get('page_size', 15),
        ];
        $result = $this->appService->listOrders($filters, $this->user());
        return $this->success($result);
    }

    public function save()
    {
        $data = $this->requestData();
        try {
            $detail = $this->appService->createOrder($data, $this->user());
        } catch (\Throwable $e) {
            $this->errorResponse($e->getMessage(), 422);
        }
        return $this->success($detail, '订单已创建', 201);
    }

    public function read($id)
    {
        try {
            $detail = $this->appService->fetchOrderDetail((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }
        return $this->success($detail);
    }

    public function update($id)
    {
        $data = $this->requestData();
        try {
            $this->appService->updateOrder((int)$id, $data, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }
        return $this->read($id);
    }

    public function addCost($id)
    {
        $data = $this->requestData();
        try {
            $this->appService->addCost((int)$id, $data, $this->user()['id'], $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success([], '费用已记录');
    }

    public function addDocument($id)
    {
        $data = $this->requestData();
        try {
            $result = $this->appService->addDocument((int)$id, $data, $this->user()['id'], $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse($e->getMessage(), 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            $this->errorResponse($e->getMessage());
        }
        return $this->success($result, '文件已上传');
    }

    public function progress($id)
    {
        try {
            $result = $this->appService->getProgress((int)$id, $this->user());
        } catch (\RuntimeException $e) {
            $this->errorResponse('订单不存在', 404);
        } catch (\DomainException $e) {
            $this->errorResponse($e->getMessage(), 403);
        }
        return $this->success($result);
    }
}
