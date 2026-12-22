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
        'placeholder' => '请输入Status',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
