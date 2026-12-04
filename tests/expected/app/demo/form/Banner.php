<?php
namespace xqkeji\app\demo\form;

use xqkeji\form\Form;

class Banner extends Form
{
    protected $name = 'banner';

    // 表单元素列表
    protected $el = [
        '~Title',
        '~Ordernum',
        '~SubmitReset',
    ];
}
