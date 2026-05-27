<template>
  <scroll-view scroll-y class="page">
    <view class="header">
      <view class="title">工厂订单看板</view>
      <button class="create-btn" size="mini" @click="openCreate">新建工厂订单</button>
    </view>
    <view class="tabs">
      <view
        v-for="tab in tabs"
        :key="tab.value"
        :class="['tab', { active: currentTab === tab.value }]"
        @click="currentTab = tab.value"
      >
        {{ tab.label }}
      </view>
    </view>
    <view class="summary">
      <view class="summary-item" v-for="item in summaryStats" :key="item.label">
        <view class="count">{{ item.count }}</view>
        <view class="label">{{ item.label }}</view>
      </view>
    </view>
    <picker :range="sortOptions" range-key="label" @change="onSortChange">
      <view class="picker">{{ currentSort.label }}</view>
    </picker>

    <view class="card" v-for="order in displayOrders" :key="order.id">
      <view class="card-top">
        <view class="card-info">
          <view class="title">{{ order.product_name }}</view>
          <view class="meta">
            <text>型号：{{ order.model }}</text>
            <text>电压：{{ order.voltage }}</text>
            <text>{{ order.quantity }}台</text>
          </view>
          <view class="date">交期：{{ order.delivery }}</view>
          <view class="progress">步骤完成：{{ order.completed_steps }}/{{ order.total_steps || (order.steps ? order.steps.length : 0) }}</view>
        </view>
        <view class="card-actions">
          <view class="status" :class="order.status">{{ order.status_label }}</view>
          <button
            v-if="order.order_status !== 'completed'"
            class="danger-btn"
            size="mini"
            :loading="deletingId === order.id"
            @click.stop="confirmDelete(order)"
          >
            删除
          </button>
        </view>
      </view>
      <view class="steps-panel">
        <view class="steps-title">生产步骤</view>
        <view v-if="order.steps && order.steps.length" class="step-list">
          <view class="step-row" v-for="step in order.steps" :key="step.id">
            <view class="step-info">
              <view class="step-name">{{ step.name }}</view>
              <view class="step-owner">{{ step.assignee_name || '未分配' }}</view>
            </view>
            <view class="step-actions">
              <text class="step-status" :class="step.status">{{ step.status_label }}</text>
              <button
                v-if="canCompleteStep(order, step)"
                size="mini"
                :loading="stepCompleting === step.id"
                @click="completeStep(order, step)"
              >
                完成
              </button>
            </view>
          </view>
        </view>
        <view v-else class="steps-empty">暂无生产步骤</view>
      </view>
    </view>
    <view v-if="!displayOrders.length && !loading" class="empty">暂无工厂订单</view>

    <view v-if="createVisible" class="mask">
      <view class="dialog">
        <view class="dialog-title">新建工厂订单</view>
        <view class="dialog-body">
          <view class="form-row">
            <text class="label">产品</text>
            <input v-model="createForm.product_name" placeholder="请输入产品名称" />
          </view>
          <view class="form-row">
            <text class="label">型号</text>
            <input v-model="createForm.model" placeholder="请输入型号" />
          </view>
          <view class="form-row">
            <text class="label">电压</text>
            <picker :range="voltageOptions" range-key="label" @change="onVoltageChange">
              <view class="picker-field">{{ selectedVoltageLabel }}</view>
            </picker>
          </view>
          <view class="form-row">
            <text class="label">交期</text>
            <picker mode="date" :value="createForm.due_date" @change="onDueDateChange">
              <view class="picker-field">{{ createForm.due_date || '请选择交期' }}</view>
            </picker>
          </view>
          <view class="form-row">
            <text class="label">数量</text>
            <input type="number" v-model.number="createForm.quantity" placeholder="请输入数量" />
          </view>
          <view class="form-row step-row-header">
            <text class="label">生产步骤</text>
            <button class="mini-link" size="mini" @click="addStep">新增步骤</button>
          </view>
          <view class="form-row step-row" v-for="(step, idx) in createForm.steps" :key="idx">
            <input class="step-name-input" v-model="step.name" :placeholder="`步骤${idx + 1}名称`" />
            <view class="assignee-field" @click="openAssigneePicker(idx)">
              {{ stepAssigneeLabel(step) }}
            </view>
            <button v-if="createForm.steps.length > 1" class="remove-step-btn" size="mini" @click="removeStep(idx)">-</button>
          </view>
        </view>
        <view class="dialog-actions">
          <button class="outline" size="mini" @click="closeCreate">取消</button>
          <button class="primary" size="mini" :loading="createLoading" @click="submitCreate">保存</button>
        </view>
      </view>
    </view>

    <view v-if="staffDialogVisible" class="mask">
      <view class="dialog large">
        <view class="dialog-title">选择负责人</view>
        <scroll-view scroll-y class="staff-scroll">
          <view v-if="staffLoading" class="loading">员工列表加载中...</view>
          <view v-else>
            <view v-for="group in staffGroups" :key="group.name" class="staff-group">
              <view class="group-title">{{ group.name }}</view>
              <view class="staff-list">
                <view
                  v-for="user in group.users"
                  :key="user.id"
                  class="staff-item"
                  :class="{ active: isStaffSelected(user) }"
                  @click="selectAssignee(user)"
                >
                  {{ user.name }}
                </view>
              </view>
            </view>
            <view v-if="!staffGroups.length" class="empty">暂无员工</view>
          </view>
        </scroll-view>
        <view class="dialog-actions">
          <button class="outline" size="mini" @click="staffDialogVisible = false">关闭</button>
          <button class="primary" size="mini" @click="staffDialogVisible = false">确定</button>
        </view>
      </view>
    </view>
  </scroll-view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { api } from '../../utils/request'
