<?php

namespace app\api\controller;

use app\api\service\OrderAppService;
use app\common\controller\ApiController;
use app\common\exception\BusinessException;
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
        $page = (int)Request::get('page', 1);
        $pageSize = (int)Request::get('page_size', 15);
        $filters = [
            'status'         => Request::get('status'),
            'keyword'        => Request::get('keyword'),
            'sales_owner_id' => Request::get('sales_owner_id', Request::get('owner_id')),
            'initiator_id'   => Request::get('initiator_id'),
            'sales_keyword'  => Request::get('sales_keyword'),
            'start_date'     => Request::get('start_date'),
            'end_date'       => Request::get('end_date'),
        ];

        $result = $this->appService->listOrders($filters, $this->user(), $page, $pageSize);
        return $this->success($result);
    }

    public function save()
    {
        $data = $this->requestData();
        try {
            $detail = $this->appService->create($data, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($detail, '订单已创建', 201);
    }

    public function read($id)
    {
        try {
            $detail = $this->appService->fetchDetail((int)$id, $this->user());
            $this->appService->assertOrderPermission($detail['order'], $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        $detail['document_summary'] = $this->appService->buildDocumentSummary(
            $detail['documents'], $detail['order']['status'] ?? ''
        );
        return $this->success($detail);
    }

    public function update($id)
    {
        $data = $this->requestData();
        $this->appService->updateOrder((int)$id, $data);
        return $this->read($id);
    }

    public function addCost($id)
    {
        $data = $this->requestData();
        try {
            $this->appService->addCost((int)$id, $data, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success([], '费用已记录');
    }

    public function addDocument($id)
    {
        try {
            $data = $this->requestData();
            $result = $this->appService->addDocument((int)$id, $data, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($result, '文件已上传');
    }

    public function progress($id)
    {
        try {
            $result = $this->appService->getProgress((int)$id, $this->user());
        } catch (BusinessException $e) {
            $this->errorResponse($e->getMessage(), $e->getCode());
        }
        return $this->success($result);
    }
}
