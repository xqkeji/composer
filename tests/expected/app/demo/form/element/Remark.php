<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class Remark extends Text
{
    protected $name = 'remark';
    protected $text = 'Remark';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
        'placeholder' => '请输入Remark',
    ];
    protected $template = '@row';
}
