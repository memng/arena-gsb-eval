<template>
  <view class="page">
    <view class="filter">
      <input v-model="keyword" placeholder="搜索PI或客户" />
      <picker :range="statusOptions" range-key="label" @change="onStatusChange">
        <view class="status">{{ currentStatus.label }}</view>
      </picker>
    </view>
    <scroll-view scroll-y class="list">
      <view class="list-content">
        <view v-if="orders.length" class="fold-bar" @click="toggleOrders">
          <view class="fold-text">{{ orderListCollapsed ? '展开订单列表' : '收起订单列表' }}</view>
          <text class="fold-arrow" :class="{ open: !orderListCollapsed }">▾</text>
        </view>
        <template v-if="!orderListCollapsed">
          <order-card v-for="item in orders" :key="item.id" :order="item" @click="openDetail(item)" />
          <view v-if="!orders.length" class="empty">暂无订单</view>
        </template>
        <view v-if="canViewSalesRanking" class="ranking-card">
          <view class="ranking-header">
            <view class="ranking-title">销售部订单总额排名</view>
            <text class="link" @click="fetchSalesRanking">刷新</text>
          </view>
          <view class="ranking-filters">
            <picker mode="selector" :range="currencyOptions" range-key="label" :value="currencyPickerIndex" @change="onCurrencyChange">
              <view class="filter-chip">币种：{{ rankingCurrencyLabel }}</view>
            </picker>
            <picker mode="date" :value="rankingStartDate" @change="onStartDateChange">
              <view class="filter-chip">开始：{{ rankingStartDate }}</view>
            </picker>
            <picker mode="date" :value="rankingEndDate" @change="onEndDateChange">
              <view class="filter-chip">结束：{{ rankingEndDate }}</view>
            </picker>
          </view>
          <view v-if="rankingNote" class="ranking-note">{{ rankingNote }}</view>
          <view v-if="rankingLoading" class="empty">排名加载中...</view>
          <view v-else-if="salesRanking.length" class="ranking-list">
            <view class="ranking-item" v-for="item in salesRanking" :key="item.user_id">
              <view class="rank-badge">#{{ item.rank }}</view>
              <image class="ranking-avatar" :src="item.avatar_url || defaultAvatar" mode="aspectFill" />
              <view class="ranking-info">
                <view class="ranking-name">{{ item.name || '未命名' }}</view>
                <view v-if="item.departments && item.departments.length" class="ranking-dept">{{ item.departments.join(' / ') }}</view>
              </view>
              <view class="ranking-amount">
                <view class="ranking-value">{{ item.total_amount || 0 }} {{ rankingCurrency }}</view>
                <view class="ranking-count">订单数 {{ item.order_count || 0 }}</view>
              </view>
            </view>
          </view>
          <view v-else class="empty">暂无排名数据</view>
        </view>
      </view>
    </scroll-view>
  </view>
</template>

<script setup>
import { ref, watch, computed } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { api } from '../../utils/request'
import OrderCard from '../../components/OrderCard.vue'
import store from '../../store'

const orders = ref([])
const orderListCollapsed = ref(false)
const keyword = ref('')
const statusOptions = [
  { label: '全部', value: '' },
  { label: '进行中', value: 'in_progress' },
  { label: '已完成', value: 'completed' },
  { label: '草稿', value: 'draft' }
]
const currentStatus = ref(statusOptions[0])
const profile = computed(() => store.state.profile || {})
const defaultAvatar = '/static/icons/avatar.png'
const allowedRankingCodes = ['sales', 'finance', 'admin']
const canViewSalesRanking = computed(() => {
  const codes = new Set()
  const dept = profile.value?.dept || {}
  if (dept.code) codes.add(String(dept.code).toLowerCase())
  if (dept.type) codes.add(String(dept.type).toLowerCase())
  const departments = profile.value?.departments || []
  departments.forEach((item) => {
    if (item.code) codes.add(String(item.code).toLowerCase())
    if (item.type) codes.add(String(item.type).toLowerCase())
  })
  return Array.from(codes).some((code) => allowedRankingCodes.includes(code))
})
const formatDate = (date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}
const today = new Date()
const oneYearAgo = new Date()
oneYearAgo.setFullYear(oneYearAgo.getFullYear() - 1)
const rankingStartDate = ref(formatDate(oneYearAgo))
const rankingEndDate = ref(formatDate(today))
const rankingCurrency = ref('USD')
const currencyOptions = ref([{ label: 'USD', value: 'USD', isDefault: true }])
const currenciesLoaded = ref(false)
const rankingLoading = ref(false)
const salesRanking = ref([])
const rankingNote = ref('')
const currencyPickerIndex = computed(() => {
  const idx = currencyOptions.value.findIndex((item) => item.value === rankingCurrency.value)
  return idx >= 0 ? idx : 0
})
const rankingCurrencyLabel = computed(() => {
  const match = currencyOptions.value.find((item) => item.value === rankingCurrency.value)
  return match ? match.label : rankingCurrency.value
})

