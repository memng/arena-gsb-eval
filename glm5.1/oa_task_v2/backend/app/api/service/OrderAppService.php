<?php

namespace app\api\service;

use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;
use think\facade\Db;

class OrderAppService
{
    protected OrderDomainService $orderDomain;
    protected TaskDomainService $taskDomain;

    public function __construct()
    {
        $this->orderDomain = new OrderDomainService();
        $this->taskDomain = new TaskDomainService();
    }

    public function createOrder(array $payload, array $user): array
    {
        $this->orderDomain->validateCreation($payload);
        $orderId = Db::transaction(function () use ($payload, $user) {
            $orderId = $this->orderDomain->createOrder($payload, $user);
            $this->orderDomain->createProducts($orderId, $payload['products']);
            $this->orderDomain->createInitialTasks($orderId, $payload, $user, $this->taskDomain);
            if (!empty($payload['attachments'])) {
                $this->orderDomain->syncDocuments($orderId, $payload['attachments'], $user['id']);
            }
            return $orderId;
        });
        return $this->fetchOrderDetail($orderId, $user);
    }

    public function fetchOrderDetail(int $orderId, ?array $viewer = null): array
    {
        $order = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id')
            ->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->where('o.id', $orderId)
            ->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        if ($viewer && !$this->canViewOrder($order, $viewer)) {
            throw new \DomainException('暂无权限查看该订单');
        }

        $products = Db::table('order_products')->where('order_id', $orderId)->select()->toArray();
        $taskRows = Db::table('tasks')->alias('t')
            ->leftJoin('orders o', 'o.id = t.order_id')
            ->leftJoin('users au', 'au.id = t.assigned_to')
            ->leftJoin('users cu', 'cu.id = t.created_by')
            ->leftJoin('task_procurements tp', 'tp.task_id = t.id')
            ->field([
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
            ->where('t.order_id', $orderId)
            ->order('t.id asc')
            ->select()
            ->toArray();

        $canSeeProcurement = $viewer ? \user_belongs_to_admin_dept($viewer) : true;
        $tasks = $this->taskDomain->formatTaskList($taskRows, $canSeeProcurement);
        $costs = Db::table('order_costs')->where('order_id', $orderId)->select()->toArray();
        $documents = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->select()
            ->toArray();

        return [
            'order'            => $order,
            'products'         => $products,
            'tasks'            => $tasks,
            'costs'            => $costs,
            'documents'        => $documents,
            'document_summary' => $this->orderDomain->buildDocumentSummary($documents, $order['status'] ?? ''),
            'permissions'      => [
                'can_view_procurement' => $canSeeProcurement,
            ],
        ];
    }

    public function listOrders(array $filters, array $user): array
    {
        $page = $filters['page'] ?? 1;
        $pageSize = $filters['page_size'] ?? 15;

        $query = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id');

        if (!empty($filters['status'])) {
            $query->where('o.status', $filters['status']);
        }
        if (!empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('o.pi_number', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }
        if (!empty($filters['sales_owner_id'])) {
            $query->where('o.sales_owner_id', (int)$filters['sales_owner_id']);
        }
        if (!empty($filters['initiator_id'])) {
            $query->where('o.initiator_id', (int)$filters['initiator_id']);
        }
        if (!empty($filters['sales_keyword'])) {
            $salesKeyword = $filters['sales_keyword'];
            $query->where(function ($q) use ($salesKeyword) {
                $q->whereLike('su.name', "%{$salesKeyword}%")
                    ->whereOr('su.nickname', 'like', "%{$salesKeyword}%");
            });
        }
        if (!empty($filters['start_date'])) {
            $query->where('o.created_at', '>=', "{$filters['start_date']} 00:00:00");
        }
        if (!empty($filters['end_date'])) {
            $query->where('o.created_at', '<=', "{$filters['end_date']} 23:59:59");
        }
        if (!\user_belongs_to_admin_dept($user)) {
            $userId = (int)$user['id'];
            $query->where('o.initiator_id', $userId);
        }

        $countQuery = clone $query;
        $total = $countQuery->count();
        $list = $query->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->order('o.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $orderIds = array_column($list, 'id');
        $documentsByOrder = [];
        $productNames = [];
        if ($orderIds) {
            $documentRows = Db::table('order_documents')
                ->whereIn('order_id', $orderIds)
                ->select()
                ->toArray();
            foreach ($documentRows as $row) {
                $orderId = (int)$row['order_id'];
                if (!isset($documentsByOrder[$orderId])) {
                    $documentsByOrder[$orderId] = [];
                }
                $documentsByOrder[$orderId][] = $row;
            }
            $productRows = Db::table('order_products')
                ->whereIn('order_id', $orderIds)
                ->order('id asc')
                ->select()
                ->toArray();
            foreach ($productRows as $product) {
                $orderId = (int)$product['order_id'];
                if (!isset($productNames[$orderId])) {
                    $productNames[$orderId] = $product['product_name'];
                }
            }
        }

        foreach ($list as &$item) {
            $orderId = (int)$item['id'];
            $documents = $documentsByOrder[$orderId] ?? [];
            $item['document_summary'] = $this->orderDomain->buildDocumentSummary($documents, $item['status'] ?? '');
            $item['product_name'] = $productNames[$orderId] ?? null;
        }
        unset($item);

        return [
            'items' => $list,
            'meta'  => [
                'page'      => $page,
                'page_size' => $pageSize,
                'total'     => $total,
            ],
        ];
    }

    public function updateOrder(int $orderId, array $data, array $user): void
    {
        $order = Db::table('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        if (!$this->canViewOrder($order, $user)) {
            throw new \DomainException('暂无权限修改该订单');
        }
        $this->orderDomain->updateOrder($orderId, $data);
    }

    public function addCost(int $orderId, array $data, int $userId, array $user): void
    {
        $order = Db::table('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        if (!$this->canViewOrder($order, $user)) {
            throw new \DomainException('暂无权限操作该订单');
        }
        $this->orderDomain->addCost($orderId, $data, $userId);
    }

    public function addDocument(int $orderId, array $data, int $userId, array $user): array
    {
        $order = Db::table('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        if (!$this->canViewOrder($order, $user)) {
            throw new \DomainException('暂无权限操作该订单');
        }
        if (empty($data['doc_type']) || empty($data['media_id'])) {
            throw new \InvalidArgumentException('请选择文件和类型');
        }
        return $this->orderDomain->addDocument($orderId, (string)$data['doc_type'], (int)$data['media_id'], $userId);
    }

    public function getProgress(int $orderId, ?array $viewer = null): array
    {
        $detail = $this->fetchOrderDetail($orderId, $viewer);
        $progress = $this->orderDomain->calculateProgress($detail['tasks']);
        return [
            'order_status' => $detail['order']['status'],
            'tasks'        => $detail['tasks'],
            'progress'     => $progress,
        ];
    }

    public function canViewOrder(array $order, array $user): bool
    {
        if (\user_belongs_to_admin_dept($user)) {
            return true;
        }
        $userId = (int)$user['id'];
        return (int)$order['initiator_id'] === $userId;
    }
}
