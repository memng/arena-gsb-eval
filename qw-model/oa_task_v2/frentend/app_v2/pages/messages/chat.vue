<template>
  <view class="chat-page">
    <view v-if="roomType === 'group'" class="room-bar">
      <view class="room-title">
        <text class="label">群聊名称</text>
        <text class="value">{{ roomInfo.name || '群聊' }}</text>
      </view>
      <view class="room-actions">
        <button
          v-if="canManageMembers"
          class="outline-btn"
          size="mini"
          @click="openMemberManager"
        >
          成员管理
        </button>
        <button
          v-if="canRename"
          class="rename-btn"
          size="mini"
          :loading="renaming"
          :disabled="renaming"
          @click="promptRename"
        >
          修改名称
        </button>
      </view>
    </view>
    <scroll-view
      scroll-y
      class="chat-body"
      :scroll-into-view="scrollTarget"
      scroll-with-animation
      @scrolltolower="loadMore"
    >
      <view
        v-for="msg in messages"
        :key="msg.id"
        :id="`msg-${msg.id}`"
        class="message-item"
        :class="{ mine: isMine(msg) }"
      >
        <image class="avatar" :src="resolveAvatar(msg)" mode="aspectFill" />
        <view class="bubble">
          <view v-if="msg.message_type === 'image'" class="content media">
            <image class="media-image" :src="msg.media?.url" mode="widthFix" @click="previewImage(msg)" />
          </view>
          <view v-else-if="msg.message_type === 'video'" class="content media">
            <video class="media-video" :src="msg.media?.url" controls />
          </view>
          <view v-else-if="msg.message_type === 'file'" class="content media file-card">
            <view class="file-info">
              <view class="file-name">{{ displayFileName(msg) }}</view>
              <view class="file-size">{{ formatFileSize(msg.media?.file_size) }}</view>
            </view>
            <button class="file-download" size="mini" @click.stop="downloadFile(msg)">下载</button>
          </view>
          <view v-else class="content">{{ msg.content }}</view>
          <view class="meta">
            <text>{{ msg.sender_name || '' }} · {{ msg.created_at }}</text>
            <text
              v-if="isMine(msg)"
              class="read-state"
              @click.stop="openReceipt(msg)"
            >
              {{ receiptLabel(msg) }}
            </text>
          </view>
        </view>
      </view>
      <view v-if="!messages.length" class="empty">暂无聊天记录，快来打个招呼吧</view>
    </scroll-view>
    <view class="chat-input">
      <view class="tool-row">
        <button class="icon-btn" size="mini" @click="chooseMedia">图片/视频</button>
        <button class="icon-btn" size="mini" @click="chooseFile">文件</button>
      </view>
      <view class="input-row">
        <textarea
          v-model="inputValue"
          class="input"
          placeholder="输入消息内容"
          auto-height
          confirm-type="send"
          @confirm="sendMessage"
        ></textarea>
        <button class="send-btn" size="mini" :loading="sending" :disabled="sending" @click="sendMessage">发送</button>
      </view>
    </view>
  </view>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import { onLoad, onShow, onHide, onUnload } from '@dcloudio/uni-app'
import store from '../../store'
import { api, uploadFile } from '../../utils/request'
import { refreshMessageSummary } from '../../utils/message-center'

const roomId = ref(null)
const roomInfo = ref({})
const messages = ref([])
const inputValue = ref('')
const sending = ref(false)
const renaming = ref(false)
const scrollTarget = ref('')
let timer = null

const currentUser = computed(() => store.state.profile || {})
const currentUserId = computed(() => currentUser.value.id)
const roomType = computed(() => roomInfo.value.type || 'direct')
const canRename = computed(() => roomType.value === 'group' && (roomInfo.value.can_rename || roomInfo.value.role === 'owner'))
const canManageMembers = computed(() => roomType.value === 'group' && roomInfo.value.role === 'owner')
const roomMembers = computed(() => roomInfo.value.members || [])
const removableMembers = computed(() =>
  roomMembers.value.filter(
    (member) => member.id !== currentUserId.value && (member.role || 'member') !== 'owner'
  )
)

const fetchMessages = async () => {
  if (!roomId.value) return
  const res = await api.chatMessages(roomId.value, { limit: 100 })
  messages.value = res.items || []
  roomInfo.value = res.room || {}
  applyRoomTitle()
  await markRead()
  await nextTick()
  scrollToBottom()
}

