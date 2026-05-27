<template>
  <scroll-view scroll-y class="page" v-if="detail">
    <view class="action-bar" v-if="canCreateTask">
      <button class="primary" size="mini" @click="openCreateTask">新建关联任务</button>
      <button class="outline" size="mini" @click="goEdit" v-if="canEditOrder">
        {{ isDraft ? '编辑草稿' : '编辑订单' }}
      </button>
    </view>
    <overview-card title="订单信息">
      <view class="row"><text>PI号</text><text>{{ piDisplay }}</text></view>
      <view class="row"><text>客户</text><text>{{ detail.order.customer_name }}</text></view>
      <view class="row"><text>状态</text><text>{{ orderStatusLabel(detail.order.status) }}</text></view>
      <view class="row"><text>交期</text><text>{{ detail.order.expected_delivery_at || '待定' }}</text></view>
      <view class="row"><text>交货期</text><text>{{ detail.order.delivery_period_days ? `${detail.order.delivery_period_days} 天` : '未设置' }}</text></view>
      <view class="row"><text>海运费</text><text>{{ amountLabel(detail.order.sea_freight) }}</text></view>
      <view class="row"><text>折扣</text><text>{{ amountLabel(detail.order.discount_amount) }}</text></view>
      <view class="row"><text>总价</text><text>{{ amountLabel(detail.order.grand_total) }}</text></view>
      <view class="row"><text>备注</text><text>{{ detail.order.remark || '无' }}</text></view>
    </overview-card>

    <overview-card title="产品列表">
      <view v-for="item in detail.products" :key="item.id" class="row product-row">
        <view class="product-info">
          <text class="strong">{{ item.product_name }} {{ item.model || '' }}</text>
          <text class="muted">
            电压：{{ item.voltage || '未填' }} · 功率：{{ item.power || '未填' }} · 尺寸：{{ item.dimensions || '未填' }}
          </text>
        </view>
        <view class="product-price">
          <text class="muted">x{{ item.quantity }}</text>
          <text class="strong">{{ amountLabel(item.total_price || item.unit_price * item.quantity, item.currency) }}</text>
        </view>
      </view>
    </overview-card>

    <overview-card title="任务进度">
      <view class="progress">完成度 {{ progress }}%</view>
      <view v-for="task in detail.tasks" :key="task.id" class="row task-row">
        <view class="task-info">
          <text>{{ task.title }}</text>
          <text class="muted">{{ task.assignee_name || '待分配' }}</text>
        </view>
        <view class="task-status">{{ task.status_label || task.status }}</view>
      </view>
      <view v-for="task in detail.tasks" :key="`att-${task.id}`" class="task-attachments" v-if="taskAttachments(task).length">
        <view class="muted small">附件 ({{ taskAttachments(task).length }})</view>
        <view class="attach-grid">
          <block v-for="file in taskAttachments(task)" :key="file.media_id">
            <image
              v-if="(file.file_type || '').startsWith('image')"
              :src="file.url"
              class="attach-thumb"
              mode="aspectFill"
              @click="previewImage(file.url)"
            />
            <video
              v-else
              :src="file.url"
              class="attach-video"
              controls
            />
          </block>
        </view>
      </view>
    </overview-card>

    <overview-card v-if="requirementDocs.length" title="附件">
      <view class="attach-block" v-if="imageDocs.length">
        <text class="muted">图片</text>
        <view class="attach-grid">
          <image
            v-for="doc in imageDocs"
            :key="doc.id"
            class="attach-thumb"
            :src="doc.url"
            mode="aspectFill"
            @click="previewImage(doc.url)"
          />
        </view>
      </view>
      <view class="attach-block" v-if="videoDocs.length">
        <text class="muted">视频</text>
        <view class="attach-grid">
          <video
            v-for="doc in videoDocs"
            :key="doc.id"
            class="attach-video"
            :src="doc.url"
            controls
          />
        </view>
      </view>
      <view class="attach-block" v-if="fileDocs.length">
        <text class="muted">文件</text>
        <view class="row" v-for="doc in fileDocs" :key="doc.id">
          <text>{{ doc.doc_type || '附件' }}</text>
          <navigator v-if="doc.url" :url="doc.url" class="link">
            {{ doc.file_name || doc.url }}
          </navigator>
          <text v-else class="muted">{{ doc.file_name || '附件' }}</text>
        </view>
      </view>
    </overview-card>
  </scroll-view>
  <view class="empty" v-else-if="!loading">暂无订单信息</view>
</template>

<script setup>
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { api, resolveAssetUrl } from '../../utils/request'
import OverviewCard from '../../components/OverviewCard.vue'
import store from '../../store'

