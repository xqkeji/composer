<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class Title extends ListItem
{
    protected $name = 'title';
    protected $text = 'Title';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
