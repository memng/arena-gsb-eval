<template>
  <scroll-view scroll-y class="page">
    <view v-if="loading" class="loading">加载中...</view>
    <template v-else>
      <view class="banner" v-if="order">
        <view>
          <view class="pi">PI号码：{{ order.pi_number }}</view>
          <view class="product">客户：{{ order.customer_name }}</view>
        </view>
        <view class="deadline">截止 {{ order.expected_delivery_at || '待定' }}</view>
      </view>

      <view class="summary-card">
        <view>已上传 {{ documentSummary.uploaded }}/{{ documentSummary.required_total }} 项</view>
        <view class="tip">{{ documentSummary.status_label || '待上传文件' }}</view>
      </view>

      <view class="card" v-for="section in sections" :key="section.title">
        <view class="section-title">{{ section.title }}</view>
        <view
          class="folder"
          v-for="item in section.items"
          :key="item.value"
        >
          <view class="folder-header" @click="pickFile(item)">
            <view>
              <view class="folder-name">{{ item.label }}</view>
              <view class="tip">
                {{ item.files?.length ? `已上传 ${item.files.length} 个文件` : '支持PDF、WORD、图片格式' }}
              </view>
            </view>
            <view class="folder-right">
              <text :class="['status-text', item.uploaded ? 'done' : 'pending']">
                {{ item.uploaded ? '已上传' : '未上传' }}
              </text>
              <text class="upload-link">
                {{ uploadingType === item.value ? '上传中...' : item.uploaded ? '继续上传' : '上传' }}
              </text>
            </view>
          </view>
          <view v-if="item.files && item.files.length" class="file-list">
            <view
              v-for="file in item.files"
              :key="file.id"
              class="file-item"
              @click.stop="previewDocument(file, item.files)"
            >
              <view class="file-meta">
                <text class="file-name">{{ file.file_name || '附件' }}</text>
                <text class="file-time">{{ file.uploaded_at || '刚刚' }}</text>
              </view>
              <text class="file-open">查看</text>
            </view>
          </view>
        </view>
      </view>

      <view class="footer">
        <button class="outline" @click="cancel">返回</button>
        <button class="primary" @click="complete">完成</button>
      </view>
    </template>
  </scroll-view>
</template>

<script setup>
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { api, uploadFile, resolveAssetUrl } from '../../../utils/request'

const orderId = ref(null)
const order = ref(null)
const loading = ref(true)
const uploadingType = ref('')
const documentSummary = ref({
  uploaded: 0,
  required_total: 6,
  status_label: '待上传文件'
})

const baseSections = [
  {
    title: '任务发起人需上传文件',
    items: [
      { value: 'pi', label: 'PI文件(合同)' },
      { value: 'commercial_invoice', label: '商业发票' },
      { value: 'customs_declaration', label: '报关单' },
      { value: 'bill_of_lading', label: '提单' },
      { value: 'freight_invoice', label: '海运费用发票' }
    ]
  },
  {
    title: '财务需上传文件',
    items: [{ value: 'payment_receipt', label: '水单' }]
  }
]

const normalizeDocuments = (documents = []) =>
  (documents || []).map((doc) => ({
    ...doc,
    url: resolveAssetUrl(doc.url),
    uploaded_at: doc.uploaded_at ? doc.uploaded_at.slice(0, 16) : ''
  }))

const sections = ref(createSections())

function createSections(documents = []) {
  const docMap = {}
  normalizeDocuments(documents).forEach((doc) => {
    if (!doc.doc_type) return
    if (!docMap[doc.doc_type]) {
      docMap[doc.doc_type] = []
    }
    docMap[doc.doc_type].push(doc)
  })
  return baseSections.map((section) => ({
    title: section.title,
    items: section.items.map((item) => {
      const files = docMap[item.value] || []
      const latest = files[files.length - 1] || {}
      return {
        ...item,
        uploaded: files.length > 0,
        uploaded_at: latest.uploaded_at || '',
        files
      }
    })
  }))
}