const detail = ref(null)
const progress = ref(0)
const loading = ref(true)
const currentOrderId = ref(null)
const profile = computed(() => store.state.profile || {})
const canCreateTask = computed(() => {
  if (!detail.value?.order || !profile.value?.id) return false
  const deptType = profile.value.dept && profile.value.dept.type
  if (deptType === 'operation' || deptType === 'finance') return true
  return (
    detail.value.order.initiator_id === profile.value.id ||
    detail.value.order.sales_owner_id === profile.value.id
  )
})
const isDraft = computed(() => detail.value?.order?.status === 'draft')
const canEditOrder = computed(() => {
  if (!detail.value?.order || !profile.value?.id) return false
  return canCreateTask.value
})
const statusMap = {
  draft: '草稿',
  in_progress: '进行中',
  completed: '已完成',
  cancelled: '已取消'
}
const orderStatusLabel = (status) => statusMap[status] || status || '-'
const piDisplay = computed(() => {
  const nums = detail.value?.order?.pi_numbers
  if (nums && nums.length) {
    return nums.join(' / ')
  }
  return detail.value?.order?.pi_number || '-'
})
const requirementDocs = computed(() => {
  const docs = detail.value?.documents || []
  return docs.map((doc) => ({
    ...doc,
    url: resolveAssetUrl(doc.url || doc.storage_path || '')
  }))
})
const imageDocs = computed(() => requirementDocs.value.filter((doc) => (doc.file_type || '').startsWith('image')))
const videoDocs = computed(() => requirementDocs.value.filter((doc) => (doc.file_type || '').startsWith('video')))
const fileDocs = computed(() =>
  requirementDocs.value.filter((doc) => !(doc.file_type || '').startsWith('image') && !(doc.file_type || '').startsWith('video'))
)
const amountLabel = (value, currency) => {
  if (value === undefined || value === null || value === '') return '-'
  const num = Number(value)
  const formatted = Number.isNaN(num) ? value : num.toFixed(2).replace(/\.00$/, '')
  const cur = currency || detail.value?.order?.currency || ''
  return `${formatted}${cur ? ` ${cur}` : ''}`
}

const previewImage = (url) => {
  const imgs = imageDocs.value.map((d) => d.url).filter(Boolean)
  if (!imgs.length) return
  const current = url || imgs[0]
  uni.previewImage({ urls: imgs, current })
}

const taskAttachments = (task) => {
  if (!task || !task.attachments) return []
  return (task.attachments || []).map((file) => ({
    ...file,
    url: resolveAssetUrl(file.url || '')
  }))
}

const normalizeId = (value) => {
  if (value === undefined || value === null) return ''
  const id = String(value).trim()
  return id
}

const loadDetail = async (rawId) => {
  const id = normalizeId(rawId)
  if (!id) {
    detail.value = null
    progress.value = 0
    loading.value = false
    return
  }
  loading.value = true
  try {
    const res = await api.orderDetail(id)
    if (!res || !res.order) {
      throw new Error('订单不存在')
    }
    detail.value = {
      order: res.order,
      products: res.products || [],
      tasks: res.tasks || [],
      costs: res.costs || [],
      documents: res.documents || []
    }
    try {
      const progRes = await api.orderProgress(id)
      progress.value = progRes?.progress || 0
    } catch (progressError) {
      progress.value = 0
      console.warn('加载订单进度失败', progressError)
    }
  } catch (error) {
    detail.value = null
    progress.value = 0
    uni.showToast({ title: (error && error.message) || '获取订单失败', icon: 'none' })
  } finally {
    loading.value = false
  }
}

onLoad((query) => {
  const id = normalizeId(query.id || query.orderId || '')
  currentOrderId.value = id || null
  loadDetail(currentOrderId.value)
})

onShow(() => {
  if (currentOrderId.value) {
    loadDetail(currentOrderId.value)
  }
})

const openCreateTask = () => {
  if (!detail.value?.order) return
  uni.navigateTo({
    url: `/pages/tasks/create?orderId=${encodeURIComponent(
      String(detail.value.order.id)
    )}&pi=${(detail.value.order.pi_numbers && detail.value.order.pi_numbers[0]) || detail.value.order.pi_number}`
  })
}

const goEdit = () => {
  if (!detail.value?.order?.id) return
  uni.navigateTo({
    url: `/pages/order/create?orderId=${encodeURIComponent(String(detail.value.order.id))}&mode=edit&status=${detail.value.order.status}`
  })
}
</script>

<style scoped lang="scss">
.page {
  padding: 24rpx;
}
.action-bar {
  display: flex;
  justify-content: flex-end;
  margin-bottom: 20rpx;
}
.primary {
  background: #1677ff;
  color: #fff;
  border-radius: 30rpx;
  padding: 12rpx 26rpx;
}
.row {
  display: flex;
  justify-content: space-between;
  padding: 12rpx 0;
  font-size: 26rpx;
}
.product-row {
  align-items: flex-start;
  gap: 16rpx;
}
.product-info {
  display: flex;
  flex-direction: column;
  gap: 6rpx;
  flex: 1;
}
.product-price {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6rpx;
}
.strong {
  font-weight: 600;
}
.muted {
  color: #999;
  font-size: 24rpx;
}
.attach-block {
  margin: 12rpx 0;
}
.attach-grid {
  display: flex;
  gap: 16rpx;
  flex-wrap: wrap;
}
.task-row {
  align-items: center;
}
.task-info {
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}
.task-status {
  font-weight: 600;
}
.task-attachments {
  margin: 6rpx 0 12rpx;
}
.small {
  font-size: 24rpx;
}
.attach-thumb {
  width: 160rpx;
  height: 160rpx;
  border-radius: 12rpx;
  background: #f5f5f5;
}
.attach-video {
  width: 280rpx;
  height: 180rpx;
  border-radius: 12rpx;
  background: #000;
}
.link {
  color: #1677ff;
}
.progress {
  font-size: 32rpx;
  font-weight: 600;
  margin-bottom: 16rpx;
}
.empty {
  padding: 120rpx 0;
  text-align: center;
  color: #999;
}
</style>