import store from '../../store'

const tabs = [
  { label: '全部订单', value: 'all' },
  { label: '待生产', value: 'draft' },
  { label: '生产中', value: 'in_progress' },
  { label: '已完成', value: 'completed' }
]
const currentTab = ref('all')
const sortOptions = [
  { label: '最新', value: 'latest' },
  { label: '交期最早', value: 'early' }
]
const currentSort = ref(sortOptions[0])

const statusMeta = {
  draft: { label: '待生产', className: 'pending' },
  pending: { label: '待生产', className: 'pending' },
  in_progress: { label: '生产中', className: 'running' },
  completed: { label: '已完成', className: 'done' },
  cancelled: { label: '已取消', className: 'done' }
}
const orders = ref([])
const loading = ref(false)
const summaryCounts = ref({
  draft: 0,
  in_progress: 0,
  completed: 0
})
const deletingId = ref(0)
const createVisible = ref(false)
const createLoading = ref(false)
const stepCompleting = ref(0)
const createForm = ref(createEmptyForm())
const activeStepIndex = ref(0)
const staffList = ref([])
const staffLoading = ref(false)
const staffDialogVisible = ref(false)
const staffLoaded = ref(false)
const profile = computed(() => store.state.profile || {})
const voltageOptions = ref([])
const voltageLoaded = ref(false)
const voltageLoading = ref(false)
const selectedVoltageLabel = computed(() => {
  if (!createForm.value.voltage) return '请选择电压'
  const target = voltageOptions.value.find((item) => item.value === createForm.value.voltage)
  return target ? target.label : createForm.value
})

function createEmptyForm() {
  return {
    product_name: '',
    model: '',
    voltage: '',
    due_date: '',
    quantity: 1,
    steps: [createDefaultStep(1)]
  }
}
function createDefaultStep(index = 1) {
  return {
    name: `生产步骤${index}`,
    assigned_to: '',
    assignee_name: ''
  }
}
const resetCreateForm = () => {
  createForm.value = createEmptyForm()
}

const parseDateValue = (value, fallback) => {
  if (!value) {
    return fallback
  }
  const ts = Date.parse(value.replace(/-/g, '/'))
  return Number.isNaN(ts) ? fallback : ts
}

const formatStep = (step) => {
  const status = step.status || 'pending'
  return {
    id: step.id,
    name: step.name,
    assigned_to: step.assigned_to,
    assignee_name: step.assignee_name || '',
    status,
    status_label: step.status_label || (status === 'completed' ? '已完成' : '进行中'),
    task_id: step.task_id
  }
}

const normalizeOrder = (item) => {
  const rawStatus = item.order_status || item.status || 'draft'
  const meta = statusMeta[rawStatus] || statusMeta.in_progress
  const steps = (item.steps || []).map(formatStep)
  const completedSteps = item.completed_steps || steps.filter((s) => s.status === 'completed').length
  const totalSteps = item.total_steps || steps.length
  return {
    id: item.id || item.task_id || item.product_id || `${item.order_id || 'task'}-${item.product_name || item.title || 'factory'}`,
    order_status: rawStatus || '',
    pi_number: item.pi_number || '-',
    product_name: item.product_name || item.title || '未命名产品',
    model: item.model || '-',
    voltage: item.voltage || '-',
    quantity: item.quantity ? Number(item.quantity) : 0,
    delivery: item.delivery || item.due_date || item.expected_delivery_at || item.due_at || '待排期',
    customer: item.customer_name || '-',
    status: meta.className,
    status_label: meta.label,
    created_at: item.created_at || item.expected_delivery_at || '',
    steps,
    completed_steps: completedSteps,
    total_steps: totalSteps,
    created_by: item.created_by || null
  }
}