const computeSummary = (documents = [], orderStatus = '') => {
  const required = baseSections.reduce((acc, section) => acc + section.items.length, 0)
  const uploadedTypes = new Set(
    documents.map((doc) => doc.doc_type).filter((type) => typeof type === 'string' && type)
  )
  let statusLabel = '待上传文件'
  if (uploadedTypes.size >= required && required > 0) {
    statusLabel = '待管理员审核'
  } else if (uploadedTypes.size > 0) {
    statusLabel = '继续上传'
  }
  if (orderStatus === 'cancelled') {
    statusLabel = '审核驳回'
  }
  return {
    uploaded: uploadedTypes.size,
    required_total: required,
    status_label: statusLabel
  }
}

const fetchDetail = async (id) => {
  loading.value = true
  try {
    const res = await api.orderDetail(id)
    order.value = res.order || null
    sections.value = createSections(res.documents || [])
    documentSummary.value = res.document_summary || computeSummary(res.documents || [], res.order?.status)
  } catch (error) {
    console.error('fetch order detail failed', error)
    uni.showToast({ title: '加载失败', icon: 'none' })
  } finally {
    loading.value = false
  }
}

const chooseAnyFile = () =>
  new Promise((resolve, reject) => {
    const supportedExtensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'jpg', 'jpeg', 'png']

    const pickFromAlbumOrCamera = () => {
      if (typeof uni.chooseMedia === 'function') {
        uni.chooseMedia({
          count: 1,
          mediaType: ['image', 'video'],
          sourceType: ['album', 'camera'],
          success: (res) => {
            const file = res.tempFiles?.[0]
            resolve(file?.tempFilePath || file?.path || '')
          },
          fail: reject
        })
        return
      }
      uni.chooseImage({
        count: 1,
        sourceType: ['album', 'camera'],
        success: (res) => {
          const path = res.tempFilePaths?.[0] || ''
          resolve(path)
        },
        fail: reject
      })
    }

    const pickFromFiles = () => {
      const handleSuccess = (res) => {
        const file = res?.tempFiles?.[0] || res?.files?.[0]
        const path = file?.path || file?.tempFilePath || file?.filePath
        if (!path) {
          reject(new Error('未获取到文件路径'))
          return
        }
        resolve(path)
      }
      if (typeof wx !== 'undefined' && typeof wx.chooseFile === 'function') {
        wx.chooseFile({
          count: 1,
          extension: supportedExtensions,
          success: handleSuccess,
          fail: reject
        })
        return
      }
      if (typeof uni.chooseFile === 'function') {
        uni.chooseFile({
          count: 1,
          type: 'all',
          extension: supportedExtensions,
          success: handleSuccess,
          fail: reject
        })
        return
      }
      const fallbackToMessageFile = () => {
        if (typeof wx !== 'undefined' && typeof wx.chooseMessageFile === 'function') {
          wx.chooseMessageFile({
            count: 1,
            type: 'file',
            extension: supportedExtensions,
            success: handleSuccess,
            fail: reject
          })
          return
        }
        if (typeof uni.chooseMessageFile === 'function') {
          uni.chooseMessageFile({
            count: 1,
            type: 'file',
            extension: supportedExtensions,
            success: handleSuccess,
            fail: reject
          })
          return
        }
        pickFromAlbumOrCamera()
      }
      uni.showModal({
        title: '无法打开系统文件',
        content: '当前微信版本可能不支持直接打开手机文件管理器，是否使用微信文件选择？',
        confirmText: '微信文件',
        cancelText: '取消',
        success: (res) => {
          if (res.confirm) {
            fallbackToMessageFile()
          } else {
            reject(new Error('用户取消'))
          }
        },
        fail: reject
      })
    }

    uni.showActionSheet({
      itemList: ['拍摄或从相册选择', '从文件中选择'],
      success: (res) => {
        if (res.tapIndex === 1) {
          pickFromFiles()
        } else {
          pickFromAlbumOrCamera()
        }
      },
      fail: reject
    })
  })

const pickFile = async (item) => {
  if (!orderId.value || uploadingType.value) return
  try {
    uploadingType.value = item.value
    const filePath = await chooseAnyFile()
    if (!filePath) return
    const uploadRes = await uploadFile(filePath)
    if (!uploadRes?.media_id) {
      uni.showToast({ title: '上传失败', icon: 'none' })
      return
    }
    const result = await api.addOrderDocument(orderId.value, {
      doc_type: item.value,
      media_id: uploadRes.media_id
    })
    sections.value = createSections(result.documents || [])
    documentSummary.value = result.document_summary || documentSummary.value
    uni.showToast({ title: '上传成功', icon: 'success' })
  } catch (error) {
    if (error?.errMsg && error.errMsg.includes('cancel')) {
      return
    }
    console.error('upload document failed', error)
    uni.showToast({ title: '上传失败', icon: 'none' })
  } finally {
    uploadingType.value = ''
  }
}

