<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Name extends Text
{
    protected $name = 'name';
    protected $text = 'Name';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
