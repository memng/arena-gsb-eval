<template>
  <scroll-view scroll-y class="page">
    <view class="card">
      <view class="section-title">请假申请</view>
      <view class="form-item">
        <text>请假类型</text>
        <picker :range="leaveTypes" range-key="label" @change="onTypeChange">
          <view class="picker">{{ currentType.label || '请选择类型' }}</view>
        </picker>
      </view>
      <view class="form-item">
        <text>开始日期</text>
        <picker mode="date" :value="form.start_date" @change="(e) => onDateChange(e.detail.value)">
          <view class="picker">{{ form.start_date || '请选择日期' }}</view>
        </picker>
      </view>
      <view class="form-item">
        <text>请假天数</text>
        <input class="picker" type="digit" v-model="form.days" placeholder="请输入天数，可输入小数" />
      </view>
      <view class="form-item">
        <text>请假事由</text>
        <textarea v-model="form.reason" placeholder="请输入请假事由" />
      </view>
      <button class="primary" :loading="submitting" @click="submit">提交申请</button>
    </view>

    <view class="card">
      <view class="section-title">我的申请记录</view>
      <view v-if="!requests.length" class="empty">暂无记录</view>
      <view class="record" v-for="item in requests" :key="item.id">
        <view class="record-row">
          <text>{{ formatType(item) }}</text>
          <text :class="['status', item.status]">{{ statusLabel(item.status) }}</text>
        </view>
        <view class="record-row small">
          <text>{{ formatRange(item.start_at, item.end_at) }}</text>
          <text>{{ formatDays(item) }} 天</text>
        </view>
        <view class="reason">{{ item.reason || '无备注' }}</view>
      </view>
    </view>
  </scroll-view>
</template>

<script setup>
import { reactive, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { api } from '../../utils/request'

const leaveTypes = ref([])
const currentType = ref({ label: '', value: '' })
const form = reactive({
  leave_type: '',
  start_date: '',
  days: '',
  reason: ''
})
const requests = ref([])
const submitting = ref(false)

const onTypeChange = (e) => {
  const type = leaveTypes.value[e.detail.value]
  if (type) {
    currentType.value = type
    form.leave_type = type.value
  }
}

const onDateChange = (value) => {
  form.start_date = value
}

const fetchTypes = async () => {
  try {
    const res = await api.leaveTypes()
    const items = (res.items || []).map((item) => ({
      label: item.name,
      value: item.code
    }))
    leaveTypes.value = items
    if (items.length) {
      currentType.value = items[0]
      form.leave_type = items[0].value
    } else {
      currentType.value = { label: '暂无类型', value: '' }
      form.leave_type = ''
    }
  } catch (error) {
    leaveTypes.value = []
  }
}

const submit = async () => {
  if (submitting.value) return
  if (!form.leave_type) {
    uni.showToast({ title: '请选择请假类型', icon: 'none' })
    return
  }
  if (!form.start_date) {
    uni.showToast({ title: '请选择开始日期', icon: 'none' })
    return
  }
  const daysNumber = parseFloat(form.days)
  if (Number.isNaN(daysNumber) || daysNumber <= 0) {
    uni.showToast({ title: '请填写请假天数', icon: 'none' })
    return
  }
  submitting.value = true
  try {
    await api.createLeave({
      leave_type: form.leave_type,
      start_date: form.start_date,
      days: daysNumber,
      reason: form.reason
    })
    uni.showToast({ title: '已提交', icon: 'success' })
    form.start_date = ''
    form.days = ''
    form.reason = ''
    fetchRequests()
  } catch (error) {
    uni.showToast({ title: '提交失败', icon: 'none' })
  } finally {
    submitting.value = false
  }
}

const fetchRequests = async () => {
  try {
    const res = await api.leaveList()
    requests.value = res.items || []
  } catch (error) {
    requests.value = []
  }
}

const statusLabel = (status) => {
  if (status === 'approved') return '已通过'
  if (status === 'rejected') return '已驳回'
  if (status === 'cancelled') return '已取消'
  return '审批中'
}

const formatType = (item) => {
  if (!item) return '其他'
  if (item.leave_type_label) return item.leave_type_label
  const target = leaveTypes.value.find((type) => type.value === item.leave_type)
  return target ? target.label : item.leave_type || '其他'
}

const formatDays = (item) => {
  if (!item) return 0
  const durationDays = Number(item.duration_days)
  if (!Number.isNaN(durationDays) && durationDays > 0) return durationDays
  const durationHours = Number(item.duration_hours)
  if (!Number.isNaN(durationHours) && durationHours > 0) {
    return +(durationHours / 24).toFixed(1)
  }
  return 0
}

const formatRange = (start, end) => {
  if (!start || !end) return '-'
  return `${start.slice(0, 10)} ~ ${end.slice(0, 10)}`
}

onShow(() => {
  fetchTypes()
  fetchRequests()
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
}
.section-title {
  font-size: 30rpx;
  font-weight: 600;
  margin-bottom: 16rpx;
}
.form-item {
  margin-bottom: 16rpx;
}
.form-item text {
  display: block;
  margin-bottom: 8rpx;
  color: #666;
}
.picker,
textarea {
  width: 100%;
  background: #f7f8fa;
  border-radius: 16rpx;
  padding: 16rpx;
}
.primary {
  margin-top: 16rpx;
  background: #1677ff;
  color: #fff;
  border-radius: 32rpx;
}
.record {
  padding: 16rpx 0;
  border-bottom: 1rpx solid #f0f0f0;
}
.record:last-child {
  border-bottom: none;
}
.record-row {
  display: flex;
  justify-content: space-between;
  margin-bottom: 8rpx;
}
.record-row.small {
  font-size: 24rpx;
  color: #666;
}
.status {
  font-size: 24rpx;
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
.reason {
  font-size: 24rpx;
  color: #666;
}
.empty {
  text-align: center;
  color: #999;
  padding: 40rpx 0;
}
</style>