const isImageFile = (file = {}) => {
  const type = (file.file_type || '').toLowerCase()
  if (type && type.includes('image')) return true
  const name = (file.file_name || '').toLowerCase()
  return /\.(png|jpe?g|gif|bmp|webp)$/.test(name)
}

const previewDocument = (file, siblings = []) => {
  const url = resolveAssetUrl(file?.url || '')
  if (!url) {
    uni.showToast({ title: '无法预览该文件', icon: 'none' })
    return
  }
  if (isImageFile(file)) {
    const urls = (siblings || [])
      .filter((item) => isImageFile(item))
      .map((item) => resolveAssetUrl(item.url || ''))
      .filter(Boolean)
    uni.previewImage({
      urls: urls.length ? urls : [url],
      current: url
    })
    return
  }
  uni.showLoading({ title: '打开中', mask: true })
  uni.downloadFile({
    url,
    success: (res) => {
      if (res.statusCode === 200) {
        uni.openDocument({
          filePath: res.tempFilePath,
          showMenu: true,
          fail: () => uni.showToast({ title: '无法打开文件', icon: 'none' })
        })
      } else {
        uni.showToast({ title: '下载失败', icon: 'none' })
      }
    },
    fail: () => {
      uni.showToast({ title: '下载失败', icon: 'none' })
    },
    complete: () => {
      uni.hideLoading()
    }
  })
}

const cancel = () => {
  uni.navigateBack()
}

const complete = () => {
  uni.showToast({ title: '已保存', icon: 'success' })
  setTimeout(() => {
    uni.navigateBack()
  }, 300)
}

onLoad((options) => {
  if (options?.id) {
    orderId.value = Number(options.id)
    fetchDetail(orderId.value)
  } else {
    loading.value = false
  }
})
</script>

<style scoped lang="scss">
.page {
  padding: 32rpx;
  background: #f6f7fb;
  min-height: 100vh;
}
.loading {
  text-align: center;
  color: #999;
  padding: 80rpx 0;
}
.banner {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  display: flex;
  justify-content: space-between;
  margin-bottom: 24rpx;
}
.pi {
  font-size: 24rpx;
  color: #999;
}
.product {
  font-size: 28rpx;
  font-weight: 600;
}
.deadline {
  color: #1677ff;
}
.summary-card {
  background: #fff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-bottom: 24rpx;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.summary-card .tip {
  color: #999;
  font-size: 24rpx;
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
.folder {
  border: 1rpx dashed #d9d9d9;
  border-radius: 16rpx;
  padding: 16rpx;
  margin-bottom: 12rpx;
  display: flex;
  flex-direction: column;
  gap: 12rpx;
}
.folder-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.folder-name {
  font-size: 26rpx;
}
.tip {
  font-size: 22rpx;
  color: #999;
  margin-top: 8rpx;
}
.folder-right {
  text-align: right;
}
.status-text {
  font-size: 24rpx;
  display: block;
}
.status-text.done {
  color: #52c41a;
}
.status-text.pending {
  color: #fa8c16;
}
.upload-link {
  font-size: 24rpx;
  color: #1677ff;
}
.file-list {
  border-top: 1rpx solid #f0f0f0;
  padding-top: 12rpx;
  display: flex;
  flex-direction: column;
  gap: 8rpx;
}
.file-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 8rpx 0;
  gap: 12rpx;
}
.file-meta {
  display: flex;
  flex-direction: column;
  flex: 1;
  min-width: 0;
}
.file-name {
  font-size: 24rpx;
  color: #333;
  max-width: 100%;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.file-time {
  font-size: 22rpx;
  color: #999;
}
.file-open {
  font-size: 24rpx;
  color: #1677ff;
  flex-shrink: 0;
}
.footer {
  display: flex;
  gap: 16rpx;
  margin-top: 24rpx;
}
.outline,
.primary {
  flex: 1;
  border-radius: 32rpx;
}
.outline {
  border: 1rpx solid #1677ff;
  color: #1677ff;
  background: #fff;
}
.primary {
  background: #1677ff;
  color: #fff;
}
</style>