const summaryMap = computed(() => {
  const map = { draft: 0, in_progress: 0, completed: 0 }
  orders.value.forEach((order) => {
    if (map[order.order_status] !== undefined) {
      map[order.order_status] += 1
    }
  })
  return map
})

const updateSummaryFromOrders = (summary) => {
  if (summary) {
    summaryCounts.value = {
      draft: summary.draft || 0,
      in_progress: summary.in_progress || 0,
      completed: summary.completed || 0
    }
    return
  }
  summaryCounts.value = summaryMap.value
}

const fetchOrders = async () => {
  if (loading.value) {
    return
  }
  loading.value = true
  try {
    const res = await api.factoryBoard()
    const items = Array.isArray(res?.items) ? res.items : []
    orders.value = items.map(normalizeOrder)
    updateSummaryFromOrders(res?.summary || null)
  } catch (error) {
    console.error(error)
    uni.showToast({ title: '工厂订单获取失败', icon: 'none' })
  } finally {
    loading.value = false
  }
}

onShow(() => {
  fetchOrders()
  ensureVoltages()
})

const openCreate = () => {
  createVisible.value = true
  if (!createForm.value.steps.length) {
    resetCreateForm()
  }
  ensureStaff()
  ensureVoltages()
}
const closeCreate = () => {
  createVisible.value = false
  resetCreateForm()
}
const onDueDateChange = (e) => {
  createForm.value.due_date = e.detail.value
}
const ensureStaff = async () => {
  if (staffLoaded.value || staffLoading.value) return
  staffLoading.value = true
  try {
    const res = await api.lookupStaff()
    staffList.value = res.items || []
    staffLoaded.value = true
  } catch (error) {
    console.error(error)
  } finally {
    staffLoading.value = false
  }
}

const staffGroups = computed(() => {
  if (!staffList.value.length) {
    return []
  }
  const groups = staffList.value.reduce((acc, user) => {
    const name = user.dept_name || '未分组'
    if (!acc[name]) {
      acc[name] = []
    }
    acc[name].push(user)
    return acc
  }, {})
  return Object.keys(groups).map((name) => ({
    name,
    users: groups[name]
  }))
})
const stepAssigneeLabel = (step) => {
  if (step.assignee_name) return step.assignee_name
  if (step.assigned_to) {
    const target = staffList.value.find((u) => String(u.id) === String(step.assigned_to))
    return target ? target.name : '请选择负责人'
  }
  return '可选负责人'
}
const openAssigneePicker = (index) => {
  activeStepIndex.value = index
  staffDialogVisible.value = true
  ensureStaff()
}
const selectAssignee = (user) => {
  const step = createForm.value.steps[activeStepIndex.value]
  if (step) {
    step.assigned_to = user.id
    step.assignee_name = user.name || ''
  }
}
const isStaffSelected = (user) => {
  const step = createForm.value.steps[activeStepIndex.value] || {}
  return String(step.assigned_to || '') === String(user.id)
}
const addStep = () => {
  createForm.value.steps.push(createDefaultStep(createForm.value.steps.length + 1))
}
const removeStep = (index) => {
  if (createForm.value.steps.length <= 1) {
    uni.showToast({ title: '至少保留一个步骤', icon: 'none' })
    return
  }
  createForm.value.steps.splice(index, 1)
}

const ensureVoltages = async () => {
  if (voltageLoaded.value || voltageLoading.value) return
  voltageLoading.value = true
  try {
    const res = await api.voltages()
    voltageOptions.value = (res.items || [])
      .map((item) => ({ label: item.label || item.value, value: item.value }))
      .filter((item) => item.label && item.value)
    voltageLoaded.value = true
  } catch (error) {
    console.error(error)
  } finally {
    voltageLoading.value = false
  }
}
const onVoltageChange = (e) => {
  const idx = Number(e.detail.value)
  const target = voltageOptions.value[idx]
  if (target) {
    createForm.value.voltage = target.value
  }
}

