<?php
namespace xqkeji\app\demo\table\element;

use xqkeji\form\element\ListItem;
use xqkeji\mvc\builder\Model;

class CreatedAt extends ListItem
{
    protected $name = 'created_at';
    protected $text = 'CreatedAt';
    protected $attrs = [
        'style' => 'min-width:200px;',
    ];
}
