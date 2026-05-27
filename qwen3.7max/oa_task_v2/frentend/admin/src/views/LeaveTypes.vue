<template>
  <div class="page">
    <el-card>
      <template #header>
        <div class="card-header">
          <span>请假类型管理</span>
          <el-button type="primary" @click="openCreate">新增类型</el-button>
        </div>
      </template>
      <el-table :data="list" stripe :loading="loading">
        <el-table-column prop="code" label="编码" width="160" />
        <el-table-column prop="name" label="名称" min-width="180" />
        <el-table-column prop="sort_order" label="排序" width="120" />
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <el-tag :type="row.status ? 'success' : 'info'">{{ row.status ? '启用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <el-button type="primary" link @click="openEdit(row)">编辑</el-button>
            <el-button type="danger" link @click="remove(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="dialogVisible" :title="isEdit ? '编辑类型' : '新增类型'" width="460px">
      <el-form :model="form" label-width="90px">
        <el-form-item label="编码">
          <el-input v-model="form.code" placeholder="如 annual" />
        </el-form-item>
        <el-form-item label="名称">
          <el-input v-model="form.name" placeholder="如 年假" />
        </el-form-item>
        <el-form-item label="排序">
          <el-input-number v-model="form.sort_order" :min="0" />
        </el-form-item>
        <el-form-item label="状态">
          <el-switch v-model="form.status" :active-value="1" :inactive-value="0" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="submit">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api'

const list = ref([])
const loading = ref(false)
const dialogVisible = ref(false)
const saving = ref(false)
const form = reactive({
  id: null,
  code: '',
  name: '',
  sort_order: 0,
  status: 1
})

const isEdit = computed(() => !!form.id)

const resetForm = () => {
  form.id = null
  form.code = ''
  form.name = ''
  form.sort_order = 0
  form.status = 1
}

const fetchList = async () => {
  loading.value = true
  try {
    const { data } = await api.adminLeaveTypes()
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const openCreate = () => {
  resetForm()
  dialogVisible.value = true
}

const openEdit = (row) => {
  form.id = row.id
  form.code = row.code
  form.name = row.name
  form.sort_order = row.sort_order
  form.status = row.status
  dialogVisible.value = true
}

const submit = async () => {
  if (!form.code || !form.name) {
    ElMessage.warning('请填写编码和名称')
    return
  }
  saving.value = true
  try {
    if (isEdit.value) {
      await api.updateLeaveType(form.id, {
        code: form.code,
        name: form.name,
        sort_order: form.sort_order,
        status: form.status
      })
      ElMessage.success('类型已更新')
    } else {
      await api.createLeaveType({
        code: form.code,
        name: form.name,
        sort_order: form.sort_order,
        status: form.status
      })
      ElMessage.success('类型已创建')
    }
    dialogVisible.value = false
    fetchList()
  } finally {
    saving.value = false
  }
}

const remove = (row) => {
  ElMessageBox.confirm(`确定删除类型 ${row.name || row.code} 吗？`, '提示', { type: 'warning' })
    .then(async () => {
      await api.deleteLeaveType(row.id)
      ElMessage.success('已删除')
      fetchList()
    })
    .catch(() => {})
}

onMounted(fetchList)
</script>

<style scoped>
.page {
  padding: 24px;
}
.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
</style>
