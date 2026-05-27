<template>
  <div class="page">
    <el-card>
      <div class="toolbar">
        <div class="filters">
          <el-input
            v-model="keyword"
            placeholder="搜索姓名或手机号"
            clearable
            @clear="fetchList"
            @keyup.enter="fetchList"
          />
          <el-select
            v-model="deptFilter"
            clearable
            filterable
            placeholder="按部门筛选"
            :loading="deptLoading"
            @change="fetchList"
          >
            <el-option v-for="item in departments" :key="item.id" :label="item.name" :value="item.id" />
          </el-select>
          <el-button @click="fetchList" :loading="loading">查询</el-button>
        </div>
      </div>

      <el-table :data="list" stripe v-loading="loading">
        <el-table-column prop="name" label="姓名" />
        <el-table-column prop="mobile" label="手机号" width="140" />
        <el-table-column label="所属部门" min-width="200">
          <template #default="{ row }">
            <el-space wrap size="small">
              <el-tag v-for="dept in deptTags(row)" :key="dept.id || dept.name" size="small">
                {{ dept.name }}
              </el-tag>
            </el-space>
            <span v-if="!deptTags(row).length" class="muted">未分配</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <el-tag :type="statusType(row.status)">{{ statusLabel(row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" width="180" />
        <el-table-column label="操作" width="180">
          <template #default="{ row }">
            <el-button size="small" @click="openDialog(row)">调整部门</el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="visible" title="调整成员部门" width="520px">
      <el-form :model="form" label-width="90px">
        <el-form-item label="姓名">
          <el-input v-model="form.name" disabled />
        </el-form-item>
        <el-form-item label="手机号">
          <el-input v-model="form.mobile" disabled />
        </el-form-item>
        <el-form-item label="所属部门">
          <el-select
            v-model="form.department_ids"
            multiple
            clearable
            filterable
            placeholder="选择部门，可多选"
            :loading="deptLoading"
          >
            <el-option v-for="item in departments" :key="item.id" :label="item.name" :value="item.id" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="visible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submit">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, reactive, ref, onMounted } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api'

const keyword = ref('')
const deptFilter = ref(null)
const list = ref([])
const loading = ref(false)
const departments = ref([])
const deptLoading = ref(false)

const visible = ref(false)
const submitting = ref(false)
const editingId = ref(null)
const form = reactive({
  name: '',
  mobile: '',
  department_ids: []
})

const deptMap = computed(() => {
  const map = new Map()
  departments.value.forEach((item) => {
    map.set(item.id, item.name)
  })
  return map
})

const statusLabel = (value) => {
  const map = {
    pending: '待审核',
    active: '启用',
    disabled: '禁用'
  }
  return map[value] || value || '未知'
}

const statusType = (value) => {
  const map = {
    pending: 'warning',
    active: 'success',
    disabled: 'info'
  }
  return map[value] || 'info'
}

const extractDeptIds = (row) => {
  if (!row) return []
  if (Array.isArray(row.department_ids)) return row.department_ids
  if (Array.isArray(row.dept_ids)) return row.dept_ids
  if (Array.isArray(row.departments)) {
    return row.departments.map((item) => (typeof item === 'object' ? item.id : item)).filter(Boolean)
  }
  if (row.dept_id) return [row.dept_id]
  return []
}

const deptTags = (row) => {
  const ids = extractDeptIds(row)
  const tags = ids
    .map((id) => ({
      id,
      name: deptMap.value.get(id) || id
    }))
    .filter((item) => item.id)

  if (tags.length) return tags

  if (Array.isArray(row?.departments)) {
    return row.departments
      .map((item) => ({
        id: typeof item === 'object' ? item.id || item.name : item,
        name: typeof item === 'object' ? item.name || item.label : item
      }))
      .filter((item) => item.name)
  }

  if (row?.dept_name) {
    return [
      {
        id: row.dept_id || row.dept_name,
        name: row.dept_name
      }
    ]
  }

  return []
}

const resetForm = () => {
  editingId.value = null
  form.name = ''
  form.mobile = ''
  form.department_ids = []
}

const openDialog = (row = null) => {
  if (!row) {
    return
  }
  editingId.value = row.id
  form.name = row.name || ''
  form.mobile = row.mobile || ''
  form.department_ids = extractDeptIds(row)
  if (!departments.value.length) {
    fetchDepartments()
  }
  visible.value = true
}

const fetchDepartments = async () => {
  deptLoading.value = true
  try {
    const { data } = await api.adminDepartments()
    departments.value = data.data.items || []
  } finally {
    deptLoading.value = false
  }
}

const fetchList = async () => {
  loading.value = true
  try {
    const params = {}
    if (keyword.value) params.keyword = keyword.value
    if (deptFilter.value) params.dept_id = deptFilter.value
    const { data } = await api.adminDepartmentMembers(params)
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const submit = async () => {
  if (!editingId.value) {
    return
  }
  if (!form.name.trim()) {
    return ElMessage.error('请填写成员姓名')
  }
  submitting.value = true
  const payload = {
    department_ids: form.department_ids
  }
  try {
    await api.updateUserDepartments(editingId.value, payload)
    ElMessage.success('成员部门已更新')
    visible.value = false
    fetchList()
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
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
  justify-content: space-between;
  align-items: center;
  margin-bottom: 16px;
  gap: 12px;
  flex-wrap: wrap;
}
.filters {
  display: flex;
  gap: 12px;
  align-items: center;
  flex-wrap: wrap;
}
.filters .el-input {
  width: 220px;
}
.filters .el-select {
  width: 200px;
}
.muted {
  color: #999;
}
</style>
