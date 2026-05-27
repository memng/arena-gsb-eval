import store from '../store'
import { stopMessagePolling } from './message-center'

const BASE_URL = uni.getStorageSync('API_BASE') || 'https://api.blkma.com/api'
const ASSET_BASE = BASE_URL.replace(/\/api\/?$/, '')
const LOGIN_PAGE = 'pages/auth/login'
const AUTH_PAGES = [LOGIN_PAGE, 'pages/auth/register']
let handlingUnauthorized = false

export function resolveAssetUrl(url) {
  if (!url) return ''
  if (/^https?:\/\//i.test(url)) return url
  const prefix = ASSET_BASE || BASE_URL
  if (!prefix) return url
  if (url.startsWith('/')) {
    return `${prefix}${url}`
  }
  return `${prefix}/${url}`
}

export function setBaseUrl(url) {
  uni.setStorageSync('API_BASE', url)
}

function getCurrentRoute() {
  if (typeof getCurrentPages !== 'function') return ''
  const pages = getCurrentPages() || []
  if (!pages.length) return ''
  const last = pages[pages.length - 1]
  return (last.route || last.$page?.fullPath || '').replace(/^\//, '')
}

function redirectToLogin() {
  uni.reLaunch({ url: '/pages/auth/login' })
}

function handleUnauthorized(message) {
  if (handlingUnauthorized) return
  handlingUnauthorized = true
  store.clearToken()
  store.setProfile(null)
  store.setMessageSummary({})
  stopMessagePolling()
  const route = getCurrentRoute()
  const content = message || '账号已在其他设备登录，请重新登录'
  if (AUTH_PAGES.includes(route)) {
    handlingUnauthorized = false
    redirectToLogin()
    return
  }
  uni.showModal({
    title: '登录失效',
    content,
    showCancel: false,
    success: redirectToLogin,
    fail: redirectToLogin,
    complete: () => {
      handlingUnauthorized = false
    }
  })
}

export function request(options) {
  const token = store.state.token
  // skip unread count polling when not logged in to avoid unnecessary 401
  if (!token && options.url === '/messages/unread-count') {
    return Promise.resolve({})
  }
  return new Promise((resolve, reject) => {
    const headers = options.header || {}
    if (!headers['Content-Type']) {
      headers['Content-Type'] = 'application/json'
    }
    if (token) {
      headers.Authorization = `Bearer ${token}`
    }
    uni.request({
      url: `${BASE_URL}${options.url}`,
      method: options.method || 'GET',
      data: options.data || {},
      header: headers,
      success: (res) => {
        if (res.statusCode === 401) {
          if (token) {
            handleUnauthorized(res.data?.message)
          }
          reject(res.data)
          return
        }
        if (res.statusCode >= 200 && res.statusCode < 300) {
          resolve(res.data.data)
        } else {
          uni.showToast({ title: res.data.message || '请求失败', icon: 'none' })
          reject(res.data)
        }
      },
      fail: (err) => {
        uni.showToast({ title: '网络异常', icon: 'none' })
        reject(err)
      }
    })
  })
}

export function uploadFile(filePath, formData = {}) {
  const token = store.state.token
  return new Promise((resolve, reject) => {
    uni.uploadFile({
      url: `${BASE_URL}/upload`,
      filePath,
      name: 'file',
      fileType: 'file',
      formData,
      header: {
        Authorization: token ? `Bearer ${token}` : ''
      },
      success: (res) => {
        try {
          const raw = res.data
          if (typeof raw === 'string' && raw.trim().startsWith('<')) {
            throw new Error('服务器返回异常响应')
          }
          const data = typeof raw === 'string' ? JSON.parse(raw || '{}') : raw || {}
          if (res.statusCode >= 200 && res.statusCode < 300) {
            const payload = data.data || {}
            if (payload.url) {
              payload.url = resolveAssetUrl(payload.url)
            }
            resolve(payload)
          } else {
            const message = data.message || '上传失败'
            uni.showToast({ title: message, icon: 'none' })
            reject(data)
          }
        } catch (error) {
          console.warn('upload parse failed', error, res.data)
          reject(error)
        }
      },
      fail: (err) => {
        uni.showToast({ title: '上传失败', icon: 'none' })
        reject(err)
      }
    })
  })
}

export const api = {
  login(payload) {
    return request({ url: '/auth/login', method: 'POST', data: payload })
  },
  register(payload) {
    return request({ url: '/auth/register', method: 'POST', data: payload })
  },
  profile() {
    return request({ url: '/auth/profile' })
  },
  updateProfile(payload = {}) {
    return request({ url: '/auth/profile', method: 'PUT', data: payload })
  },
  logout() {
    return request({ url: '/auth/logout', method: 'POST' })
  },
  departments() {
    return request({ url: '/departments' })
  },
  lookupStaff(params = {}) {
    return request({ url: '/lookups/staff', data: params })
  },
  currencies() {
    return request({ url: '/currencies' })
  },
  voltages() {
    return request({ url: '/voltages' })
  },
  reimburseList() {
    return request({ url: '/reimburse' })
  },
  createReimburse(payload) {
    return request({ url: '/reimburse', method: 'POST', data: payload })
  },
  leaveTypes() {
    return request({ url: '/leave-types' })
  },
  leaveList() {
    return request({ url: '/leave' })
  },
  createLeave(payload) {
    return request({ url: '/leave', method: 'POST', data: payload })
  },
  lookups() {
    return request({ url: '/lookups' })
  },
  suppliers(params = {}) {
    return request({ url: '/suppliers', data: params })
  },
  inventory(params = {}) {
    return request({ url: '/inventory', data: params })
  },
  consumeInventory(id, payload = {}) {
    return request({ url: `/inventory/${id}/consume`, method: 'POST', data: payload })
  },
  summary() {
    return request({ url: '/dashboard/summary' })
  },
  factoryBoard() {
    return request({ url: '/dashboard/factory-board' })
  },
  createFactoryOrder(payload) {
    return request({ url: '/dashboard/factory-board', method: 'POST', data: payload })
  },
  deleteFactoryOrder(orderId) {
    return request({ url: `/dashboard/factory-board/${orderId}`, method: 'DELETE' })
  },
  completeFactoryStep(orderId, stepId) {
    return request({ url: `/dashboard/factory-board/${orderId}/steps/${stepId}/complete`, method: 'POST' })
  },
  salesRanking(params = {}) {
    return request({ url: '/dashboard/sales-ranking', data: params })
  },
  orderList(params = {}) {
    return request({ url: '/orders', data: params })
  },
  orderDetail(id) {
    return request({ url: `/orders/${id}` })
  },
  updateOrder(id, payload) {
    return request({ url: `/orders/${id}`, method: 'PUT', data: payload })
  },
  orderProgress(id) {
    return request({ url: `/orders/${id}/progress` })
  },
  createOrder(payload) {
    return request({ url: '/orders', method: 'POST', data: payload })
  },
  addOrderDocument(id, payload) {
    return request({ url: `/orders/${id}/documents`, method: 'POST', data: payload })
  },
  taskList(params = {}) {
    return request({ url: '/tasks', data: params })
  },
  taskDetail(id) {
    return request({ url: `/tasks/${id}` })
  },
  createTask(payload) {
    return request({ url: '/tasks', method: 'POST', data: payload })
  },
  assignTask(id, payload) {
    return request({ url: `/tasks/${id}/assign`, method: 'POST', data: payload })
  },
  updateTaskStatus(id, payload) {
    return request({ url: `/tasks/${id}/status`, method: 'POST', data: payload })
  },
  updateProcurementTask(id, payload) {
    return request({ url: `/tasks/${id}/procurement`, method: 'POST', data: payload })
  },
  announcements(params = {}) {
    return request({ url: '/announcements', data: params })
  },
  announcementMarkRead(id) {
    return request({ url: `/announcements/${id}/read`, method: 'POST' })
  },
  notifications(params = {}) {
    return request({ url: '/notifications', data: params })
  },
  notificationMarkRead(id) {
    return request({ url: `/notifications/${id}/read`, method: 'POST' })
  },
  messageUnread() {
    return request({ url: '/messages/unread-count' })
  },
  chatConversations(params = {}) {
    return request({ url: '/chat/conversations', data: params })
  },
  chatCreate(payload) {
    return request({ url: '/chat/rooms', method: 'POST', data: payload })
  },
  chatRename(id, payload) {
    return request({ url: `/chat/rooms/${id}/name`, method: 'PUT', data: payload })
  },
  chatMessages(id, params = {}) {
    return request({ url: `/chat/rooms/${id}/messages`, data: params })
  },
  chatSend(id, payload) {
    return request({ url: `/chat/rooms/${id}/messages`, method: 'POST', data: payload })
  },
  chatAddMembers(id, payload = {}) {
    return request({ url: `/chat/rooms/${id}/members`, method: 'POST', data: payload })
  },
  chatRemoveMember(id, userId) {
    return request({ url: `/chat/rooms/${id}/members/${userId}`, method: 'DELETE' })
  },
  chatMarkRead(id, payload = {}) {
    return request({ url: `/chat/rooms/${id}/read`, method: 'POST', data: payload })
  },
  intentOrders(params = {}) {
    return request({ url: '/intent-orders', data: params })
  },
  intentOrderDetail(id) {
    return request({ url: `/intent-orders/${id}` })
  },
  serviceQrcode() {
    return request({ url: '/wechat/service-qrcode' })
  }
}