const dueTimestamp = (value) => {
  if (!value) return Number.POSITIVE_INFINITY
  const ts = Date.parse(String(value).replace(/-/g, '/'))
  return Number.isNaN(ts) ? Number.POSITIVE_INFINITY : ts
}

const isCompletedOrder = (status) => {
  const normalized = String(status || '').toLowerCase()
  return normalized === 'completed' || normalized === 'done'
}

const fetchOrders = async () => {
  const res = await api.orderList({ keyword: keyword.value, status: currentStatus.value.value })
  const items = res.items || []
  // keep ids as string to avoid precision loss in large bigint ids
  orders.value = items
    .slice()
    .sort((a, b) => {
      const aCompleted = isCompletedOrder(a.status)
      const bCompleted = isCompletedOrder(b.status)
      if (aCompleted !== bCompleted) {
        return aCompleted ? 1 : -1
      }
      return dueTimestamp(a.expected_delivery_at) - dueTimestamp(b.expected_delivery_at)
    })
    .map((item) => ({
      ...item,
      id: item.id != null ? String(item.id) : ''
    }))
}

watch(keyword, fetchOrders)

const onStatusChange = (e) => {
  currentStatus.value = statusOptions[e.detail.value]
  fetchOrders()
}

const loadCurrencies = async () => {
  if (currenciesLoaded.value) return
  try {
    const res = await api.currencies()
    const list = res.items || res.currencies || []
    if (list.length) {
      currencyOptions.value = list.map((item) => ({
        value: item.code,
        label: item.name ? `${item.code} (${item.name})` : item.code,
        isDefault: item.is_default
      }))
      const preferred = currencyOptions.value.find((item) => item.value === rankingCurrency.value)
        || currencyOptions.value.find((item) => item.isDefault)
        || currencyOptions.value[0]
      if (preferred) {
        rankingCurrency.value = preferred.value
      }
    }
    currenciesLoaded.value = true
  } catch (error) {
    console.error('load currencies failed', error)
  }
}

const fetchSalesRanking = async () => {
  if (!canViewSalesRanking.value) {
    salesRanking.value = []
    rankingNote.value = ''
    return
  }
  await loadCurrencies()
  rankingLoading.value = true
  try {
    const res = await api.salesRanking({
      start_date: rankingStartDate.value,
      end_date: rankingEndDate.value,
      currency: rankingCurrency.value
    })
    salesRanking.value = res.items || []
    rankingNote.value = res.note || ''
    if (res.currency) {
      rankingCurrency.value = res.currency
    }
    if (res.range) {
      if (res.range.start_date) rankingStartDate.value = res.range.start_date
      if (res.range.end_date) rankingEndDate.value = res.range.end_date
    }
  } catch (error) {
    console.error('fetch sales ranking failed', error)
  } finally {
    rankingLoading.value = false
  }
}

const onCurrencyChange = (event) => {
  const index = Number(event?.detail?.value ?? 0)
  const target = currencyOptions.value[index]
  if (!target) return
  rankingCurrency.value = target.value
  fetchSalesRanking()
}

const onStartDateChange = (event) => {
  const value = event?.detail?.value
  if (!value) return
  rankingStartDate.value = value
  if (new Date(rankingStartDate.value) > new Date(rankingEndDate.value)) {
    rankingEndDate.value = rankingStartDate.value
  }
  fetchSalesRanking()
}

const onEndDateChange = (event) => {
  const value = event?.detail?.value
  if (!value) return
  rankingEndDate.value = value
  if (new Date(rankingEndDate.value) < new Date(rankingStartDate.value)) {
    rankingStartDate.value = rankingEndDate.value
  }
  fetchSalesRanking()
}

