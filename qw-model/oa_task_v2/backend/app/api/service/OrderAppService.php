<?php

namespace app\api\service;

use app\common\service\OrderDomainService;
use app\common\service\TaskDomainService;
use think\facade\Db;

/**
 * 订单应用服务 — 负责订单用例的业务编排
 *
 * 职责：
 * - 列表查询（筛选、分页、文档摘要聚合）
 * - 创建订单（事务编排：订单 + 产品 + 任务 + 文档）
 * - 详情聚合（订单 + 产品 + 任务 + 费用 + 文档 + 权限）
 * - 更新、费用记录、文档上传、进度计算
 *
 * 核心业务规则（校验、权限判定、文档摘要、任务规格定义）
 * 委托给 OrderDomainService 完成。
 * 任务持久化委托给 TaskDomainService。
 */
class OrderAppService
{
    protected OrderDomainService $orderDomainService;
    protected TaskDomainService $taskDomainService;

    public function __construct()
    {
        $this->orderDomainService = new OrderDomainService();
        $this->taskDomainService = new TaskDomainService();
    }

    // ────────────────────────────────────
    //  查询
    // ────────────────────────────────────

    /**
     * 订单列表（含文档摘要 & 首个产品名）
     */
    public function list(array $filters, array $user): array
    {
        $page = (int)($filters['page'] ?? 1);
        $pageSize = (int)($filters['page_size'] ?? 15);

        $query = Db::table('orders')->alias('o')
            ->leftJoin('users iu', 'iu.id = o.initiator_id')
            ->leftJoin('users su', 'su.id = o.sales_owner_id');

        if ($status = ($filters['status'] ?? null)) {
            $query->where('o.status', $status);
        }
        if ($keyword = ($filters['keyword'] ?? null)) {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('o.pi_number', "%{$keyword}%")
                    ->whereOr('o.customer_name', 'like', "%{$keyword}%");
            });
        }
        $salesOwnerId = $filters['sales_owner_id'] ?? ($filters['owner_id'] ?? null);
        if ($salesOwnerId) {
            $query->where('o.sales_owner_id', (int)$salesOwnerId);
        }
        if ($initiatorId = ($filters['initiator_id'] ?? null)) {
            $query->where('o.initiator_id', (int)$initiatorId);
        }
        if ($salesKeyword = ($filters['sales_keyword'] ?? null)) {
            $query->where(function ($q) use ($salesKeyword) {
                $q->whereLike('su.name', "%{$salesKeyword}%")
                    ->whereOr('su.nickname', 'like', "%{$salesKeyword}%");
            });
        }
        if ($startDate = ($filters['start_date'] ?? null)) {
            $query->where('o.created_at', '>=', "{$startDate} 00:00:00");
        }
        if ($endDate = ($filters['end_date'] ?? null)) {
            $query->where('o.created_at', '<=', "{$endDate} 23:59:59");
        }
        if (!\user_belongs_to_admin_dept($user)) {
            $query->where('o.initiator_id', (int)$user['id']);
        }

        $countQuery = clone $query;
        $total = $countQuery->count();

        $list = $query->field('o.*, iu.name as initiator_name, su.name as sales_owner_name')
            ->order('o.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        // 批量获取文档 & 产品名
        $orderIds = array_column($list, 'id');
        $documentsByOrder = [];
        $productNames = [];
        if ($orderIds) {
            $documentRows = Db::table('order_documents')
                ->whereIn('order_id', $orderIds)
                ->select()->toArray();
            foreach ($documentRows as $row) {
                $documentsByOrder[(int)$row['order_id']][] = $row;
            }
            $productRows = Db::table('order_products')
                ->whereIn('order_id', $orderIds)
                ->order('id asc')
                ->select()->toArray();
            foreach ($productRows as $product) {
                $oid = (int)$product['order_id'];
                if (!isset($productNames[$oid])) {
                    $productNames[$oid] = $product['product_name'];
                }
            }
        }

        foreach ($list as &$item) {
            $orderId = (int)$item['id'];
            $documents = $documentsByOrder[$orderId] ?? [];
            $item['document_summary'] = $this->orderDomainService
                ->buildDocumentSummary($documents, $item['status'] ?? '');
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

    // ────────────────────────────────────
    //  创建
    // ────────────────────────────────────

    /**
     * 创建订单（事务：订单 + 产品 + 初始任务 + 文档）
     */
    public function create(array $payload, array $user): array
    {
        $this->orderDomainService->validateCreatePayload($payload);

        $now = date('Y-m-d H:i:s');

        $orderId = Db::transaction(function () use ($payload, $user, $now) {
            // 1. 创建订单
            $orderId = Db::table('orders')->insertGetId([
                'pi_number'           => $payload['pi_number'],
                'customer_id'         => $payload['customer_id'] ?? null,
                'customer_name'       => $payload['customer_name'],
                'status'              => 'in_progress',
                'initiator_id'        => $user['id'],
                'sales_owner_id'      => $payload['sales_owner_id'] ?? $user['id'],
                'currency'            => $payload['currency'] ?? 'CNY',
                'expected_delivery_at'=> $payload['expected_delivery_at'] ?? null,
                'requirement_text'    => $payload['requirement_text'] ?? null,
                'remark'              => $payload['remark'] ?? null,
                'attachment_count'    => !empty($payload['attachments'])
                    ? count($payload['attachments']) : 0,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            // 2. 创建产品行
            $products = $this->createProducts($orderId, $payload['products']);

            // 3. 领域服务生成任务规格 → 逐条持久化
            $order = ['id' => $orderId] + $payload;
            $taskSpecs = $this->orderDomainService
                ->generateInitialTaskSpecs($order, $products, $payload, $user);

            $createdTaskIds = [];
            foreach ($taskSpecs as $spec) {
                $params = $spec['taskParams'];
                $extra = $spec['extra'];

                // 工厂子任务需要回填采购任务 ID
                if (!empty($spec['link']) && $spec['link']['type'] === 'factory_of_procurement') {
                    $productIndex = $spec['link']['productIndex'];
                    $procurementTaskId = $createdTaskIds[$productIndex] ?? null;
                    if ($procurementTaskId) {
                        $params['parent_task_id'] = $procurementTaskId;
                        $params['payload']['procurement_task_id'] = $procurementTaskId;
                    }
                }

                $taskId = $this->taskDomainService->createTask($params, $extra);

                // 记录采购任务 ID，供后续工厂子任务引用
                if ($params['type'] === 'procurement') {
                    foreach ($products as $idx => $p) {
                        if ((int)$p['order_id'] === (int)$orderId
                            && (int)$p['id'] === (int)($params['order_product_id'] ?? 0)
                            && !isset($createdTaskIds[$idx])
                        ) {
                            $createdTaskIds[$idx] = $taskId;
                            break;
                        }
                    }
                }
            }

            // 4. 同步随订单提交的文档
            if (!empty($payload['attachments'])) {
                $this->syncDocuments($orderId, $payload['attachments'], $user['id']);
            }

            return $orderId;
        });

        return $this->detail($orderId, $user);
    }

    // ────────────────────────────────────
    //  详情
    // ────────────────────────────────────

    /**
     * 订单详情（含产品、任务、费用、文档、权限）
     *
     * @throws \RuntimeException 订单不存在
     */
    public function detail(int $orderId, ?array $viewer = null): array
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

        // 权限校验（仅在传入查看者时执行）
        if ($viewer && !$this->orderDomainService->canUserViewOrder($order, $viewer)) {
            throw new \InvalidArgumentException('暂无权限查看该订单');
        }

        $products = Db::table('order_products')
            ->where('order_id', $orderId)->select()->toArray();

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
            ->select()->toArray();

        $canSeeProcurement = $viewer ? \user_belongs_to_admin_dept($viewer) : true;
        $tasks = $this->taskDomainService->formatTaskList($taskRows, $canSeeProcurement);

        $costs = Db::table('order_costs')
            ->where('order_id', $orderId)->select()->toArray();

        $documents = Db::table('order_documents')
            ->where('order_id', $orderId)->select()->toArray();

        return [
            'order'            => $order,
            'products'         => $products,
            'tasks'            => $tasks,
            'costs'            => $costs,
            'documents'        => $documents,
            'document_summary' => $this->orderDomainService
                ->buildDocumentSummary($documents, $order['status'] ?? ''),
            'permissions'      => [
                'can_view_procurement' => $canSeeProcurement,
            ],
        ];
    }

    // ────────────────────────────────────
    //  更新
    // ────────────────────────────────────

    /**
     * 更新订单基本字段
     *
     * @throws \RuntimeException 订单不存在
     * @throws \InvalidArgumentException 无权限
     */
    public function update(int $orderId, array $data, array $user): array
    {
        $update = [
            'customer_name'       => $data['customer_name'] ?? null,
            'status'              => $data['status'] ?? null,
            'expected_delivery_at'=> $data['expected_delivery_at'] ?? null,
            'requirement_text'    => $data['requirement_text'] ?? null,
            'remark'              => $data['remark'] ?? null,
            'updated_at'          => date('Y-m-d H:i:s'),
        ];
        $update = array_filter($update, fn($value) => !is_null($value));

        if ($update) {
            Db::table('orders')->where('id', $orderId)->update($update);
        }

        // 传入 user 以执行权限校验（与原实现 read() 行为一致）
        return $this->detail($orderId, $user);
    }

    // ────────────────────────────────────
    //  费用
    // ────────────────────────────────────

    /**
     * 新增订单费用项
     *
     * @throws \InvalidArgumentException 必填字段缺失
     */
    public function addCost(int $orderId, array $data, array $user): void
    {
        if (empty($data['cost_scope']) || empty($data['category'])) {
            throw new \InvalidArgumentException('费用类型不完整');
        }

        Db::table('order_costs')->insert([
            'order_id'         => $orderId,
            'order_product_id' => $data['order_product_id'] ?? null,
            'cost_scope'       => $data['cost_scope'],
            'category'         => $data['category'],
            'amount'           => $data['amount'] ?? 0,
            'currency'         => $data['currency'] ?? 'CNY',
            'description'      => $data['description'] ?? null,
            'created_by'       => $user['id'],
            'created_at'       => date('Y-m-d H:i:s'),
        ]);
    }

    // ────────────────────────────────────
    //  文档
    // ────────────────────────────────────

    /**
     * 上传/覆盖订单文档（同 doc_type 则覆盖）
     *
     * @throws \RuntimeException 订单不存在
     * @throws \InvalidArgumentException 参数不完整
     */
    public function addDocument(int $orderId, array $data, array $user): array
    {
        $order = Db::table('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        if (empty($data['doc_type']) || empty($data['media_id'])) {
            throw new \InvalidArgumentException('请选择文件和类型');
        }

        $docType = (string)$data['doc_type'];
        $row = [
            'doc_type'    => $docType,
            'media_id'    => $data['media_id'],
            'uploaded_by' => $user['id'],
            'uploaded_at' => date('Y-m-d H:i:s'),
        ];

        $existing = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->where('doc_type', $docType)
            ->find();

        if ($existing) {
            Db::table('order_documents')->where('id', $existing['id'])->update($row);
        } else {
            $row['order_id'] = $orderId;
            Db::table('order_documents')->insert($row);
        }

        $documents = Db::table('order_documents')
            ->where('order_id', $orderId)
            ->select()->toArray();

        return [
            'documents'        => $documents,
            'document_summary' => $this->orderDomainService
                ->buildDocumentSummary($documents, $order['status'] ?? ''),
        ];
    }

    // ────────────────────────────────────
    //  进度
    // ────────────────────────────────────

    /**
     * 订单进度（已完成任务占比）
     *
     * @throws \RuntimeException 订单不存在
     * @throws \InvalidArgumentException 无权限
     */
    public function progress(int $orderId, array $user): array
    {
        $detail = $this->detail($orderId, $user);
        $tasks = $detail['tasks'];

        $completed = array_sum(array_map(function ($task) {
            return $task['status'] === 'completed' ? 1 : 0;
        }, $tasks));
        $progress = $tasks ? round($completed / count($tasks) * 100, 2) : 0;

        return [
            'order_status' => $detail['order']['status'],
            'tasks'        => $tasks,
            'progress'     => $progress,
        ];
    }

    // ────────────────────────────────────
    //  内部方法
    // ────────────────────────────────────

    protected function createProducts(int $orderId, array $products): array
    {
        $rows = [];
        foreach ($products as $product) {
            $rows[] = [
                'order_id'     => $orderId,
                'product_name' => $product['product_name'],
                'model'        => $product['model'] ?? null,
                'voltage'      => $product['voltage'] ?? null,
                'quantity'     => $product['quantity'] ?? 1,
                'unit_price'   => $product['unit_price'] ?? 0,
                'currency'     => $product['currency'] ?? 'CNY',
                'requirements' => $product['requirements'] ?? null,
                'notes'        => $product['notes'] ?? null,
            ];
        }
        Db::table('order_products')->insertAll($rows);

        // 返回已入库的产品记录（含自增 id），供任务生成使用
        return Db::table('order_products')
            ->where('order_id', $orderId)
            ->order('id asc')
            ->select()->toArray();
    }

    protected function syncDocuments(int $orderId, array $attachments, int $userId): void
    {
        $rows = [];
        foreach ($attachments as $doc) {
            if (empty($doc['media_id']) || empty($doc['doc_type'])) {
                continue;
            }
            $rows[] = [
                'order_id'    => $orderId,
                'doc_type'    => $doc['doc_type'],
                'media_id'    => $doc['media_id'],
                'uploaded_by' => $userId,
                'uploaded_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($rows) {
            Db::table('order_documents')->insertAll($rows);
        }
    }
}
