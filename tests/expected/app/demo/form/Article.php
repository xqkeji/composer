<?php
namespace xqkeji\app\demo\form;

use xqkeji\form\Form;

class Article extends Form
{
    protected $name = 'article';

    // 表单元素列表
    protected $el = [
        '~Title',
        '~Status',
        '~SelectDept',
        '~Content',
        '@SubmitReset',
    ];
}
