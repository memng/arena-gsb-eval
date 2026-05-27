<template>
  <scroll-view
    scroll-y
    class="page"
    refresher-enabled
    :refresher-triggered="refreshing"
    @refresherrefresh="handleRefresh"
  >
    <view class="profile-card">
      <view class="profile">
        <image class="avatar" :src="avatar" mode="aspectFill"></image>
        <view>
          <view class="hello">你好，{{ greetName }}</view>
          <view class="company">{{ companyName }}</view>
        </view>
      </view>
      <view class="profile-actions">
        <button class="icon-btn" :class="{ 'has-badge': unreadCount }" size="mini" @click="nav('/pages/messages/index')">
          消息
          <text v-if="unreadCount" class="badge">{{ unreadCount }}</text>
        </button>
        <button class="icon-btn primary" size="mini" @click="goCreateOrder">新建订单</button>
      </view>
    </view>

    <view class="search-bar">
      <view class="search-input">
        <input
          v-model="searchKeyword"
          placeholder="请输入关键词搜索"
          confirm-type="search"
          @confirm="handleSearch"
        />
      </view>
      <button class="search-btn" size="mini" @click="handleSearch">搜索</button>
    </view>

    <view class="summary-card">
      <view
        class="summary-item"
        v-for="item in summaryStats"
        :key="item.label"
        :class="{ clickable: !!item.action }"
        @click="item.action && item.action()"
      >
        <view class="summary-label">{{ item.label }}</view>
        <view class="summary-value" :class="{ clickable: !!item.action }">{{ item.value }}</view>
      </view>
    </view>

    <view class="menu-card">
      <view class="menu-grid">
        <view class="menu-item" v-for="entry in quickEntries" :key="entry.title" @click="nav(entry.path)">
          <view class="menu-icon" :style="{ backgroundColor: entry.bg }">
            <image class="menu-icon-image" :src="entry.icon" mode="aspectFit" />
          </view>
          <view class="menu-title">{{ entry.title }}</view>
          <view class="menu-desc">{{ entry.desc }}</view>
        </view>
      </view>
    </view>

    <view class="section-card">
      <view class="section-header">
        <view class="section-title">待办事项 ({{ totalPendingCount }})</view>
        <text class="link" @click="goTaskCenter">查看全部</text>
      </view>
      <view v-if="groupedTasks.length" class="task-list grouped">
        <view class="task-item grouped" v-for="item in groupedTasks" :key="item.type" @click="goTaskCategory(item)">
          <view class="task-title">{{ item.label }}</view>
          <view class="task-count">({{ item.count }})</view>
        </view>
      </view>
      <view v-else class="empty">暂无待办事项</view>
    </view>

  </scroll-view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onPullDownRefresh, onShow } from '@dcloudio/uni-app'
import store from '../../store'
import { api } from '../../utils/request'
import { sortGroupedTaskSummaries, sortTasksByType } from '../../utils/task-order'

const summary = ref({})
const pendingTasks = ref([])
const searchKeyword = ref('')
const intentSummary = ref({ pending: 0, done: 0, lost: 0 })
const orderInProgressCount = ref(0)
const adminReviewCount = ref(0)
const defaultAvatar = '/static/icons/avatar.png'
const refreshing = ref(false)

