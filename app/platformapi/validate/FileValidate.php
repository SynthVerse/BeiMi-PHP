<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\platformapi\validate;


use app\common\validate\BaseValidate;

/**
 * 文件验证
 * Class FileValidate
 * @package app\platformapi\validate
 */
class FileValidate extends BaseValidate
{
    protected $rule = [
        'id'   => 'require|number',
        'cid'  => 'require|number',
        'ids'  => 'require|array',
        'type' => 'require|in:10,20,30',
        'pid'  => 'require|number',
        'name' => 'require|max:20',
        'folder_id' => 'require|regex:/\A[1-9][0-9]{0,9}\z/|elt:4294967295',
        'mode' => ['require', 'regex' => '/\A(?:preview|confirm)\z/'],
        'version' => 'requireIf:mode,confirm|regex:/\A[a-f0-9]{64}\z/',
    ];

    protected $message = [
        'id.require'   => '缺少id参数',
        'cid.require'  => '缺少cid参数',
        'ids.require'  => '缺少ids参数',
        'type.require' => '缺少type参数',
        'pid.require'  => '缺少pid参数',
        'name.require' => '请填写分组名称',
        'name.max' => '分组名称长度须为20字符内',
        'folder_id.require' => '请选择要处理的素材文件夹',
        'folder_id.regex' => '素材文件夹编号格式错误',
        'folder_id.elt' => '素材文件夹编号格式错误',
        'mode.require' => '请选择预览或确认删除',
        'mode.regex' => '请选择预览或确认删除',
        'version.requireIf' => '请先预览删除范围',
        'version.regex' => '删除范围无效，请重新预览',
    ];


    /**
     * @notes id验证场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:32
     */
    public function sceneId()
    {
        return $this->only(['id']);
    }

    public function sceneDelCate()
    {
        return $this->only(['folder_id', 'mode', 'version']);
    }


    /**
     * @notes 重命名文件场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:32
     */
    public function sceneRename()
    {
        return $this->only(['id', 'name']);
    }


    /**
     * @notes 新增分类场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:33
     */
    public function sceneAddCate()
    {
        return $this->only(['type', 'pid', 'name']);
    }


    /**
     * @notes 编辑分类场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:33
     */
    public function sceneEditCate()
    {
        return $this->only(['id', 'name']);
    }


    /**
     * @notes 移动场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:33
     */
    public function sceneMove()
    {
        return $this->only(['ids', 'cid']);
    }


    /**
     * @notes 删除场景
     * @return FileValidate
     * @author 段誉
     * @date 2021/12/29 14:35
     */
    public function sceneDelete()
    {
        return $this->only(['ids']);
    }
}
