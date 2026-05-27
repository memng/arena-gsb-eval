<template>
  <div class="page">
    <el-card>
      <div class="toolbar">
        <el-button type="primary" @click="openDialog()">新增班次</el-button>
      </div>
      <el-table :data="list" stripe v-loading="loading">
        <el-table-column prop="name" label="班次名称" />
        <el-table-column label="上下班时间">
          <template #default="{ row }">{{ row.start_time }} ~ {{ row.end_time }}</template>
        </el-table-column>
        <el-table-column label="周末休息" width="120">
          <template #default="{ row }">
            <el-tag :type="row.rest_weekend ? 'success' : 'info'">{{ row.rest_weekend ? '是' : '否' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="允许迟到/早退(分钟)">
          <template #default="{ row }">{{ row.allow_late_minutes || 0 }} / {{ row.allow_early_minutes || 0 }}</template>
        </el-table-column>
        <el-table-column label="执行部门">
          <template #default="{ row }">{{ departmentLabels(row) || '-' }}</template>
        </el-table-column>
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <el-tag :type="row.status ? 'success' : 'info'">{{ row.status ? '启用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200">
          <template #default="{ row }">
            <el-button size="small" @click="openDialog(row)">编辑</el-button>
            <el-popconfirm title="确认删除该班次？" @confirm="remove(row)">
              <template #reference>
                <el-button size="small" type="danger">删除</el-button>
              </template>
            </el-popconfirm>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="visible" :title="editingId ? '编辑班次' : '新增班次'" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="班次名称">
          <el-input v-model="form.name" placeholder="例如 早班、常规班" />
        </el-form-item>
        <el-form-item label="上班时间">
          <el-time-picker v-model="form.start_time" placeholder="请选择上班时间" format="HH:mm" value-format="HH:mm" />
        </el-form-item>
        <el-form-item label="下班时间">
          <el-time-picker v-model="form.end_time" placeholder="请选择下班时间" format="HH:mm" value-format="HH:mm" />
        </el-form-item>
        <el-form-item label="周六周日休息">
          <el-switch v-model="form.rest_weekend" :active-value="1" :inactive-value="0" />
        </el-form-item>
        <el-form-item label="允许迟到/早退">
          <div class="inline-inputs">
            <el-input-number v-model="form.allow_late_minutes" :min="0" /> 分
            <span class="divider">/</span>
            <el-input-number v-model="form.allow_early_minutes" :min="0" /> 分
          </div>
        </el-form-item>
        <el-form-item label="执行部门">
          <el-select v-model="form.department_ids" multiple filterable placeholder="请选择部门">
            <el-option v-for="dept in deptOptions" :key="dept.id" :label="dept.name" :value="dept.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-switch v-model="form.status" :active-value="1" :inactive-value="0" active-text="启用" inactive-text="停用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="visible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="submit">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api'

const list = ref([])
const loading = ref(false)
const visible = ref(false)
const saving = ref(false)
const editingId = ref(null)
const deptOptions = ref([])

const form = reactive({
  name: '',
  start_time: '',
  end_time: '',
  rest_weekend: 1,
  allow_late_minutes: 0,
  allow_early_minutes: 0,
  department_ids: [],
  status: 1
})

const fetchList = async () => {
  loading.value = true
  try {
    const { data } = await api.adminAttendanceRules()
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const fetchDepartments = async () => {
  const { data } = await api.adminDepartments()
  deptOptions.value = data.data.items || []
}

const resetForm = () => {
  editingId.value = null
  form.name = ''
  form.start_time = ''
  form.end_time = ''
  form.rest_weekend = 1
  form.allow_late_minutes = 0
  form.allow_early_minutes = 0
  form.department_ids = []
  form.status = 1
}

const openDialog = (row = null) => {
  if (row) {
    editingId.value = row.id
    form.name = row.name
    form.start_time = (row.start_time || '').slice(0, 5)
    form.end_time = (row.end_time || '').slice(0, 5)
    form.rest_weekend = row.rest_weekend ? 1 : 0
    form.allow_late_minutes = Number(row.allow_late_minutes || 0)
    form.allow_early_minutes = Number(row.allow_early_minutes || 0)
    form.department_ids = row.department_ids || []
    form.status = row.status ? 1 : 0
  } else {
    resetForm()
  }
  visible.value = true
}

const submit = async () => {
  if (!form.name) {
    return ElMessage.error('请填写班次名称')
  }
  if (!form.start_time || !form.end_time) {
    return ElMessage.error('请完善上下班时间')
  }
  if (!form.department_ids || !form.department_ids.length) {
    return ElMessage.error('请选择执行部门')
  }
  saving.value = true
  const payload = {
    name: form.name,
    start_time: form.start_time,
    end_time: form.end_time,
    rest_weekend: form.rest_weekend ? 1 : 0,
    allow_late_minutes: Number(form.allow_late_minutes || 0),
    allow_early_minutes: Number(form.allow_early_minutes || 0),
    department_ids: form.department_ids,
    status: form.status ? 1 : 0
  }
  try {
    if (editingId.value) {
      await api.updateAttendanceRule(editingId.value, payload)
      ElMessage.success('班次已更新')
    } else {
      await api.createAttendanceRule(payload)
      ElMessage.success('班次已创建')
    }
    visible.value = false
    fetchList()
  } finally {
    saving.value = false
  }
}

const remove = async (row) => {
  await api.deleteAttendanceRule(row.id)
  ElMessage.success('已删除')
  fetchList()
}

const departmentLabels = (row) => {
  const ids = row.department_ids || []
  if (!ids.length) return ''
  const map = new Map(deptOptions.value.map((item) => [item.id, item.name]))
  return ids
    .map((id) => map.get(id) || `ID:${id}`)
    .filter(Boolean)
    .join(' / ')
}

onMounted(() => {
  fetchList()
  fetchDepartments()
})
</script>

<style scoped>
.page {
  padding: 24px;
}
.toolbar {
  margin-bottom: 12px;
  display: flex;
  justify-content: flex-end;
}
.inline-inputs {
  display: flex;
  align-items: center;
  gap: 8px;
}
.inline-inputs .divider {
  color: #999;
}
</style>
