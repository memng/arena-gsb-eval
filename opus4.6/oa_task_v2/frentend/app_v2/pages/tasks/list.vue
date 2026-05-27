<template>
  <scroll-view scroll-y class="page">
    <view class="intro-card">
      <view>
        <view class="intro-title">{{ pageTitle }}</view>
        <view class="intro-desc">{{ pageDesc }}</view>
      </view>
      <view v-if="showCreateButton || showAllButton" class="intro-actions">
        <button v-if="showAllButton" class="outline-btn" size="mini" @click="viewAllTasks">所有任务</button>
        <button v-if="showCreateButton" class="create-btn" size="mini" @click="createTask">新增</button>
      </view>
    </view>

    <view class="search-bar">
      <input
        v-model="keyword"
        class="search-input"
        placeholder="请输入关键词搜索"
        confirm-type="search"
        @confirm="fetchTasks"
      />
      <button class="search-btn" size="mini" @click="fetchTasks">搜索</button>
    </view>

    <view class="task-list">
      <view v-for="task in formattedTasks" :key="task.id" class="task-card">
        <view class="task-head">
          <view>
            <view class="task-title">{{ task.title }}</view>
            <view class="task-type">{{ task.type }}</view>
          </view>
          <view class="task-status" :class="task.status">{{ task.statusLabel }}</view>
        </view>
        <view class="task-body">
          <view class="task-desc">{{ task.desc }}</view>
          <view class="meta">
            <text>执行人：{{ task.owner || '待分配' }}</text>
            <text>截止：{{ task.deadline || '待定' }}</text>
          </view>
          <view class="meta secondary" v-if="task.orderPi">
            <text>订单：{{ task.orderPi }}</text>
            <text>{{ task.customer || '' }}</text>
          </view>
        </view>
        <view class="task-actions">
          <button v-if="!isInitiatedScope" class="outline" size="mini" @click="openTask(task)">详情</button>
          <button class="outline" size="mini" @click="openOrder(task)">订单详情</button>
          <button
            v-if="task.status !== 'waiting_audit'"
            class="outline"
            size="mini"
            :loading="transferLoading && transferTargetId === task.id"
            @click="openTransfer(task)"
          >
            转出
          </button>
          <button class="primary" size="mini" @click="handlePrimary(task)">{{ primaryLabel }}</button>
        </view>
      </view>
      <view v-if="!formattedTasks.length && !loading" class="empty">暂无任务</view>
      <view v-if="loading" class="loading">加载中...</view>
    </view>
  </scroll-view>
</template>

<script setup>
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import store from '../../store'
import { api } from '../../utils/request'
import { sortTasksByType } from '../../utils/task-order'

const mode = ref('order')
const orderId = ref('')
const orderPi = ref('')
const typeFilter = ref('')
const typeLabel = ref('')
const scope = ref('assigned')
const createPath = ref('')
const keyword = ref('')
const tasks = ref([])
const loading = ref(false)
const hasLoaded = ref(false)
const transferLoading = ref(false)
const transferTargetId = ref(null)
const staffOptions = ref([])
const staffLoaded = ref(false)
const profile = computed(() => store.state.profile || {})
const isAdminDept = computed(() => {
  const type = profile.value?.dept?.type
  return type === 'operation' || type === 'finance'
})
const isAllScope = computed(() => scope.value === 'all')
const adminAllTypes = ['inspection', 'temporary']
const showAllButton = computed(
  () => isAdminDept.value && adminAllTypes.includes(typeFilter.value) && !isAllScope.value
)

const statusMap = {
  pending: '待处理',
  in_progress: '进行中',
  waiting_audit: '提交审核',
  completed: '已完成',
  rejected: '已驳回'
}

const isInitiatedScope = computed(
  () => (scope.value === 'initiated' || mode.value === 'initiated') && !isAllScope.value
)

const pageTitle = computed(() => {
  if (typeLabel.value && isAllScope.value) return `${typeLabel.value}（全部）`
  if (isInitiatedScope.value && typeLabel.value) return `${typeLabel.value}（我发起的）`
  if (isInitiatedScope.value) return '我发起的任务'
  if (mode.value === 'factory') return '工厂订单任务'
  if (mode.value === 'temporary') return '临时任务'
  if (mode.value === 'review') return '审核任务'
  if (mode.value === 'type') return typeLabel.value || '任务列表'
  return orderPi.value ? `订单 ${orderPi.value}` : '订单任务'
})

