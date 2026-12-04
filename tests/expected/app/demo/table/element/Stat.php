<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class Stat extends ListItem
{
    protected $name = 'stat';
    protected $text = 'Stat';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
