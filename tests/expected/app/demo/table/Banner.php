<?php
namespace xqkeji\app\demo\table;

use xqkeji\form\Table;

class Banner extends Table
{
    protected $name = 'demo_banner';
    protected $foot = '@Foot';

    protected $isDrag = true;

    // 表格元素列表
    protected $el = [
        '~Id',
        '~Title',
        '~Ordernum',
        '@EditDelete',
    ];
}
