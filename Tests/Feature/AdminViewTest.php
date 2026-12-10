<?php

namespace App\Apps\CmsproQzyun\Tests\Feature;

use App\Apps\CmsproQzyun\Tests\QzyunTestCase;

/**
 * 后台四个页面：可正常渲染且包含关键交互标记（UI 规范要点随页面一起回归）。
 */
class AdminViewTest extends QzyunTestCase
{
    public function test_文件管理页渲染文件管理器(): void
    {
        $this->actingAdmin();

        $response = $this->get('/admin/cmspro/qzyun/files');

        $response->assertOk();
        $response->assertSee('window.QZFiles', false);
        $response->assertSee('qz-toolbar', false);
        $response->assertSee('qzFilter', false);
        // 1.1.0：分类视图、上传目录、直链/标签/版本/活动入口
        $response->assertSee('qzCategory', false);
        $response->assertSee('qzUploadDir', false);
        $response->assertSee('data-action="direct"', false);
        $response->assertSee('data-action="direct-manage"', false);
        $response->assertSee('data-action="tags"', false);
        $response->assertSee('data-action="versions"', false);
        $response->assertSee('data-action="activities"', false);
        // 1.1.2：右下角上传队列（拖拽上传、进度、并行、覆盖开关）
        $response->assertSee('qzUploadPanel', false);
        $response->assertSee('qzUpOverwrite', false);
        $response->assertSee('qzDropOverlay', false);
    }

    public function test_账号管理页含站点筛选与表单片段(): void
    {
        $this->actingAdmin();

        $response = $this->get('/admin/cmspro/qzyun/connections');

        $response->assertOk();
        $response->assertSee('qzConnTable', false);
        $response->assertSee('全部站点', false);
        $response->assertSee('qzConnForm', false);
        // 站点筛选使用 Layui select（动态 options 后重新渲染）
        $response->assertSee('lay-filter="qzSiteFilter"', false);
        $response->assertSee("form.render('select', 'qzSearchForm')", false);
        $response->assertSee("form.on('select(qzSiteFilter)'", false);
        $response->assertDontSee('id="qzSite" lay-ignore', false);
        // 字段说明只由 field-tips 承载
        $response->assertSee('field-tips', false);
        $response->assertDontSee('layui-word-aux', false);
    }

    public function test_分享管理页可渲染(): void
    {
        $this->actingAdmin();

        $response = $this->get('/admin/cmspro/qzyun/shares');

        $response->assertOk();
        $response->assertSee('qzShareTable', false);
        $response->assertSee('复制链接', false);
        // 游标分页：完整 page 配置（客户端分页）+ 服务端「加载更多」
        $response->assertSee("layout: ['count', 'prev', 'page', 'next', 'limit']", false);
        $response->assertSee('qzShareMore', false);
        $response->assertSee('next_page_token', false);
        // 账号筛选使用 Layui select（动态 options 后重新渲染）
        $response->assertSee('lay-filter="qzShareConnFilter"', false);
        $response->assertSee("form.render('select', 'qzShareSearch')", false);
        $response->assertSee("form.on('select(qzShareConnFilter)'", false);
        $response->assertDontSee('id="qzShareConn" lay-ignore', false);
    }

    public function test_设置页底部保存栏固定贴底(): void
    {
        $this->actingAdmin();

        $response = $this->get('/admin/cmspro/qzyun/settings');

        $response->assertOk();
        $response->assertSee('qz-bottom-bar', false);
        $response->assertSee('position: fixed', false);
        $response->assertSee('保存设置', false);
        // I35：表单提交按钮走 lay-submit + lay-filter
        $response->assertSee('lay-submit', false);
        $response->assertSee('lay-filter="qzSettingSave"', false);
        $response->assertSee("form.on('submit(qzSettingSave)'", false);
        $response->assertDontSee('layui-word-aux', false);
    }

    public function test_文件页操作项使用真实按钮且带异步loading(): void
    {
        $this->actingAdmin();

        $response = $this->get('/admin/cmspro/qzyun/files');

        $response->assertOk();
        // C19：视图切换与右键菜单不再用 span/div 模拟按钮
        $response->assertSee('<button type="button" class="qz-view-btn', false);
        $response->assertSee('<button type="button" class="qz-menu-item', false);
        $response->assertDontSee('<span class="qz-view-btn', false);
        $response->assertDontSee('<div class="qz-menu-item', false);
        // I9：加载反馈改为顶部细进度条 + 骨架屏，不再整页遮罩
        $response->assertSee('qzProgress', false);
        $response->assertSee('progressStart', false);
        $response->assertDontSee('layer.load(1', false);
        // 1.1.3：左侧文件夹树 + 地址栏路径记忆（刷新 / 前进后退还原目录）
        $response->assertSee('qzTreeBody', false);
        $response->assertSee('history.pushState', false);
        $response->assertSee("'popstate'", false);
        // 同名冲突行内处理：小字说明 + 重命名 / 覆盖 / 删除
        $response->assertSee('qz-up-fix', false);
        $response->assertSee('有相同文件名的文件', false);
        // 1.1.4：树显隐开关、容量进度条、空目录拖拽提示、上传任务详情
        $response->assertSee('qzTreeToggle', false);
        $response->assertSee('qzCapBar', false);
        $response->assertSee('把文件 / 文件夹拖到这里即可上传', false);
        $response->assertSee('qz-up-detail', false);
        // 1.1.5：画廊视图、列设置、树筛选、面包屑折叠、批量冲突、预览导航、合并重试
        $response->assertSee('qzViewGallery', false);
        $response->assertSee('qzTreeFilter', false);
        $response->assertSee('qzUpBulk', false);
        $response->assertSee('qzColMenu', false);
        $response->assertSee('qz-crumb-menu', false);
        $response->assertSee('合并失败，已自动重新上传一次', false);
        $response->assertSee('previewStep', false);
    }
}
