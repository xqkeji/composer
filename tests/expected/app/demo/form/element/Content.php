<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Content extends Text
{
    protected $name = 'content';
    protected $text = 'Content';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
        'placeholder' => '请输入Content',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
