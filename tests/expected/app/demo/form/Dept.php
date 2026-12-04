<?php
namespace xqkeji\app\demo\form;

use xqkeji\form\Form;

class Dept extends Form
{
    protected $name = 'dept';

    // 表单元素列表
    protected $el = [
        '~Name',
        '~ParentId',
        '~SubmitReset',
    ];
}
