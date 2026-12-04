<?php
namespace xqkeji\app\demo\table;

use xqkeji\form\TreegridTable;

class Dept extends TreegridTable
{
    protected $name = 'demo_dept';
    protected $foot = '~FootDept';

    // 表格元素列表
    protected $el = [
        '@Id',
        '~NameDept',
        '@Status',
        '~EditDeleteDept',
    ];
}
