<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Status extends Text
{
    protected $name = 'status';
    protected $text = 'Status';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
