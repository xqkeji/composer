<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class CreatedAt extends Text
{
    protected $name = 'created_at';
    protected $text = 'CreatedAt';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
