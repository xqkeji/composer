<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class Id extends ListItem
{
    protected $name = 'id';
    protected $text = 'Id';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
