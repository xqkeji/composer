<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Title extends Text
{
    protected $name = 'title';
    protected $text = 'Title';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
        'placeholder' => '请输入Title',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