const submitCreate = async () => {
  if (!createForm.value.product_name) {
    uni.showToast({ title: '请输入产品名称', icon: 'none' })
    return
  }
  if (!createForm.value.quantity || createForm.value.quantity <= 0) {
    uni.showToast({ title: '请输入数量', icon: 'none' })
    return
  }
  const steps = createForm.value.steps
    .map((step) => ({
      name: (step.name || '').trim(),
      assigned_to: step.assigned_to || null
    }))
    .filter((step) => step.name)
  if (!steps.length) {
    uni.showToast({ title: '请至少填写一个生产步骤', icon: 'none' })
    return
  }
  createLoading.value = true
  try {
    await api.createFactoryOrder({
      product_name: createForm.value.product_name,
      model: createForm.value.model,
      voltage: createForm.value.voltage,
      quantity: Number(createForm.value.quantity),
      due_date: createForm.value.due_date || null,
      steps
    })
    uni.showToast({ title: '创建成功', icon: 'success' })
    closeCreate()
    fetchOrders()
  } catch (error) {
    console.error(error)
  } finally {
    createLoading.value = false
  }
}

const summaryStats = computed(() => [
  { label: '待生产', count: summaryCounts.value.draft || 0 },
  { label: '生产中', count: summaryCounts.value.in_progress || 0 },
  { label: '已完成', count: summaryCounts.value.completed || 0 }
])

const displayOrders = computed(() => {
  let list = [...orders.value]
  if (currentTab.value !== 'all') {
    list = list.filter((order) => order.order_status === currentTab.value)
  }
  if (currentSort.value.value === 'early') {
    list.sort((a, b) => parseDateValue(a.delivery, Infinity) - parseDateValue(b.delivery, Infinity))
  } else {
    list.sort((a, b) => parseDateValue(b.created_at, 0) - parseDateValue(a.created_at, 0))
  }
  return list
})

const onSortChange = (e) => {
  currentSort.value = sortOptions[e.detail.value]
  uni.showToast({ title: '排序已更新', icon: 'none' })
}

const canCompleteStep = (order, step) => {
  if (step.status === 'completed') return false
  const userId = profile.value?.id
  if (!userId) return false
  if (step.assigned_to) {
    return String(step.assigned_to) === String(userId)
  }
  return order.created_by && String(order.created_by) === String(userId)
}

const updateLocalOrder = (updatedOrder) => {
  const normalized = normalizeOrder(updatedOrder)
  const idx = orders.value.findIndex((o) => String(o.id) === String(normalized.id))
  if (idx > -1) {
    orders.value.splice(idx, 1, normalized)
  } else {
    orders.value.unshift(normalized)
  }
  summaryCounts.value = summaryMap.value
}

const completeStep = async (order, step) => {
  if (stepCompleting.value) {
    return
  }
  stepCompleting.value = step.id
  try {
    const updated = await api.completeFactoryStep(order.id, step.id)
    updateLocalOrder(updated)
    uni.showToast({ title: '步骤已完成', icon: 'success' })
  } catch (error) {
    console.error(error)
  } finally {
    stepCompleting.value = 0
  }
}

const confirmDelete = (order) => {
  if (!order || !order.id) return
  uni.showModal({
    title: '确认删除',
    content: '删除后工厂订单及其步骤将无法恢复，确认删除？',
    success: (res) => {
      if (res.confirm) {
        deleteOrder(order.id)
      }
    }
  })
}