const pageDesc = computed(() => {
  if (typeLabel.value && isAllScope.value) return `全部${typeLabel.value}任务`
  if (isInitiatedScope.value && typeLabel.value) return `我发起的${typeLabel.value}列表`
  if (isInitiatedScope.value) return '我发起的任务列表'
  if (mode.value === 'factory') return '与你相关的工厂订单任务'
  if (mode.value === 'temporary') return '分配给你的临时任务'
  if (mode.value === 'review') return '提交审核的任务列表'
  if (mode.value === 'type') return typeLabel.value ? `${typeLabel.value}相关任务` : '任务列表'
  return orderPi.value ? `该订单下的任务（${orderPi.value}）` : '与你相关的订单任务'
})

const showCreateButton = computed(() => Boolean(createPath.value))

const primaryLabel = computed(() => {
  if (mode.value === 'review') return '审核'
  if (isInitiatedScope.value) return '详情'
  return '处理'
})

const formatInspectionDesc = (task = {}) => {
  const payload = task.payload || {}
  const parts = []
  if (payload.visit_date) {
    parts.push(`看厂：${payload.visit_date}${payload.visit_time ? ` ${payload.visit_time}` : ''}`)
  }
  if (payload.content) {
    parts.push(payload.content)
  }
  if (payload.requirement) {
    parts.push(`需求：${payload.requirement}`)
  }
  return parts.filter(Boolean).join(' | ')
}

const formattedTasks = computed(() =>
  tasks.value.map((item) => {
    const baseDesc = item.description || item.requirement || '请按要求执行'
    const inspectionDesc = item.type === 'inspection' ? formatInspectionDesc(item) || baseDesc : baseDesc
    return {
      id: item.id,
      assigned_to: item.assigned_to,
      orderId: item.order_id,
      title: item.title || item.type_label || '任务',
      type: item.type_label || item.type || '任务类型',
      status: item.status || 'pending',
      statusLabel: item.status_label || statusMap[item.status] || '处理中',
      owner: item.assignee_name || item.creator_name || '待分配',
      deadline: item.due_at || item.deadline,
      desc: inspectionDesc,
      orderPi: item.pi_number || item.order_pi || '',
      customer: item.customer_name || ''
    }
  })
)
const shouldSortCompletedLast = computed(
  () => adminAllTypes.includes(typeFilter.value) || mode.value === 'temporary'
)
const isCompletedStatus = (status = '') => ['completed', 'done'].includes(status)
const createdAtValue = (task = {}) => {
  const raw =
    task.created_at ||
    task.createdAt ||
    task.created ||
    task.created_time ||
    task.createdTime ||
    ''
  const ts = raw ? new Date(raw.replace(/-/g, '/')).getTime() : NaN
  if (!Number.isNaN(ts)) return ts
  return Number(task.id || 0)
}
const sortTasksForPage = (items = []) => {
  if (!shouldSortCompletedLast.value) {
    return sortTasksByType(items || [])
  }
  const list = [...(items || [])]
  list.sort((a, b) => {
    const aCompleted = isCompletedStatus(a.status)
    const bCompleted = isCompletedStatus(b.status)
    if (aCompleted !== bCompleted) return aCompleted ? 1 : -1
    const aCreated = createdAtValue(a)
    const bCreated = createdAtValue(b)
    if (aCreated !== bCreated) return bCreated - aCreated
    return Number(b.id || 0) - Number(a.id || 0)
  })
  return list
}

const buildParams = () => {
  const params = {}
  if (keyword.value) {
    params.keyword = keyword.value
  }
  if (scope.value && scope.value !== 'all') {
    params.scope = scope.value
  } else if (!scope.value) {
    params.scope = 'assigned'
  }
  if (mode.value === 'review') {
    params.scope = 'review'
    params.status = 'waiting_audit'
  }

  if (mode.value === 'order') {
    params.category = 'order'
    if (orderId.value) {
      params.order_id = orderId.value
    }
  }
  if (typeFilter.value) {
    params.type = typeFilter.value
  } else {
    if (mode.value === 'factory') {
      params.type = 'factory_order'
    }
    if (mode.value === 'temporary') {
      params.type = 'temporary'
    }
  }
  return params
}

