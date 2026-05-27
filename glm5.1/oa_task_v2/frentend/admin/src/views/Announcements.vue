<template>
  <div class="page">
    <el-card>
      <template #header>
        <div class="card-header">发布公告</div>
      </template>
      <el-form :model="form" label-width="80px">
        <el-form-item label="标题">
          <el-input v-model="form.title" />
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="form.category">
            <el-option label="系统" value="system" />
            <el-option label="任务" value="task" />
            <el-option label="通用" value="general" />
          </el-select>
        </el-form-item>
        <el-form-item label="内容">
          <el-input type="textarea" rows="4" v-model="form.content" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="publish">发布公告</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card style="margin-top: 16px;">
      <el-table :data="list" stripe>
        <el-table-column prop="title" label="标题" />
        <el-table-column prop="category" label="分类" />
        <el-table-column prop="publish_status" label="状态" />
      </el-table>
    </el-card>
  </div>
</template>

<script setup>
import { reactive, ref, onMounted } from 'vue'
import { api } from '../api'

const list = ref([])
const form = reactive({ title: '', category: 'general', content: '' })

const fetchAnnouncements = async () => {
  const { data } = await api.announcements()
  list.value = data.data.items || []
}

const publish = async () => {
  if (!form.title || !form.content) {
    return ElMessage.error('请填写完整')
  }
  await api.publishAnnouncement({ ...form, publish_status: 'published' })
  Object.assign(form, { title: '', category: 'general', content: '' })
  fetchAnnouncements()
}

onMounted(() => {
  fetchAnnouncements()
})
</script>

<style scoped>
.page {
  padding: 24px;
}
.card-header {
  font-weight: 600;
}
</style>