const deleteOrder = async (orderId) => {
  if (deletingId.value) return
  deletingId.value = orderId
  try {
    await api.deleteFactoryOrder(orderId)
    uni.showToast({ title: '已删除', icon: 'success' })
    fetchOrders()
  } catch (error) {
    console.error(error)
  } finally {
    deletingId.value = 0
  }
}
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx;
  background: #f6f7fb;
}
.header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12rpx;
}
.header .title {
  font-size: 32rpx;
  font-weight: 700;
}
.create-btn {
  background: #1677ff;
  color: #fff;
  border: none;
  border-radius: 24rpx;
  padding: 0 24rpx;
}
.tabs {
  display: flex;
  background: #fff;
  border-radius: 24rpx;
}
.tab {
  flex: 1;
  text-align: center;
  padding: 20rpx 0;
  color: #666;
}
.tab.active {
  color: #1677ff;
  font-weight: 600;
}
.summary {
  display: flex;
  justify-content: space-between;
  margin: 24rpx 0;
}
.summary-item {
  flex: 1;
  background: #fff;
  border-radius: 16rpx;
  padding: 16rpx;
  text-align: center;
  margin-right: 12rpx;
}
.summary-item:last-child {
  margin-right: 0;
}
.count {
  font-size: 36rpx;
  font-weight: 600;
}
.label {
  color: #999;
}
.picker {
  background: #fff;
  border-radius: 16rpx;
  padding: 16rpx;
}
.card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-top: 24rpx;
  position: relative;
}
.card-top {
  display: flex;
  justify-content: space-between;
  gap: 16rpx;
}
.card-info {
  flex: 1;
}
.card-actions {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 12rpx;
}
.title {
  font-size: 30rpx;
  font-weight: 600;
  margin: 8rpx 0;
}
.meta {
  display: flex;
  justify-content: space-between;
  color: #666;
  font-size: 24rpx;
}
.date,
.customer {
  margin-top: 8rpx;
  color: #666;
}
.progress {
  margin-top: 8rpx;
  color: #666;
  font-size: 24rpx;
}
.status {
  padding: 4rpx 16rpx;
  border-radius: 16rpx;
  font-size: 22rpx;
  height: fit-content;
}
.status.pending {
  background: #fff7e6;
  color: #fa8c16;
}
.status.running {
  background: #e6fffb;
  color: #13c2c2;
}
.status.done {
  background: #f6ffed;
  color: #52c41a;
}
.danger-btn {
  background: #fff1f0;
  color: #ff4d4f;
  border: 1rpx solid #ffccc7;
  border-radius: 24rpx;
  margin-top: 4rpx;
}
.steps-panel {
  margin-top: 16rpx;
  background: #f9fafc;
  border-radius: 16rpx;
  padding: 16rpx;
}
.steps-title {
  font-weight: 600;
  margin-bottom: 8rpx;
}
.step-list {
  display: flex;
  flex-direction: column;
  gap: 12rpx;
}
.step-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12rpx;
  background: #fff;
  border-radius: 12rpx;
  padding: 12rpx;
}
.step-info {
  display: flex;
  flex-direction: column;
  gap: 4rpx;
}
.step-name {
  font-weight: 600;
}
.step-owner {
  color: #666;
  font-size: 24rpx;
}
.step-actions {
  display: flex;
  align-items: center;
  gap: 10rpx;
}
.step-status {
  font-size: 24rpx;
  color: #fa8c16;
}
.step-status.completed {
  color: #52c41a;
}
.steps-empty {
  color: #999;
  font-size: 24rpx;
  padding: 8rpx 0;
}
.empty {
  text-align: center;
  color: #999;
  margin-top: 80rpx;
}
.mask {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 32rpx;
  z-index: 1000;
}
.dialog {
  width: 100%;
  background: #fff;
  border-radius: 20rpx;
  padding: 24rpx;
  display: flex;
  flex-direction: column;
  gap: 12rpx;
  max-height: 90vh;
}
.dialog.large {
  max-height: 80vh;
}
.dialog-title {
  font-size: 30rpx;
  font-weight: 700;
}
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: 12rpx;
}
.form-row {
  background: #f6f7fb;
  border-radius: 12rpx;
  padding: 14rpx 16rpx;
  display: flex;
  align-items: center;
  gap: 12rpx;
}
.label {
  width: 140rpx;
  color: #666;
  font-size: 26rpx;
}
.picker-field {
  flex: 1;
  background: #fff;
  border-radius: 10rpx;
  padding: 12rpx;
}
.step-row-header {
  justify-content: space-between;
}
.mini-link {
  background: #e8f0ff;
  color: #1677ff;
  border: none;
  border-radius: 12rpx;
  padding: 8rpx 16rpx;
}
.assignee-field {
  flex: 1;
  background: #fff;
  border-radius: 10rpx;
  padding: 12rpx;
  color: #333;
}
.step-row .assignee-field {
  flex: 1;
}
.step-name-input {
  flex: 1;
  background: #fff;
  border-radius: 10rpx;
  padding: 12rpx;
}
.remove-step-btn {
  background: #fff1f0;
  color: #ff4d4f;
  border: none;
  border-radius: 12rpx;
  padding: 0 12rpx;
}
.dialog-actions {
  display: flex;
  justify-content: flex-end;
  gap: 12rpx;
}
.outline {
  border: 1rpx solid #d6e4ff;
  color: #1677ff;
  background: #fff;
  border-radius: 20rpx;
  padding: 0 24rpx;
}
.primary {
  background: #1677ff;
  color: #fff;
  border: none;
  border-radius: 20rpx;
  padding: 0 28rpx;
}
.staff-scroll {
  max-height: 50vh;
}
.staff-group {
  margin-bottom: 16rpx;
}
.group-title {
  font-weight: 600;
  margin-bottom: 8rpx;
}
.staff-list {
  display: flex;
  flex-wrap: wrap;
  gap: 10rpx;
}
.staff-item {
  padding: 10rpx 16rpx;
  background: #f6f7fb;
  border-radius: 12rpx;
  font-size: 26rpx;
  color: #333;
}
.staff-item.active {
  background: #1677ff;
  color: #fff;
}
.loading {
  text-align: center;
  color: #999;
  padding: 20rpx 0;
}
</style>
