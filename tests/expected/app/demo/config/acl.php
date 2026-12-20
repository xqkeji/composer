<?php
return [
    'admin' => [
        'auth' => [
            'user_login' => [
                'admin',
                'add',
                'edit',
                'delete',
                'change',
                'b_delete',
                'b_close',
            ],
            'index' => [
                'admin',
                'add',
                'edit',
                'delete',
                'change',
                'b_delete',
            ],
            'course' => [
                'admin',
                'add',
                'edit',
                'delete',
                'change',
                'b_delete',
                'export',
            ],
            'article_list' => [
                'add',
                'edit',
                'admin',
                'delete',
                'change',
                'b_delete',
            ],
            'dept' => [
                'add',
                'edit',
                'admin',
                'delete',
                'change',
                'move',
                'subnode',
                'export',
            ],
            'banner' => [
                'add',
                'edit',
                'admin',
                'delete',
                'change',
                'b_delete',
                'b_order',
            ],
            'article' => [
                'delete',
            ],
            'log' => [
                'index',
            ],
        ],
    ],
    'member' => [
    ],
    'guest' => [
        'help' => [
            'index',
        ],
    ],
];