<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Ordernum extends Text
{
    protected $name = 'ordernum';
    protected $text = 'Ordernum';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
        'placeholder' => '请输入Ordernum',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