const markRead = async () => {
  if (!messages.value.length) return
  const last = messages.value[messages.value.length - 1]
  await api.chatMarkRead(roomId.value, { message_id: last.id })
  refreshMessageSummary()
}

const sendMessage = async () => {
  const content = inputValue.value.trim()
  if (!content || !roomId.value || sending.value) {
    return
  }
  sending.value = true
  try {
    const res = await api.chatSend(roomId.value, { content, message_type: 'text' })
    messages.value.push(res.message)
    inputValue.value = ''
    await nextTick()
    scrollToBottom()
    refreshMessageSummary()
  } catch (error) {
    uni.showToast({ title: '发送失败', icon: 'none' })
  } finally {
    sending.value = false
  }
}

const deriveFileName = (filePath = '', provided = '') => {
  if (provided && provided.trim()) return provided.trim()
  if (!filePath) return ''
  const normalized = filePath.split('?')[0]
  const parts = normalized.split(/[/\\]/)
  return (parts.pop() || '').trim()
}

const sendMedia = async (filePath, messageType, fileName = '') => {
  if (!roomId.value || sending.value) return
  sending.value = true
  try {
    uni.showLoading({ title: '发送中', mask: true })
    const uploadRes = await uploadFile(filePath)
    const displayName = deriveFileName(filePath, fileName) || uploadRes.file_name || ''
    const payload = {
      message_type: messageType,
      media_id: uploadRes.media_id,
      content: displayName,
      display_name: displayName
    }
    const res = await api.chatSend(roomId.value, payload)
    messages.value.push(res.message)
    await nextTick()
    scrollToBottom()
    refreshMessageSummary()
  } catch (error) {
    uni.showToast({ title: '发送失败', icon: 'none' })
  } finally {
    sending.value = false
    uni.hideLoading()
  }
}

const chooseMedia = () => {
  uni.showActionSheet({
    itemList: ['发送图片', '发送视频'],
    success: (res) => {
      if (res.tapIndex === 0) {
        chooseImage()
      } else {
        chooseVideo()
      }
    }
  })
}

const chooseImage = () => {
  if (sending.value) return
  uni.chooseImage({
    count: 1,
    sizeType: ['compressed'],
    success: (res) => {
      const path = res.tempFilePaths?.[0]
      if (path) {
        sendMedia(path, 'image')
      }
    }
  })
}

const chooseVideo = () => {
  if (sending.value) return
  uni.chooseVideo({
    sourceType: ['album', 'camera'],
    compressed: true,
    success: (res) => {
      if (res.tempFilePath) {
        sendMedia(res.tempFilePath, 'video')
      }
    }
  })
}

const chooseFile = () => {
  if (sending.value) return
  if (typeof uni.chooseMessageFile !== 'function') {
    uni.showToast({ title: '当前环境不支持文件选择', icon: 'none' })
    return
  }
  const extensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'jpg', 'jpeg', 'png']
  uni.chooseMessageFile({
    count: 1,
    type: 'all',
    extension: extensions,
    success: (res) => {
      const file = (res.tempFiles || [])[0]
      if (file?.path) {
        sendMedia(file.path, 'file', file.name || '')
      }
    }
  })
}

const previewImage = (msg) => {
  const url = msg?.media?.url
  if (!url) return
  const urls = messages.value
    .filter((item) => item.message_type === 'image' && item.media?.url)
    .map((item) => item.media.url)
  uni.previewImage({
    urls,
    current: url
  })
}

