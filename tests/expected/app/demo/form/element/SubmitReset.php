<?php
namespace xqkeji\app\demo\form\element;

use xqkeji\form\element\Text;

class SubmitReset extends Text
{
    protected $name = 'submit_reset';
    protected $text = 'SubmitReset';
    protected $attrs = [
        'required' => 'true',
        'class' => 'form-control',
    ];
    protected $filters = ['string'];
    protected $vt = ['$required'];
    protected $template = '@row';
}