const iconsBase = '/static/icons'
const customerInspectionListPath = `/pages/tasks/list?mode=initiated&scope=initiated&type=inspection&label=${encodeURIComponent(
  '客户验厂'
)}&create=${encodeURIComponent('/pages/tasks/customer-inspection')}`
const temporaryTaskListPath = `/pages/tasks/list?mode=initiated&scope=initiated&type=temporary&label=${encodeURIComponent(
  '临时任务'
)}&create=${encodeURIComponent('/pages/temp-task/create')}`
const quickEntries = [
  { title: '订单任务', desc: '跟进执行', path: '/pages/order/list', icon: `${iconsBase}/order-task.png`, bg: '#e8f3ff' },
  { title: '客户验厂', desc: '现场反馈', path: customerInspectionListPath, icon: `${iconsBase}/customer-inspection.png`, bg: '#fff3e6' },
  { title: '临时任务', desc: '随手记录', path: temporaryTaskListPath, icon: `${iconsBase}/temp-task.png`, bg: '#fef3f2' },
  { title: '工厂看板', desc: '实时生产', path: '/pages/workbench/factory', icon: `${iconsBase}/factory-board.png`, bg: '#f1faff' },
  { title: '意向订单', desc: '赢单跟进', path: '/pages/intent-order/list', icon: `${iconsBase}/intent-order.png`, bg: '#f3f5ff' },
  { title: '打卡勤助', desc: '考勤统计', path: '/pages/attendance/index', icon: `${iconsBase}/attendance.png`, bg: '#fffbee' }
]

const profile = computed(() => store.state.profile || {})
const isAdminDept = computed(() => {
  const type = profile.value?.dept?.type
  return type === 'operation' || type === 'finance'
})

const fetchOrderInProgressCount = async (summaryPayload = {}) => {
  if (isAdminDept.value) {
    return (summaryPayload.orders && summaryPayload.orders.in_progress) || 0
  }
  try {
    const res = await api.orderList({ status: 'in_progress', page_size: 1 })
    const metaTotal = res.meta && typeof res.meta.total === 'number' ? res.meta.total : null
    if (metaTotal !== null) return metaTotal
    return (res.items || []).length
  } catch (error) {
    console.error('fetch in-progress orders failed', error)
    return (summaryPayload.orders && summaryPayload.orders.in_progress) || 0
  }
}

const fetchData = async () => {
  try {
    const summaryRes = await api.summary()
    summary.value = summaryRes
    const orderCountPromise = fetchOrderInProgressCount(summaryRes)
    const reviewPromise = isAdminDept.value ? api.taskList({ scope: 'review', status: 'waiting_audit' }) : Promise.resolve({ items: [] })
    const reviewTemporaryPromise = isAdminDept.value
      ? api.taskList({ scope: 'review', status: 'waiting_audit', type: 'temporary' })
      : Promise.resolve({ items: [] })
    const [assignedRes, reviewRes, reviewTempRes, intentRes, inProgressOrderCount] = await Promise.all([
      api.taskList({ scope: 'assigned' }),
      reviewPromise,
      reviewTemporaryPromise,
      api.intentOrders({ limit: 3 }),
      orderCountPromise
    ])
    const isActive = (task) => !['completed', 'cancelled'].includes(task.status)
    const mergedTasks = new Map()
    const mergedReview = new Map()
    ;([...(reviewRes.items || []), ...(reviewTempRes.items || [])] || []).filter(isActive).forEach((task) => {
      mergedReview.set(task.id, task)
    })
    adminReviewCount.value = mergedReview.size
    ;(assignedRes.items || []).filter(isActive).forEach((task) => {
      mergedTasks.set(task.id, task)
    })
    mergedReview.forEach((task, id) => {
      if (!mergedTasks.has(id)) mergedTasks.set(id, task)
    })
    const mergedList = Array.from(mergedTasks.values())
    const orderedTasks = sortTasksByType(mergedList)
    pendingTasks.value = orderedTasks
    store.setPendingTasks(orderedTasks)
    const remoteIntentSummary = intentRes.summary || {}
    intentSummary.value = {
      pending: remoteIntentSummary.pending || 0,
      done: remoteIntentSummary.done || 0,
      lost: remoteIntentSummary.lost || 0
    }
    setTaskBadge(mergedList.length)
    orderInProgressCount.value = inProgressOrderCount || 0
  } catch (e) {
    console.error(e)
    setTaskBadge(0)
  }
}

const stopRefresh = () => {
  refreshing.value = false
  uni.stopPullDownRefresh()
}

const handleRefresh = async () => {
  refreshing.value = true
  try {
    await fetchData()
  } finally {
    setTimeout(stopRefresh, 200)
  }
}