const fetchTasks = async () => {
  loading.value = true
  try {
    if (mode.value === 'review') {
      const baseParams = { scope: 'review', status: 'waiting_audit' }
      const [res, tempRes] = await Promise.all([
        api.taskList(baseParams),
        api.taskList({ ...baseParams, type: 'temporary' })
      ])
      const merged = new Map()
      ;[...(res.items || []), ...(tempRes.items || [])].forEach((task) => {
        if (!merged.has(task.id)) merged.set(task.id, task)
      })
      tasks.value = sortTasksForPage(Array.from(merged.values()))
    } else {
      const res = await api.taskList(buildParams())
      tasks.value = sortTasksForPage(res.items || [])
    }
  } catch (error) {
    console.error(error)
  } finally {
    loading.value = false
  }
}

const openTask = (task) => {
  uni.navigateTo({ url: `/pages/tasks/detail?id=${task.id}` })
}

const openOrder = (task) => {
  if (!task.orderId) {
    uni.showToast({ title: '暂无订单信息', icon: 'none' })
    return
  }
  uni.navigateTo({ url: `/pages/order/detail?id=${task.orderId}` })
}

const handlePrimary = (task) => {
  openTask(task)
}

const createTask = () => {
  if (!createPath.value) return
  uni.navigateTo({ url: createPath.value })
}

const viewAllTasks = () => {
  if (!allTasksPath.value) return
  uni.navigateTo({ url: allTasksPath.value })
}

const ensureStaffLoaded = async () => {
  if (staffLoaded.value) return
  try {
    const res = await api.lookupStaff()
    staffOptions.value = res.items || []
    staffLoaded.value = true
  } catch (error) {
    console.error(error)
    uni.showToast({ title: '成员列表获取失败', icon: 'none' })
  }
}

const openTransfer = async (task) => {
  if (!task?.id || task.status === 'waiting_audit') return
  const taskId = task.id
  await ensureStaffLoaded()
  if (!staffLoaded.value) return
  const candidates = (staffOptions.value || []).filter((user) => user && user.id && user.id !== task.assigned_to)
  if (!candidates.length) {
    uni.showToast({ title: '暂无可转出成员', icon: 'none' })
    return
  }
  const MAX_ACTION_SHEET_ITEMS = 6
  if (candidates.length <= MAX_ACTION_SHEET_ITEMS) {
    uni.showActionSheet({
      itemList: candidates.map((item) => item.name || '成员'),
      success: (res) => {
        const target = candidates[res.tapIndex]
        if (target?.id) {
          doTransfer(taskId, target.id)
        }
      },
      fail: () => {
        uni.showToast({ title: '无法打开转出列表', icon: 'none' })
      }
    })
    return
  }
  const params = [
    'mode=direct',
    'operation=pick',
    `eventKey=${encodeURIComponent(`task-transfer-${taskId}-${Date.now()}`)}`,
    `title=${encodeURIComponent('选择转出成员')}`
  ]
  if (task.assigned_to) {
    params.push(`exclude=${task.assigned_to}`)
  }
  const eventKey = decodeURIComponent(params.find((item) => item.startsWith('eventKey='))?.split('=')[1] || '')
  if (eventKey) {
    uni.$once(eventKey, (payload = {}) => {
      if (payload.id) {
        doTransfer(taskId, payload.id)
      }
    })
  }
  uni.navigateTo({
    url: `/pages/messages/contact-select?${params.join('&')}`,
    events: {
      memberPicked: (payload = {}) => {
        if (payload.id) {
          doTransfer(taskId, payload.id)
        }
      }
    },
    fail: () => {
      uni.showToast({ title: '无法打开转出列表', icon: 'none' })
    }
  })
}

const doTransfer = async (taskId, userId) => {
  transferTargetId.value = taskId
  transferLoading.value = true
  try {
    await api.assignTask(taskId, { assigned_to: userId })
    uni.showToast({ title: '已转出', icon: 'success' })
    await fetchTasks()
  } catch (error) {
    uni.showToast({ title: '转出失败', icon: 'none' })
  } finally {
    transferLoading.value = false
    transferTargetId.value = null
  }
}

