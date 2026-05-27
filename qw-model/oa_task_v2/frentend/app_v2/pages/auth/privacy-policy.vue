<template>
  <scroll-view scroll-y class="page">
    <view class="card">
      <view class="title">一、引言</view>
      <view class="text">
        《隐私政策》旨在说明我们如何收集、使用、存储和保护您的个人信息。本政策适用于您使用“黑马任务狂”小程序的全部功能。请在使用前仔细阅读并同意本政策。
      </view>
    </view>

    <view class="card">
      <view class="title">二、我们收集的信息</view>
      <view class="text">
        我们遵循最小必要原则收集信息，以实现账号管理和业务处理：<br />
        1. 账号信息：手机号、登录密码、姓名、部门、岗位等，用于注册、登录校验、权限控制和通知。<br />
        2. 业务信息：任务、考勤、订单及报销等业务数据，用于业务流转和记录。<br />
        3. 微信授权信息：经您同意后获取的微信昵称与头像，用于账号识别和展示。<br />
        4. 设备及日志信息：设备型号、系统版本、操作日志等，用于安全审计、故障排查和性能优化。
      </view>
    </view>

    <view class="card">
      <view class="title">三、信息的使用目的</view>
      <view class="text">
        我们会将上述信息用于：<br />
        1. 提供和改进核心功能（账号登录、权限校验、消息通知、任务与订单管理、费用报销等）。<br />
        2. 保障账号与系统安全（风险识别、异常检测、防止恶意登录或数据泄露）。<br />
        3. 客服与沟通（处理咨询、投诉、工单反馈）。<br />
        4. 符合法律法规及监管要求的审计、留存或统计。
      </view>
    </view>

    <view class="card">
      <view class="title">四、信息的存储与保护</view>
      <view class="text">
        1. 信息存储在符合安全要求的服务器中，我们采取访问控制、加密传输、权限分级等措施保护您的信息。<br />
        2. 除法律法规另有要求外，我们会在实现业务目的所必需的期限内保存您的个人信息；超出期限后将删除或匿名化处理。<br />
        3. 如发生安全事件，我们将按照法律法规要求及时采取补救措施并向您告知。
      </view>
    </view>

    <view class="card">
      <view class="title">五、共享、转让与披露</view>
      <view class="text">
        我们不会向第三方出售您的个人信息。除以下情形外，也不会共享或披露：<br />
        1. 已获得您明示授权或同意；<br />
        2. 与法律法规、司法机关或监管机构要求相关；<br />
        3. 在涉及合并、分立、资产转让等交易时，我们会要求新的持有方继续受本政策约束，否则需重新获得您的授权。
      </view>
    </view>

    <view class="card">
      <view class="title">六、您的权利</view>
      <view class="text">
        1. 查询、更正、补充：您可在个人信息页面查看并修改部分信息，或通过管理员/客服渠道提出更正需求。<br />
        2. 删除与撤回：在不影响业务记录和合规留存的前提下，您可申请删除相关信息或撤回部分授权。<br />
        3. 注销账号：您可通过企业管理员或客服渠道申请注销账号，核验后我们将按法律法规要求处理数据。<br />
        4. 获取解释：您可就本政策和个人信息处理情况向我们咨询，我们将及时予以答复。
      </view>
    </view>

    <view class="card">
      <view class="title">七、政策更新</view>
      <view class="text">
        我们可能因业务、法律或监管要求更新本政策。重大变更将通过页面提示、公告等方式通知您。若您继续使用我们的服务，即视为接受更新后的政策。
      </view>
    </view>

    <view class="card">
      <view class="title">八、联系我们</view>
      <view class="text">
        如您对本政策有任何疑问、意见或投诉，可通过企业管理员或官方客服渠道与我们联系，我们将及时核实并处理。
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
