<template>
  <scroll-view scroll-y class="page" v-if="detail">
    <view class="card">
      <view class="title">{{ detail.customer_name || '客户未填写' }}</view>
      <view class="subtitle">{{ detail.product_name || '产品未填写' }} · {{ detail.model || '型号待定' }}</view>
      <view class="meta-row">
        <text>数量：{{ detail.quantity || 0 }}台</text>
        <text>电压：{{ detail.voltage || '-' }}</text>
      </view>
      <view class="meta-row">
        <text>状态：{{ statusLabel }}</text>
        <text>预计成交：{{ detail.expected_close_date || '待定' }}</text>
      </view>
      <view class="meta-row">
        <text>创建时间：{{ detail.created_at || '-' }}</text>
        <text>最近更新：{{ detail.updated_at || detail.created_at || '-' }}</text>
      </view>
    </view>

    <view class="card">
      <view class="section-title">客户要求</view>
      <view class="content">{{ detail.customer_requirements || '暂无描述' }}</view>
    </view>
  </scroll-view>
  <view v-else class="empty">加载中或记录不存在</view>
</template>

<script setup>
import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { api } from '../../utils/request'

const detail = ref(null)
const statusMap = {
  pending: '待成交',
  done: '已成交',
  lost: '未成交'
}

const statusLabel = computed(() => statusMap[detail.value?.status] || detail.value?.status || '-')

onLoad(async (query) => {
  const targetId = query?.id ? Number(query.id) : NaN
  if (!targetId) {
    uni.showToast({ title: '缺少记录ID', icon: 'none' })
    return
  }
  try {
    const res = await api.intentOrderDetail(targetId)
    const item = res?.item || res?.data || res || null
    if (item && item.id) {
      detail.value = item
      return
    }
    uni.showToast({ title: '记录不存在', icon: 'none' })
  } catch (error) {
    console.error(error)
    uni.showToast({ title: '获取详情失败', icon: 'none' })
  }
})
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx;
  background: #f6f7fb;
}
.card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-bottom: 24rpx;
  box-shadow: 0 12rpx 32rpx rgba(0, 0, 0, 0.04);
}
.title {
  font-size: 34rpx;
  font-weight: 600;
}
.subtitle {
  margin-top: 8rpx;
  color: #8c8c8c;
}
.meta-row {
  display: flex;
  justify-content: space-between;
  margin-top: 12rpx;
  color: #666;
}
.section-title {
  font-size: 30rpx;
  font-weight: 600;
  margin-bottom: 12rpx;
}
.content {
  color: #666;
  line-height: 1.6;
}
.empty {
  padding: 80rpx 32rpx;
  text-align: center;
  color: #999;
}
</style>
