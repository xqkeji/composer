<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class Status extends ListItem
{
    protected $name = 'status';
    protected $text = 'Status';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
