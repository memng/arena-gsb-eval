<template>
  <div class="page" v-loading="loading">
    <el-card>
      <template #header>
        <div class="card-header">
          <span>销售排行说明</span>
          <span class="hint">显示在小程序销售排行板块的提示文案</span>
        </div>
      </template>
      <el-form label-width="100px">
        <el-form-item label="说明内容">
          <el-input
            v-model="note"
            type="textarea"
            :autosize="{ minRows: 4, maxRows: 8 }"
            placeholder="请输入说明文案，例如年度达标奖励规则"
          />
        </el-form-item>
      </el-form>
      <div class="actions">
        <el-button @click="load">重置</el-button>
        <el-button type="primary" :loading="saving" @click="save">保存</el-button>
      </div>
    </el-card>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api'

const loading = ref(false)
const saving = ref(false)
const note = ref('')

const load = async () => {
  loading.value = true
  try {
    const { data } = await api.salesRankingNote()
    note.value = data?.data?.note || ''
  } finally {
    loading.value = false
  }
}

const save = async () => {
  saving.value = true
  try {
    await api.saveSalesRankingNote({ note: note.value })
    ElMessage.success('排行说明已保存')
  } catch (error) {
    console.error(error)
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<style scoped>
.page {
  padding: 24px;
}
.card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.hint {
  color: #909399;
  font-size: 13px;
}
.actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