onShow(() => {
  fetchData()
})
onPullDownRefresh(handleRefresh)

const greetName = computed(() => profile.value.name || '欢迎')
const companyName = computed(() => {
  if (profile.value.company) return profile.value.company
  if (profile.value.dept && profile.value.dept.name) return profile.value.dept.name
  return '请完善公司信息'
})
const avatar = computed(() => profile.value.avatar_url || defaultAvatar)
const unreadCount = computed(() => store.state.notifications || 0)

const summaryBlock = computed(() => summary.value || {})
const summaryTasks = computed(() => summaryBlock.value.tasks || {})
const intentTotalCount = computed(
  () => (intentSummary.value.pending || 0) + (intentSummary.value.done || 0) + (intentSummary.value.lost || 0)
)

const statusMap = {
  in_progress: '在办',
  waiting_audit: '待审核',
  pending: '待跟进',
  done: '已完成',
  completed: '已完成',
  closed: '已关闭'
}

const totalPendingCount = computed(() => pendingTasks.value.length)

const groupedTasks = computed(() => {
  const map = new Map()
  pendingTasks.value.forEach((task) => {
    const type = task.type || task.type_label || 'task'
    const label = task.type_label || task.type || '任务'
    const prev = map.get(type)
    if (prev) {
      prev.count += 1
    } else {
      map.set(type, { type, label, count: 1 })
    }
  })
  return sortGroupedTaskSummaries(Array.from(map.values()))
})

const statusLabel = (status) => {
  if (!status) return '待跟进'
  return statusMap[status] || status
}

const tabPages = ['/pages/home/index', '/pages/tasks/index', '/pages/messages/index', '/pages/mine/index']

const nav = (url) => {
  if (tabPages.includes(url)) {
    uni.switchTab({ url })
    return
  }
  uni.navigateTo({ url })
}

const setTaskBadge = (count) => {
  try {
    if (count > 0) {
      const text = count > 99 ? '99+' : String(count)
      uni.setTabBarBadge({ index: 1, text })
    } else {
      uni.removeTabBarBadge({ index: 1 })
    }
  } catch (error) {
    console.warn('set task badge failed', error)
  }
}

const goInProgressOrders = () => {
  nav('/pages/order/list?status=in_progress')
}

const goReviewTasks = () => {
  nav('/pages/tasks/list?mode=review')
}

const goIntentOrders = () => {
  nav('/pages/intent-order/list')
}

const summaryStats = computed(() => {
  const stats = [
    { label: '订单进行中', value: orderInProgressCount.value || 0, action: goInProgressOrders }
  ]
  if (isAdminDept.value) {
    stats.push({ label: '待审核任务', value: adminReviewCount.value || 0, action: goReviewTasks })
  }
  stats.push({ label: '意向订单', value: intentTotalCount.value || 0, action: goIntentOrders })
  return stats
})

