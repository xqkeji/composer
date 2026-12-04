<?php
namespace xqkeji\app\demo\form;

use xqkeji\form\Form;

class ArticleList extends Form
{
    protected $name = 'article_list';

    // 表单元素列表
    protected $el = [
        '~Title',
        '~Status',
        '~CreatedAt',
        '~SubmitReset',
    ];
}
