<template>
  <div class="page">
    <el-card>
      <div class="toolbar">
        <div class="filters">
          <el-date-picker
            v-model="filters.dateRange"
            type="daterange"
            range-separator="至"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            value-format="YYYY-MM-DD"
            unlink-panels
          />
          <el-select v-model="filters.deptId" placeholder="部门" clearable filterable>
            <el-option v-for="dept in deptOptions" :key="dept.id" :label="dept.name" :value="dept.id" />
          </el-select>
          <el-select v-model="filters.checkType" placeholder="打卡类型" clearable>
            <el-option label="上班" value="check_in" />
            <el-option label="下班" value="check_out" />
          </el-select>
          <el-select v-model="filters.status" placeholder="状态" clearable>
            <el-option label="正常" value="normal" />
            <el-option label="迟到" value="late" />
            <el-option label="早退" value="early" />
            <el-option label="旷工" value="absent" />
          </el-select>
          <el-input
            v-model="filters.keyword"
            placeholder="姓名/手机号"
            clearable
            @keyup.enter="fetchList"
          />
        </div>
        <div class="actions">
          <el-button @click="resetFilters">重置</el-button>
          <el-button type="primary" :loading="loading" @click="fetchList">查询</el-button>
        </div>
      </div>

      <el-table :data="list" border stripe v-loading="loading">
        <el-table-column label="员工" min-width="160">
          <template #default="{ row }">
            <div class="main-text">{{ row.user_name || '-' }}</div>
            <div v-if="row.user_mobile" class="sub-text">{{ row.user_mobile }}</div>
          </template>
        </el-table-column>
        <el-table-column label="部门" min-width="180">
          <template #default="{ row }">{{ departmentLabels(row) || '—' }}</template>
        </el-table-column>
        <el-table-column prop="checked_at" label="打卡时间" min-width="170" />
        <el-table-column label="类型" width="110">
          <template #default="{ row }">
            <el-tag size="small">{{ row.check_type_label || typeText(row.check_type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag size="small" :type="statusType(row.status)">{{ row.status_label || statusText(row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="方式" min-width="180">
          <template #default="{ row }">{{ methodLabel(row) }}</template>
        </el-table-column>
        <el-table-column label="班次" min-width="140">
          <template #default="{ row }">{{ row.rule_name || '—' }}</template>
        </el-table-column>
        <el-table-column label="位置 / 备注" min-width="220">
          <template #default="{ row }">
            <div class="main-text">{{ locationText(row) }}</div>
            <div v-if="row.remark" class="sub-text">{{ row.remark }}</div>
          </template>
        </el-table-column>
      </el-table>
    </el-card>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import { api } from '../api'

const list = ref([])
const loading = ref(false)
const deptOptions = ref([])

const filters = reactive({
  dateRange: [],
  deptId: '',
  status: '',
  checkType: '',
  keyword: ''
})

const formatDate = (date) => {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

const setDefaultDateRange = () => {
  const today = formatDate(new Date())
  filters.dateRange = [today, today]
}

const buildParams = () => {
  const params = {}
  if (filters.dateRange && filters.dateRange.length === 2) {
    params.start_date = filters.dateRange[0]
    params.end_date = filters.dateRange[1]
  }
  if (filters.deptId) params.dept_id = filters.deptId
  if (filters.status) params.status = filters.status
  if (filters.checkType) params.check_type = filters.checkType
  if (filters.keyword) params.keyword = filters.keyword.trim()
  return params
}

const fetchList = async () => {
  loading.value = true
  try {
    const { data } = await api.adminAttendanceRecords(buildParams())
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const fetchDepartments = async () => {
  const { data } = await api.adminDepartments()
  deptOptions.value = data.data.items || []
}

const resetFilters = () => {
  filters.deptId = ''
  filters.status = ''
  filters.checkType = ''
  filters.keyword = ''
  setDefaultDateRange()
  fetchList()
}

const departmentLabels = (row) => {
  const departments = row.departments || []
  if (departments.length) {
    return departments
      .map((dept) => dept.name || `ID:${dept.id}`)
      .filter(Boolean)
      .join(' / ')
  }
  if (row.dept_name) return row.dept_name
  return ''
}

const statusText = (value) => {
  if (value === 'late') return '迟到'
  if (value === 'early') return '早退'
  if (value === 'absent') return '旷工'
  return '正常'
}

const statusType = (value) => {
  if (value === 'late' || value === 'early') return 'warning'
  if (value === 'absent') return 'danger'
  return 'success'
}

const typeText = (value) => {
  if (value === 'check_out') return '下班'
  return '上班'
}

const methodLabel = (row) => {
  const method = (row.method || '').toLowerCase()
  if (method === 'wifi') {
    if (row.wifi_ssid || row.wifi_bssid) {
      const wifiText = [row.wifi_ssid, row.wifi_bssid ? `(${row.wifi_bssid})` : ''].filter(Boolean).join(' ')
      return `WIFI ${wifiText}`.trim()
    }
    return 'WIFI'
  }
  if (method === 'manual') return '手动'
  return 'GPS'
}

const locationText = (row) => {
  if (row.location_text) return row.location_text
  const hasLatLng = row.lat !== null && row.lat !== undefined && row.lng !== null && row.lng !== undefined
  if (hasLatLng) return `${row.lat}, ${row.lng}`
  return '—'
}

onMounted(() => {
  setDefaultDateRange()
  fetchDepartments()
  fetchList()
})
</script>

<style scoped>
.page {
  padding: 24px;
}
.toolbar {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
  flex-wrap: wrap;
}
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.filters .el-date-editor {
  width: 260px;
}
.filters .el-select,
.filters .el-input {
  width: 180px;
}
.actions {
  display: flex;
  gap: 8px;
}
.main-text {
  font-weight: 500;
}
.sub-text {
  color: #909399;
  font-size: 12px;
}
</style>
