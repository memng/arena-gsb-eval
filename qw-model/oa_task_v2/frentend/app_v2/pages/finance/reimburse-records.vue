<template>
  <scroll-view scroll-y class="page">
    <view class="topbar">
      <view class="title">报销记录</view>
      <button class="text-btn" size="mini" :loading="loading" @click="fetchRecords">刷新</button>
    </view>

    <view v-if="!loading && !records.length" class="empty">暂无报销记录</view>

    <view class="card" v-for="item in records" :key="item.id">
      <view class="row">
        <view class="type">{{ typeLabel(item.type) }}</view>
        <view class="status" :class="item.status">{{ statusLabel(item.status) }}</view>
      </view>
      <view class="amount">￥{{ formatAmount(item.amount) }}</view>
      <view class="remark">说明：{{ item.remark || '无' }}</view>
      <view class="timeline">
        <view class="step">
          <view class="dot done"></view>
          <view>
            <view class="step-title">提交申请</view>
            <view class="time">{{ formatDate(item.created_at) }}</view>
          </view>
        </view>
        <view class="step">
          <view class="dot" :class="item.status === 'pending' ? 'pending' : 'done'"></view>
          <view>
            <view class="step-title">审批{{ stepLabel(item.status) }}</view>
            <view class="time">{{ approvalText(item) }}</view>
          </view>
        </view>
      </view>
      <view class="receipt" v-if="item.receipt_url">
        <text class="receipt-label">票据：</text>
        <text class="receipt-link" @click="previewReceipt(item.receipt_url)">{{ item.receipt_name || '查看票据' }}</text>
      </view>
    </view>
  </scroll-view>
</template>

<script setup>
import { ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { api, resolveAssetUrl } from '../../utils/request'

const loading = ref(false)
const records = ref([])

const typeLabel = (type) => {
  if (type === 'travel') return '差旅费用'
  if (type === 'purchase') return '采购费用'
  return '其他费用'
}

const statusLabel = (status) => {
  if (status === 'approved') return '已通过'
  if (status === 'rejected') return '已驳回'
  return '审批中'
}

const formatAmount = (amount) => {
  const value = Number(amount || 0)
  return value.toFixed(2)
}

const formatDate = (value) => {
  if (!value) return '--'
  return value.slice(0, 16)
}

const stepLabel = (status) => {
  if (status === 'approved') return '通过'
  if (status === 'rejected') return '结果'
  return '状态'
}

const approvalText = (item) => {
  if (item.status === 'approved') {
    return `通过 · ${formatDate(item.approved_at)}`
  }
  if (item.status === 'rejected') {
    return `已驳回 · ${formatDate(item.approved_at)}`
  }
  return '等待审批'
}

const previewReceipt = (url) => {
  if (!url) return
  uni.previewImage({ urls: [url] })
}

const fetchRecords = async () => {
  loading.value = true
  try {
    const res = await api.reimburseList()
    const items = res.items || []
    records.value = items.map((item) => ({
      ...item,
      receipt_url: resolveAssetUrl(item.receipt_url)
    }))
  } catch (error) {
    records.value = []
  } finally {
    loading.value = false
  }
}

onShow(fetchRecords)
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx;
  background: #f6f7fb;
}
.topbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 20rpx;
}
.title {
  font-size: 32rpx;
  font-weight: 600;
}
.text-btn {
  padding: 10rpx 24rpx;
  color: #1677ff;
  background: #e9f3ff;
}
.card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-bottom: 24rpx;
  box-shadow: 0 6rpx 20rpx rgba(0, 0, 0, 0.04);
}
.row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12rpx;
}
.type {
  font-size: 30rpx;
  font-weight: 600;
}
.status {
  font-size: 26rpx;
}
.status.pending {
  color: #faad14;
}
.status.approved {
  color: #52c41a;
}
.status.rejected {
  color: #ff4d4f;
}
.amount {
  font-size: 34rpx;
  font-weight: 600;
  margin-bottom: 8rpx;
}
.remark {
  font-size: 26rpx;
  color: #666;
  margin-bottom: 12rpx;
}
.timeline {
  border-top: 1rpx solid #f2f2f2;
  padding-top: 12rpx;
}
.step {
  display: flex;
  align-items: center;
  margin-bottom: 10rpx;
}
.dot {
  width: 16rpx;
  height: 16rpx;
  border-radius: 50%;
  background: #d9d9d9;
  margin-right: 12rpx;
}
.dot.done {
  background: #1677ff;
}
.dot.pending {
  background: #faad14;
}
.step-title {
  font-size: 26rpx;
  color: #333;
}
.time {
  font-size: 24rpx;
  color: #999;
}
.receipt {
  margin-top: 8rpx;
  font-size: 26rpx;
  color: #333;
}
.receipt-label {
  color: #666;
}
.receipt-link {
  color: #1677ff;
}
.empty {
  text-align: center;
  color: #999;
  padding: 40rpx 0;
}
</style>
