<template>
  <scroll-view scroll-y class="page">
    <view class="card">
      <view class="title">一、服务说明</view>
      <view class="text">
        本《用户服务协议》是您（以下简称“您”或“用户”）使用“黑马任务狂”小程序的法律协议。请在使用前仔细阅读并同意本协议，未成年人应在监护人陪同下阅读。本协议与《隐私政策》共同适用于您的账号注册、登录和使用。
      </view>
    </view>

    <view class="card">
      <view class="title">二、账号与登录</view>
      <view class="text">
        1. 您需提供实名信息（如姓名、手机号、部门信息等）用于账号注册、身份核验和权限分配。<br />
        2. 您应妥善保管账号及密码，不得将账号转借、出租或出借他人使用。如发现账号被他人使用，请及时联系管理员处理。<br />
        3. 如使用微信授权登录，我们将基于您的授权获取微信昵称与头像，用于完善账号资料及身份识别。
      </view>
    </view>

    <view class="card">
      <view class="title">三、信息收集与使用目的</view>
      <view class="text">
        为提供账号登录、消息通知、任务及订单管理、费用报销等功能，我们会根据最小必要原则收集并使用信息，包括但不限于：<br />
        1. 账号信息：手机号、登录密码、姓名、部门岗位等，用于账号创建、登录校验、权限控制。<br />
        2. 业务信息：任务记录、考勤记录、订单信息等，用于业务处理和留痕。<br />
        3. 设备信息及日志：设备标识、操作日志，用于安全审计、异常排查和服务优化。<br />
        4. 微信授权信息：经您同意后获取的头像、昵称，仅用于展示和识别。
      </view>
    </view>

    <view class="card">
      <view class="title">四、用户权利与义务</view>
      <view class="text">
        1. 您有权查询、更正、删除个人信息，或撤回授权。部分信息用于合规或安全留存时，删除和撤回可能受限。<br />
        2. 您应保证提交的信息真实、准确、合法，不得上传侵犯他人合法权益或违反法律法规的内容。<br />
        3. 如您需要注销账号，可通过企业管理员或客服渠道提出申请，我们将在核验后处理。账号注销后，我们将按法律法规要求保留必要记录。
      </view>
    </view>

    <view class="card">
      <view class="title">五、服务使用规范</view>
      <view class="text">
        1. 请勿利用本服务从事任何违法违规活动，包括但不限于破坏系统安全、侵害他人隐私、传播恶意程序等。<br />
        2. 我们可能因系统维护、升级或法律法规要求暂停或中止服务，并提前或事后通知您。对于不可抗力或第三方原因导致的服务中断，我们将在合理范围内协助处理。<br />
        3. 如您违反本协议，我们有权根据情节严重程度采取限制登录、冻结或终止服务等措施。
      </view>
    </view>

    <view class="card">
      <view class="title">六、协议更新与通知</view>
      <view class="text">
        我们可能根据业务或法律法规变化更新本协议。重大变更将通过页面提示、公告等方式通知您。若您继续使用服务，即视为接受更新后的协议；如您不同意，可停止使用并联系管理员处理。
      </view>
    </view>

    <view class="card">
      <view class="title">七、联系方式</view>
      <view class="text">
        如您对本协议或服务有任何疑问、投诉或建议，可通过企业管理员或官方客服渠道与我们联系，我们会尽快核实并回复。
      </view>
    </view>
  </scroll-view>
</template>

<style scoped lang="scss">
.page {
  min-height: 100vh;
  padding: 24rpx;
  box-sizing: border-box;
  background: #f5f6f8;
}
.card {
  background: #fff;
  border-radius: 20rpx;
  padding: 28rpx;
  margin-bottom: 20rpx;
  box-shadow: 0 8rpx 24rpx rgba(0, 0, 0, 0.05);
}
.title {
  font-size: 30rpx;
  font-weight: 600;
  margin-bottom: 12rpx;
  color: #111;
}
.text {
  font-size: 26rpx;
  color: #444;
  line-height: 1.7;
}
</style>
