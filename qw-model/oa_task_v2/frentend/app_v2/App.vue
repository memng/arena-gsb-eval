<template>
  <view class="app-root">
    <slot />
  </view>
</template>

<script setup>
import { onLaunch, onShow } from '@dcloudio/uni-app'
import { loadToken } from './utils/auth'
import store from './store'
import { startMessagePolling, stopMessagePolling } from './utils/message-center'

const LOGIN_WHITELIST = ['pages/auth/login', 'pages/auth/register']

function currentRoute() {
  if (typeof getCurrentPages !== 'function') return ''
  const pages = getCurrentPages()
  if (!pages || !pages.length) return ''
  const last = pages[pages.length - 1]
  return (last.route || last.$page?.fullPath || '').replace(/^\//, '')
}

function ensureLoggedIn() {
  const route = currentRoute()
  if (store.state.token) return
  stopMessagePolling()
  if (!LOGIN_WHITELIST.includes(route)) {
    uni.reLaunch({ url: '/pages/auth/login' })
  }
}

onLaunch(() => {
  const token = loadToken()
  if (token) {
    store.setToken(token)
    startMessagePolling()
  } else {
    ensureLoggedIn()
  }
})

// 处理从后台回到前台或首次进入时的无 token 拦截
onShow(() => {
  ensureLoggedIn()
})
</script>

<style lang="scss">
.app-root,
page {
  background-color: #f5f6f8;
  font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Segoe UI', sans-serif;
}

scroll-view.page,
view.page,
.page {
  width: 100%;
  box-sizing: border-box;
  padding-right: 10rpx;
}
</style>