const allTasksPath = computed(() => {
  if (!showAllButton.value) return ''
  const label = typeLabel.value || (typeFilter.value === 'inspection' ? '客户验厂' : '临时任务')
  const params = [
    `mode=type`,
    `scope=all`,
    `type=${encodeURIComponent(typeFilter.value)}`,
    `label=${encodeURIComponent(label)}`
  ]
  if (createPath.value) {
    params.push(`create=${encodeURIComponent(createPath.value)}`)
  }
  return `/pages/tasks/list?${params.join('&')}`
})

const setupPage = () => {
  uni.setNavigationBarTitle({ title: pageTitle.value })
}

onLoad((query) => {
  mode.value = query.mode || 'order'
  orderId.value = query.orderId || ''
  orderPi.value = query.pi ? decodeURIComponent(query.pi) : ''
  typeFilter.value = query.type ? decodeURIComponent(query.type) : ''
  typeLabel.value = query.label ? decodeURIComponent(query.label) : ''
  scope.value = query.scope || 'assigned'
  createPath.value = query.create ? decodeURIComponent(query.create) : ''
  setupPage()
  fetchTasks().finally(() => {
    hasLoaded.value = true
  })
})

onShow(() => {
  if (hasLoaded.value) {
    fetchTasks()
  }
})
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx;
  box-sizing: border-box;
  background: #f5f7fb;
  min-height: 100vh;
}
.intro-card {
  background: #fff;
  border-radius: 20rpx;
  padding: 22rpx;
  box-shadow: 0 10rpx 24rpx rgba(0, 0, 0, 0.04);
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
}
.intro-actions {
  display: flex;
  gap: 12rpx;
  align-items: center;
}
.intro-title {
  font-size: 30rpx;
  font-weight: 700;
  color: #1f1f1f;
}
.intro-desc {
  margin-top: 6rpx;
  color: #7b7b7b;
  font-size: 24rpx;
}
.create-btn {
  background: #1677ff;
  color: #fff;
  border-radius: 16rpx;
  padding: 12rpx 20rpx;
}
.outline-btn {
  border: 1rpx solid #d6e4ff;
  color: #1677ff;
  border-radius: 16rpx;
  padding: 10rpx 18rpx;
  background: #fff;
}
.search-bar {
  margin-top: 20rpx;
  display: flex;
  gap: 12rpx;
}
.search-input {
  flex: 1;
  background: #fff;
  border-radius: 16rpx;
  padding: 18rpx 24rpx;
}
.search-btn {
  background: #1677ff;
  color: #fff;
  border-radius: 16rpx;
  border: none;
  padding: 0 30rpx;
}
.task-list {
  margin-top: 20rpx;
}
.task-card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-bottom: 18rpx;
  box-shadow: 0 10rpx 24rpx rgba(0, 0, 0, 0.04);
}
.task-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.task-title {
  font-size: 30rpx;
  font-weight: 600;
}
.task-type {
  font-size: 24rpx;
  color: #999;
  margin-top: 6rpx;
}
.task-status {
  padding: 6rpx 20rpx;
  border-radius: 20rpx;
  font-size: 22rpx;
  background: #f0f5ff;
  color: #1677ff;
}
.task-status.completed {
  background: #f6ffed;
  color: #52c41a;
}
.task-status.waiting_audit {
  background: #fff7e6;
  color: #fa8c16;
}
.task-body {
  margin-top: 12rpx;
}
.task-desc {
  font-size: 26rpx;
  color: #666;
}
.meta {
  margin-top: 12rpx;
  font-size: 24rpx;
  color: #8c8c8c;
  display: flex;
  justify-content: space-between;
}
.meta.secondary {
  font-size: 22rpx;
  color: #bfbfbf;
}
.task-actions {
  display: flex;
  justify-content: flex-end;
  gap: 16rpx;
  margin-top: 20rpx;
}
.outline {
  border: 1rpx solid #d6e4ff;
  color: #1677ff;
  background: #fff;
  border-radius: 28rpx;
  padding: 0 24rpx;
}
.primary {
  background: #1677ff;
  color: #fff;
  border: none;
  border-radius: 28rpx;
  padding: 0 32rpx;
}
.empty {
  text-align: center;
  color: #999;
  padding: 40rpx 0;
}
.loading {
  text-align: center;
  color: #999;
  padding: 24rpx 0;
}
</style>
