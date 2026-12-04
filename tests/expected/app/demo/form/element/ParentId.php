<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class ParentId extends Text
{
    protected $name = 'parent_id';
    protected $text = 'ParentId';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