const goTaskCenter = () => {
  nav('/pages/tasks/index')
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

const goCreateOrder = () => {
  uni.navigateTo({ url: '/pages/order/create' })
}

const goTaskCategory = (item) => {
  const type = item?.type || ''
  const label = item?.label || ''
  const params = [`mode=type`]
  if (type) params.push(`type=${encodeURIComponent(type)}`)
  if (label) params.push(`label=${encodeURIComponent(label)}`)
  const query = params.join('&')
  nav(`/pages/tasks/list?${query}`)
}

const handleSearch = () => {
  if (!searchKeyword.value) {
    uni.showToast({ title: '请输入关键词', icon: 'none' })
    return
  }
  uni.navigateTo({ url: `/pages/order/list?keyword=${encodeURIComponent(searchKeyword.value)}` })
}
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx 32rpx 80rpx;
  background: #f5f6fb;
}
.profile-card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  display: flex;
  justify-content: space-between;
  align-items: center;
  box-shadow: 0 12rpx 32rpx rgba(0, 0, 0, 0.04);
}
.profile {
  display: flex;
  align-items: center;
  gap: 20rpx;
}
.avatar {
  width: 96rpx;
  height: 96rpx;
  border-radius: 48rpx;
  background: #f0f0f0;
}
.hello {
  font-size: 36rpx;
  font-weight: 600;
}
.company {
  color: #999;
  font-size: 24rpx;
}
.profile-actions {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 12rpx;
}
.icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: none;
  background: #f5f7ff;
  color: #1677ff;
  padding: 4rpx 24rpx;
  border-radius: 40rpx;
  font-size: 24rpx;
  position: relative;
  min-width: 120rpx;
  line-height: 1.2;
  overflow: visible;
}
.icon-btn.has-badge {
  padding-right: 44rpx;
}
.icon-btn.primary {
  background: #1677ff;
  color: #fff;
  font-size: 24rpx;
}
.badge {
  position: absolute;
  top: -10rpx;
  right: -6rpx;
  background: #ff4d4f;
  color: #fff;
  font-size: 22rpx;
  border-radius: 20rpx;
  padding: 0 10rpx;
  min-width: 38rpx;
  height: 34rpx;
  text-align: center;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transform: none;
  box-shadow: 0 6rpx 14rpx rgba(255, 77, 79, 0.18);
  z-index: 1;
}
.search-bar {
  margin-top: 32rpx;
  display: flex;
  gap: 16rpx;
}
.search-input {
  flex: 1;
  background: #fff;
  border-radius: 16rpx;
  padding: 12rpx 24rpx;
}
.search-input input {
  width: 100%;
  font-size: 28rpx;
}
.search-btn {
  background: #1677ff;
  color: #fff;
  border: none;
  padding: 0 32rpx;
  border-radius: 16rpx;
}
.summary-card {
  margin-top: 24rpx;
  background: linear-gradient(135deg, #eff4ff, #f6fbff);
  border-radius: 24rpx;
  padding: 32rpx;
  display: flex;
  justify-content: space-between;
  gap: 12rpx;
}
.summary-item {
  flex: 1;
  text-align: center;
  border-radius: 20rpx;
  padding: 8rpx 0;
}
.summary-item.clickable {
  background: #fff;
  box-shadow: 0 8rpx 18rpx rgba(22, 119, 255, 0.08);
}
.summary-label {
  color: #8c8c8c;
  font-size: 24rpx;
}
.summary-value {
  font-size: 40rpx;
  font-weight: 700;
  margin-top: 12rpx;
}
.summary-value.clickable {
  color: #1677ff;
}
.menu-card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-top: 24rpx;
}
.menu-grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 20rpx;
}
.menu-item {
  padding: 24rpx;
  border-radius: 20rpx;
  background: #f7f8fa;
}
.menu-icon {
  width: 96rpx;
  height: 96rpx;
  border-radius: 24rpx;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 16rpx;
}
.menu-icon-image {
  width: 60rpx;
  height: 60rpx;
  display: block;
}
.menu-title {
  font-size: 30rpx;
  font-weight: 600;
}
.menu-desc {
  font-size: 24rpx;
  color: #8c8c8c;
  margin-top: 4rpx;
}
.section-card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-top: 32rpx;
}
.section-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 16rpx;
}
.section-title {
  font-size: 32rpx;
  font-weight: 600;
}
.link {
  color: #1677ff;
  font-size: 24rpx;
}
.task-list.grouped {
  display: flex;
  flex-direction: column;
  gap: 16rpx;
}
.task-item.grouped {
  display: flex;
  justify-content: space-between;
  align-items: center;
  border: 1rpx solid #f0f0f0;
  border-radius: 18rpx;
  padding: 20rpx;
  background: #f9fbff;
}
.task-item.grouped .task-title {
  font-size: 28rpx;
  font-weight: 600;
  color: #1f1f1f;
}
.task-item.grouped .task-count {
  font-size: 26rpx;
  color: #1677ff;
  font-weight: 700;
}
.empty {
  text-align: center;
  color: #999;
  padding: 32rpx 0;
}
</style>