const openDetail = (order) => {
  if (!order?.id) {
    uni.showToast({ title: '订单ID缺失', icon: 'none' })
    return
  }
  const orderId = encodeURIComponent(String(order.id))
  if (order.status === 'draft') {
    uni.navigateTo({ url: `/pages/order/create?orderId=${orderId}&mode=edit` })
  } else {
    uni.navigateTo({ url: `/pages/order/detail?id=${orderId}` })
  }
}

onLoad((options) => {
  if (options && options.keyword) {
    keyword.value = decodeURIComponent(options.keyword)
  }
  if (options && options.status) {
    const matched = statusOptions.find((item) => item.value === options.status)
    if (matched) {
      currentStatus.value = matched
    }
  }
  fetchOrders()
})

onShow(() => {
  const needRefresh = uni.getStorageSync('ORDER_NEED_REFRESH')
  if (needRefresh) {
    uni.removeStorageSync('ORDER_NEED_REFRESH')
    fetchOrders()
  }
  fetchSalesRanking()
})

watch(canViewSalesRanking, (allowed) => {
  if (allowed) {
    fetchSalesRanking()
  } else {
    salesRanking.value = []
    rankingNote.value = ''
  }
})

const toggleOrders = () => {
  orderListCollapsed.value = !orderListCollapsed.value
}
</script>

<style scoped lang="scss">
.page {
  height: 100vh;
  display: flex;
  flex-direction: column;
}
.filter {
  padding: 20rpx 28rpx;
  display: flex;
  gap: 16rpx;
  background: #fff;
}
input {
  flex: 1;
  background: #f5f5f5;
  border-radius: 12rpx;
  padding: 16rpx;
}
.status {
  width: 160rpx;
  text-align: center;
  background: #f5f5f5;
  border-radius: 12rpx;
  padding: 16rpx 0;
}
.list {
  flex: 1;
  padding: 0 0 24rpx 0;
}
.list-content {
  padding: 0 28rpx 0 24rpx;
  box-sizing: border-box;
}
.fold-bar {
  padding: 12rpx 4rpx;
  display: flex;
  align-items: center;
  justify-content: space-between;
  color: #1677ff;
  font-size: 26rpx;
}
.fold-text {
  font-weight: 600;
}
.fold-arrow {
  display: inline-block;
  transition: transform 0.2s ease;
}
.fold-arrow.open {
  transform: rotate(180deg);
}
.empty {
  text-align: center;
  color: #999;
  padding-top: 60rpx;
}
.ranking-card {
  margin-top: 24rpx;
  background: #fff;
  border-radius: 18rpx;
  padding: 20rpx;
}
.ranking-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12rpx;
}
.ranking-title {
  font-size: 30rpx;
  font-weight: 600;
}
.link {
  color: #1677ff;
  font-size: 24rpx;
}
.ranking-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 12rpx;
  margin-bottom: 12rpx;
}
.filter-chip {
  background: #f6f7fb;
  border-radius: 14rpx;
  padding: 10rpx 16rpx;
  font-size: 24rpx;
  color: #555;
}
.ranking-note {
  font-size: 24rpx;
  color: #8c8c8c;
  margin-bottom: 12rpx;
}
.ranking-list {
  display: flex;
  flex-direction: column;
  gap: 14rpx;
}
.ranking-item {
  display: flex;
  align-items: center;
  background: #f7f8fa;
  border-radius: 18rpx;
  padding: 14rpx 16rpx;
}
.rank-badge {
  width: 60rpx;
  text-align: center;
  font-weight: 700;
  color: #1677ff;
  font-size: 28rpx;
}
.ranking-avatar {
  width: 72rpx;
  height: 72rpx;
  border-radius: 36rpx;
  background: #e8e8e8;
  margin-right: 12rpx;
}
.ranking-info {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}
.ranking-name {
  font-size: 28rpx;
  font-weight: 600;
  color: #1f1f1f;
}
.ranking-dept {
  font-size: 22rpx;
  color: #999;
}
.ranking-amount {
  text-align: right;
}
.ranking-value {
  font-size: 30rpx;
  font-weight: 700;
  color: #1677ff;
}
.ranking-count {
  font-size: 22rpx;
  color: #999;
}
</style>
