<template>
  <div class="page">
    <el-card>
      <div class="toolbar">
        <el-button type="primary" @click="openDialog()">新增打卡WIFI</el-button>
      </div>
      <el-table :data="list" stripe v-loading="loading">
        <el-table-column prop="name" label="名称" />
        <el-table-column prop="ssid" label="SSID" />
        <el-table-column prop="bssid" label="BSSID" />
        <el-table-column label="状态" width="120">
          <template #default="{ row }">
            <el-tag :type="row.status ? 'success' : 'info'">{{ row.status ? '启用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="updated_at" label="更新时间" />
        <el-table-column label="操作" width="200">
          <template #default="{ row }">
            <el-button size="small" @click="openDialog(row)">编辑</el-button>
            <el-popconfirm title="确认删除该WIFI？" @confirm="remove(row)">
              <template #reference>
                <el-button size="small" type="danger">删除</el-button>
              </template>
            </el-popconfirm>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="visible" :title="editingId ? '编辑打卡WIFI' : '新增打卡WIFI'" width="520px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="名称">
          <el-input v-model="form.name" placeholder="如 公司前台" />
        </el-form-item>
        <el-form-item label="SSID">
          <el-input v-model="form.ssid" placeholder="WiFi名称" />
        </el-form-item>
        <el-form-item label="BSSID">
          <el-input v-model="form.bssid" placeholder="如：AA:BB:CC:DD:EE:FF" />
        </el-form-item>
        <el-form-item label="状态">
          <el-switch v-model="form.status" :active-value="1" :inactive-value="0" />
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

const form = reactive({
  name: '',
  ssid: '',
  bssid: '',
  status: 1
})

const fetchList = async () => {
  loading.value = true
  try {
    const { data } = await api.adminAttendanceWifi()
    list.value = data.data.items || []
  } finally {
    loading.value = false
  }
}

const resetForm = () => {
  editingId.value = null
  form.name = ''
  form.ssid = ''
  form.bssid = ''
  form.status = 1
}

const openDialog = (row = null) => {
  if (row) {
    editingId.value = row.id
    form.name = row.name
    form.ssid = row.ssid
    form.bssid = row.bssid
    form.status = row.status ? 1 : 0
  } else {
    resetForm()
  }
  visible.value = true
}

const cleanBssid = (val) => (val ? String(val).trim().toUpperCase() : '')

const submit = async () => {
  if (!form.name.trim()) {
    return ElMessage.error('请填写名称')
  }
  if (!form.ssid.trim()) {
    return ElMessage.error('请填写SSID')
  }
  if (!form.bssid.trim()) {
    return ElMessage.error('请填写BSSID')
  }
  saving.value = true
  const payload = {
    name: form.name.trim(),
    ssid: form.ssid.trim(),
    bssid: cleanBssid(form.bssid),
    status: form.status ? 1 : 0
  }
  try {
    if (editingId.value) {
      await api.updateAttendanceWifi(editingId.value, payload)
      ElMessage.success('已更新')
    } else {
      await api.createAttendanceWifi(payload)
      ElMessage.success('已新增')
    }
    visible.value = false
    fetchList()
  } finally {
    saving.value = false
  }
}

const remove = async (row) => {
  await api.deleteAttendanceWifi(row.id)
  ElMessage.success('已删除')
  fetchList()
}

onMounted(() => {
  fetchList()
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
</style>
