{{-- 账号表单：模式 B 隐藏片段，由列表页 layer.open(type:1) 打开；按钮由 layer 的 btn 数组固定在右下角 --}}
<style>
    #qzConnBox .layui-form-label { white-space: nowrap; }
    #qzConnBox .layui-form-item { margin-bottom: 15px; }
    #qzConnBox .field-tips { font-size: 14px; color: #5f5f5f; cursor: help; margin-left: 4px; vertical-align: middle; }
    #qzConnBox .field-tips:hover { color: #1e9fff; }
</style>
<div id="qzConnBox" style="display:none; height:100%; background:#fff;">
    <form class="layui-form" id="qzConnForm" lay-filter="qzConnForm" style="height:100%;">
        <input type="hidden" name="id" id="qzConnId" value="0">
        <div style="height:100%; overflow-y:auto; padding:15px 20px 5px 0;">
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnName">连接名称<i class="layui-icon layui-icon-tips field-tips" data-tips="后台列表与文件管理页的账号显示名，多账号时便于区分"></i></label>
                <div class="layui-input-block">
                    <input type="text" name="name" id="qzConnName" class="layui-input" lay-verify="required" placeholder="例如：全栈云盘主账号" autocomplete="off">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnBase">站点地址<i class="layui-icon layui-icon-tips field-tips" data-tips="云盘站点根地址，只填协议与域名，例如 https://pan.qzyun.net"></i></label>
                <div class="layui-input-block">
                    <input type="text" name="base_url" id="qzConnBase" class="layui-input" lay-verify="required" placeholder="https://pan.qzyun.net" autocomplete="off">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnEmail">登录邮箱<i class="layui-icon layui-icon-tips field-tips" data-tips="云盘登录邮箱，作为接口认证的账号标识"></i></label>
                <div class="layui-input-block">
                    <input type="text" name="email" id="qzConnEmail" class="layui-input" lay-verify="required" placeholder="name@example.com" autocomplete="off">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnPassword">登录密码<i class="layui-icon layui-icon-tips field-tips" data-tips="使用 APP_KEY 加密保存；编辑时留空表示保持原密码不变"></i></label>
                <div class="layui-input-block">
                    <input type="text" name="password" id="qzConnPassword" class="layui-input" placeholder="云盘登录密码" autocomplete="off">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnRoot">根目录<i class="layui-icon layui-icon-tips field-tips" data-tips="文件管理默认进入的目录 URI，个人空间为 cloudreve://my"></i></label>
                <div class="layui-input-block">
                    <input type="text" name="root_uri" id="qzConnRoot" class="layui-input" placeholder="cloudreve://my" autocomplete="off">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnStatus">状态</label>
                <div class="layui-input-block">
                    <input type="checkbox" name="status" id="qzConnStatus" value="1" lay-skin="switch" lay-text="启用|禁用">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnSort">排序</label>
                <div class="layui-input-block">
                    <input type="number" name="sort" id="qzConnSort" class="layui-input" value="0" min="0" placeholder="数字越小越靠前">
                </div>
            </div>
            <div class="layui-form-item">
                <label class="layui-form-label" for="qzConnRemark">备注</label>
                <div class="layui-input-block">
                    <textarea name="remark" id="qzConnRemark" class="layui-textarea" rows="2" placeholder="选填"></textarea>
                </div>
            </div>
        </div>
    </form>
</div>