const downloadFile = (msg) => {
  const url = msg?.media?.url
  if (!url) {
    uni.showToast({ title: '暂无可下载的文件', icon: 'none' })
    return
  }
  uni.showLoading({ title: '下载中', mask: true })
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

const formatFileSize = (size = 0) => {
  if (!size) return ''
  if (size < 1024) return `${size}B`
  if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)}KB`
  return `${(size / 1024 / 1024).toFixed(1)}MB`
}

const displayFileName = (msg) => {
  const pickName = (...names) => names.find((n) => typeof n === 'string' && n.trim() !== '')
  const raw = pickName(msg?.content, msg?.media?.file_name)
  if (!raw) return '文件'
  const name = raw.trim()
  const dot = name.lastIndexOf('.')
  if (dot > 0 && dot < name.length - 1) {
    const base = name.slice(0, dot).trim()
    const ext = name.slice(dot)
    return base ? name : `文件${ext}`
  }
  return name
}

const receiptLabel = (msg) => {
  const receipt = msg?.receipt || {}
  if (roomType.value === 'direct') {
    return receipt.peer_read ? '已读' : '未读'
  }
  const readCount = typeof receipt.read_count === 'number' ? receipt.read_count : 0
  const unreadCount = typeof receipt.unread_count === 'number' ? receipt.unread_count : 0
  if (receipt.read_all) {
    return '全部已读'
  }
  return `已读${readCount}/未读${unreadCount}`
}

const openReceipt = (msg) => {
  if (!isMine(msg)) return
  const receipt = msg?.receipt || {}
  const readNames = (receipt.readers || []).map((u) => u.name || '成员').join('、') || '无'
  const unreadNames = (receipt.unreaders || []).map((u) => u.name || '成员').join('、') || '无'
  uni.showModal({
    title: '阅读情况',
    content: `已读（${receipt.read_count || 0}）：${readNames}\n未读（${receipt.unread_count || 0}）：${unreadNames}`,
    showCancel: false
  })
}

const scrollToBottom = () => {
  if (!messages.value.length) return
  const last = messages.value[messages.value.length - 1]
  scrollTarget.value = `msg-${last.id}`
}

const isMine = (msg) => {
  return msg.sender_id === currentUserId.value
}

const resolveAvatar = (msg) => {
  if (isMine(msg)) {
    return currentUser.value.avatar_url || '/static/icons/avatar.png'
  }
  return msg.sender_avatar || '/static/icons/avatar.png'
}

const promptRename = () => {
  if (!canRename.value || renaming.value) return
  const currentName = roomInfo.value.name || ''
  uni.showModal({
    title: '修改群名称',
    editable: true,
    placeholderText: '请输入群名称',
    content: currentName,
    success: (res) => {
      if (!res.confirm) return
      if (typeof res.content !== 'string') {
        uni.showToast({ title: '当前版本暂不支持改名输入', icon: 'none' })
        return
      }
      const nextName = res.content.trim()
      if (!nextName) {
        uni.showToast({ title: '请输入群名称', icon: 'none' })
        return
      }
      doRename(nextName)
    }
  })
}

const doRename = async (name) => {
  if (!roomId.value || renaming.value) return
  renaming.value = true
  try {
    await api.chatRename(roomId.value, { name })
    roomInfo.value = { ...roomInfo.value, name }
    applyRoomTitle()
    uni.showToast({ title: '已更新', icon: 'success' })
  } catch (error) {
    uni.showToast({ title: '修改失败', icon: 'none' })
  } finally {
    renaming.value = false
  }
}

const loadMore = () => {
  // reserved for pagination
}

const openMemberManager = () => {
  if (!canManageMembers.value) return
  uni.showActionSheet({
    itemList: ['添加成员', '移除成员'],
    success: (res) => {
      if (res.tapIndex === 0) {
        openAddMembers()
      } else if (res.tapIndex === 1) {
        openRemoveMemberSheet()
      }
    }
  })
}

const openAddMembers = () => {
  if (!roomId.value) return
  const existingIds = roomMembers.value.map((item) => item.id).filter(Boolean)
  const params = [
    'mode=group',
    'operation=add',
    `roomId=${roomId.value}`,
    `title=${encodeURIComponent('选择成员')}`
  ]
  if (existingIds.length) {
    params.push(`exclude=${existingIds.join(',')}`)
  }
  uni.navigateTo({
    url: `/pages/messages/contact-select?${params.join('&')}`
  })
}

const openRemoveMemberSheet = () => {
  const candidates = removableMembers.value || []
  if (!candidates.length) {
    uni.showToast({ title: '暂无可移除的成员', icon: 'none' })
    return
  }
  uni.showActionSheet({
    itemList: candidates.map((item) => item.name || '成员'),
    success: (res) => {
      const target = candidates[res.tapIndex]
      if (target?.id) {
        removeMember(target.id)
      }
    }
  })
}

const removeMember = async (targetId) => {
  if (!roomId.value || !targetId) return
  uni.showLoading({ title: '处理中', mask: true })
  try {
    await api.chatRemoveMember(roomId.value, targetId)
    uni.showToast({ title: '已移除', icon: 'success' })
    await fetchMessages()
  } catch (error) {
    uni.showToast({ title: '操作失败', icon: 'none' })
  } finally {
    uni.hideLoading()
  }
}

const startPolling = () => {
  if (timer) return
  timer = setInterval(() => {
    fetchMessages()
  }, 5000)
}

const stopPolling = () => {
  if (timer) {
    clearInterval(timer)
    timer = null
  }
}

const applyRoomTitle = () => {
  if (roomInfo.value && roomInfo.value.name) {
    uni.setNavigationBarTitle({ title: roomInfo.value.name })
  }
}

onLoad((options) => {
  if (options?.id) {
    roomId.value = Number(options.id)
  }
  if (options?.title) {
    uni.setNavigationBarTitle({ title: decodeURIComponent(options.title) })
  }
  fetchMessages()
})

onShow(() => {
  fetchMessages()
  startPolling()
})

onHide(() => {
  stopPolling()
})

onUnload(() => {
  stopPolling()
})
</script>

<style scoped lang="scss">
.chat-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #f6f7fb;
}
.room-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16rpx 24rpx;
  background: #fff;
  border-bottom: 1rpx solid #f0f0f0;
}
.room-actions {
  display: flex;
  gap: 12rpx;
}
.room-title {
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}
.room-title .label {
  font-size: 22rpx;
  color: #999;
}
.room-title .value {
  font-size: 30rpx;
  font-weight: 600;
  color: #333;
}
.rename-btn {
  background: #1677ff;
  color: #fff;
  border-radius: 20rpx;
  padding: 0 18rpx;
}
.outline-btn {
  background: #fff;
  color: #1677ff;
  border-radius: 20rpx;
  border: 1rpx solid #d6e4ff;
  padding: 0 18rpx;
}
.chat-body {
  flex: 1;
  padding: 32rpx;
  box-sizing: border-box;
}
.message-item {
  display: flex;
  align-items: flex-end;
  margin-bottom: 24rpx;
}
.message-item.mine {
  flex-direction: row-reverse;
}
.message-item .avatar {
  width: 64rpx;
  height: 64rpx;
  border-radius: 50%;
  margin: 0 12rpx;
}
.bubble {
  max-width: 520rpx;
  background: #fff;
  border-radius: 16rpx;
  padding: 16rpx;
  box-shadow: 0 8rpx 16rpx rgba(0, 0, 0, 0.05);
}
.message-item.mine .bubble {
  background: #1677ff;
  color: #fff;
}
.content {
  font-size: 28rpx;
  word-break: break-all;
}
.content.media {
  padding: 0;
}
.media-image {
  width: 460rpx;
  max-height: 520rpx;
  border-radius: 12rpx;
  background: #f5f5f5;
}
.media-video {
  width: 460rpx;
  border-radius: 12rpx;
  overflow: hidden;
}
.file-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12rpx;
  padding: 12rpx;
  border-radius: 12rpx;
  border: 1rpx solid #e6e6e6;
  background: rgba(0, 0, 0, 0.02);
}
.message-item.mine .file-card {
  border-color: rgba(255, 255, 255, 0.35);
  background: rgba(255, 255, 255, 0.15);
}
.file-info {
  flex: 1;
}
.file-name {
  font-size: 26rpx;
  font-weight: 600;
}
.file-size {
  font-size: 22rpx;
  color: rgba(0, 0, 0, 0.45);
}
.message-item.mine .file-size {
  color: rgba(255, 255, 255, 0.7);
}
.file-download {
  background: #1677ff;
  color: #fff;
  border-radius: 24rpx;
  padding: 0 18rpx;
}
.message-item.mine .file-download {
  background: #fff;
  color: #1677ff;
}
.meta {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
  font-size: 22rpx;
  color: rgba(0, 0, 0, 0.45);
  margin-top: 8rpx;
}
.message-item.mine .meta {
  color: rgba(255, 255, 255, 0.7);
}
.read-state {
  color: #1677ff;
}
.message-item.mine .read-state {
  color: #fff;
}
.chat-input {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  padding: 20rpx 24rpx;
  background: #fff;
  box-shadow: 0 -4rpx 20rpx rgba(0, 0, 0, 0.04);
  gap: 12rpx;
}
.tool-row,
.input-row {
  display: flex;
  align-items: center;
  gap: 12rpx;
}
.input {
  flex: 1;
  background: #f6f7fb;
  border-radius: 20rpx;
  padding: 16rpx 20rpx;
  min-height: 80rpx;
  max-height: 200rpx;
}
.icon-btn {
  background: #f0f5ff;
  color: #1677ff;
  border-radius: 16rpx;
  padding: 0 18rpx;
}
.send-btn {
  background: #1677ff;
  color: #fff;
  border-radius: 24rpx;
}
.empty {
  text-align: center;
  color: #999;
  margin-top: 160rpx;
}
</style>
