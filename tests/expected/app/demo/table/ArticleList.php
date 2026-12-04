<?php
namespace xqkeji\app\demo\table;

use xqkeji\form\Table;

class ArticleList extends Table
{
    protected $name = 'demo_article_list';
    protected $foot = '@Foot';

    // 表格元素列表
    protected $el = [
        '~Id',
        '~Title',
        '~Status',
        '~CreatedAt',
        '@EditDelete',
    ];
}
