<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class Ordernum extends ListItem
{
    protected $name = 'ordernum';
    protected $text = 'Ordernum';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
