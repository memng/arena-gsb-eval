<template>
  <div class="page">
    <el-card>
      <div class="toolbar">
        <el-radio-group v-model="status" @change="fetchList">
          <el-radio-button v-for="item in statusOptions" :key="item.value" :label="item.value">{{ item.label }}</el-radio-button>
        </el-radio-group>
      </div>
      <el-table :data="list" stripe v-loading="loading">
        <el-table-column prop="name" label="姓名" />
        <el-table-column prop="mobile" label="手机号" />
        <el-table-column prop="dept_name" label="部门" />
        <el-table-column prop="created_at" label="注册时间" width="180" />
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="statusType(row.status)">{{ statusLabel(row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="400">
          <template #default="{ row }">
            <el-button size="small" type="info" plain @click="viewProfile(row)">查看资料</el-button>
            <el-button v-if="row.status === 'pending'" size="small" type="success" @click="approve(row)">通过</el-button>
            <el-button
              v-if="row.status === 'pending'"
              size="small"
              type="danger"
              @click="reject(row)"
            >
              拒绝
            </el-button>
            <el-button
              v-if="row.status === 'active'"
              size="small"
              type="warning"
              @click="disableUser(row)"
            >
              禁用
            </el-button>
            <el-button
              v-if="row.status === 'disabled'"
              size="small"
              type="primary"
              @click="enableUser(row)"
            >
              启用
            </el-button>
            <el-button
              v-if="row.status !== 'pending'"
              size="small"
              type="primary"
              plain
              @click="resetPassword(row)"
            >
              重置密码
            </el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="profileVisible" title="资料详情" width="720px">
      <div v-if="profileLoading" class="loading">加载中...</div>
      <div v-else-if="profileDetail" class="profile-block">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item
            v-for="item in detailFields"
            :key="item.key"
            :label="item.label"
          >
            {{ formatField(profileDetail, item) }}
          </el-descriptions-item>
        </el-descriptions>
      </div>
      <el-divider></el-divider>
      <div class="history-title">历史资料</div>
      <el-timeline v-if="profileHistory.length">
        <el-timeline-item
          v-for="item in profileHistory"
          :key="item.version"
          :timestamp="item.created_at || ''"
          type="primary"
        >
          <div class="history-row">
            <div class="history-head">
              <span class="badge">v{{ item.version }}</span>
              <span class="action">{{ item.action || '更新' }}</span>
            </div>
            <el-descriptions
              class="history-fields"
              :column="2"
              border
              size="small"
            >
              <el-descriptions-item
                v-for="field in historyFields"
                :key="field.key"
                :label="field.label"
              >
                {{ formatField(item.data || {}, field) }}
              </el-descriptions-item>
            </el-descriptions>
          </div>
        </el-timeline-item>
      </el-timeline>
      <div v-else class="empty">暂无历史资料</div>
      <template #footer>
        <el-button @click="profileVisible = false">关闭</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api'

const status = ref('pending')
const list = ref([])
const loading = ref(false)
const profileVisible = ref(false)
const profileDetail = ref(null)
const profileHistory = ref([])
const profileLoading = ref(false)

const statusOptions = [
  { label: '待审核', value: 'pending' },
  { label: '已通过', value: 'active' },
  { label: '已禁用', value: 'disabled' }
]

const fetchList = async () => {
  loading.value = true
  try {
    const { data } = await api.adminUsers({ status: status.value })
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const approve = async (row) => {
  await api.approveUser(row.id)
  ElMessage.success('已通过审核')
  fetchList()
}

const reject = async (row) => {
  await ElMessageBox.confirm('确认拒绝该用户吗？', '提示', {
    confirmButtonText: '确定',
    cancelButtonText: '取消',
    type: 'warning'
  })
  await api.rejectUser(row.id)
  ElMessage.success('已拒绝该注册')
  fetchList()
}

const disableUser = async (row) => {
  await ElMessageBox.confirm('禁用后该用户将无法登录小程序，确认禁用？', '提示', {
    confirmButtonText: '确定',
    cancelButtonText: '取消',
    type: 'warning'
  })
  await api.disableUser(row.id)
  ElMessage.success('用户已禁用')
  fetchList()
}

const enableUser = async (row) => {
  await ElMessageBox.confirm('确认恢复该用户为正常状态？', '提示', {
    confirmButtonText: '确定',
    cancelButtonText: '取消',
    type: 'warning'
  })
  await api.approveUser(row.id)
  ElMessage.success('用户已启用')
  fetchList()
}

const resetPassword = async (row) => {
  try {
    const { value } = await ElMessageBox.prompt('请输入新密码', '重置密码', {
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      inputPlaceholder: '不少于6位',
      inputType: 'password',
      inputValidator: (val) => {
        if (!val) return '请输入新密码'
        if (val.length < 6) return '密码长度不能少于6位'
        return true
      }
    })
    await api.resetUserPassword(row.id, { password: value })
    ElMessage.success('密码已重置')
  } catch (error) {
    const action = error?.action || error
    if (action === 'cancel' || action === 'close') {
      return
    }
    console.error('reset password failed', error)
    ElMessage.error('重置密码失败')
  }
}

const statusLabel = (value) => {
  const map = {
    pending: '待审核',
    active: '已通过',
    disabled: '已禁用'
  }
  return map[value] || value
}

const statusType = (value) => {
  const map = {
    pending: 'warning',
    active: 'success',
    disabled: 'danger'
  }
  return map[value] || 'info'
}

const detailFields = [
  { key: 'id', label: '用户ID' },
  { key: 'name', label: '姓名' },
  { key: 'nickname', label: '昵称' },
  { key: 'mobile', label: '手机号' },
  { key: 'email', label: '邮箱' },
  { key: 'dept_id', label: '部门ID' },
  { key: 'dept_name', label: '部门' },
  { key: 'address', label: '地址' },
  { key: 'id_card', label: '身份证' },
  { key: 'bank_account_name', label: '持卡人' },
  { key: 'bank_name', label: '开户行' },
  { key: 'bank_card_no', label: '银行卡号' },
  { key: 'status', label: '状态', formatter: statusLabel }
]

const historyFields = [
  { key: 'id', label: '用户ID' },
  { key: 'dept_id', label: '部门ID' },
  { key: 'name', label: '姓名' },
  { key: 'nickname', label: '昵称' },
  { key: 'mobile', label: '手机号' },
  { key: 'email', label: '邮箱' },
  { key: 'id_card', label: '身份证' },
  { key: 'address', label: '地址' },
  { key: 'bank_account_name', label: '持卡人' },
  { key: 'bank_name', label: '开户行' },
  { key: 'bank_card_no', label: '银行卡号' },
  { key: 'status', label: '状态', formatter: statusLabel }
]

const formatField = (target, field) => {
  const raw = target ? target[field.key] : undefined
  const value = typeof field.formatter === 'function' ? field.formatter(raw, target) : raw
  return value !== undefined && value !== null && value !== '' ? value : '-'
}

const viewProfile = async (row) => {
  profileVisible.value = true
  profileLoading.value = true
  profileDetail.value = null
  profileHistory.value = []
  try {
    const res = await api.userProfileHistory(row.id)
    const payload = res?.data?.data || res?.data || {}
    profileDetail.value = payload.profile || null
    profileHistory.value = payload.histories || []
  } catch (error) {
    console.error('load profile history failed', error)
    ElMessage.error('加载资料失败')
    profileVisible.value = false
  } finally {
    profileLoading.value = false
  }
}

onMounted(fetchList)
</script>

<style scoped>
.page {
  padding: 24px;
}
.toolbar {
  margin-bottom: 16px;
  display: flex;
  justify-content: space-between;
}
.history-title {
  font-weight: 600;
  margin-bottom: 8px;
}
.history-row {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.history-head {
  display: flex;
  align-items: center;
  gap: 8px;
}
.history-head .badge {
  display: inline-block;
  background: #1677ff;
  color: #fff;
  padding: 2px 8px;
  border-radius: 10px;
  font-size: 12px;
}
.history-head .action {
  color: #666;
}
.history-fields {
  margin-top: 4px;
}
.history-fields :deep(.el-descriptions__label) {
  color: #666;
}
.history-fields :deep(.el-descriptions__content) {
  color: #333;
}
</style>
