<?php
return [
	//数据权限目录（行级）。缺这个文件、或缺某个入口键，都表示该入口不受行级管理。
	//三层「入口类型 ⇒ 控制器 ⇒ 方法」，与 acl.php 的动作列表同形；全部写法见框架 README 的 scope.php 一节。
	//内置四档 owner/dept/dept_child/all，数组的第一项就是没授权时的默认档。
	//
	//控制器只要出现在这里，它在 acl.php 里的每个方法都要有一格；
	//用 xqkeji:controller / xqkeji:table / xqkeji:action 新增的动作由生成器自动补登记。
	//
	/*
	//写法一：整个入口纳入，新增的控制器与方法自动生效
	'admin'=>true,

	//写法二：只列受管控制器（未列出的不受管理），整数键 true 是本层基线
	'member'=>[
		true,                                  //未列出的控制器也纳入
		'order'=>['admin', 'export'],          //这两个方法可选内置四档
		'log'=>['index' => ['owner', 'all']],   //列表只给「本人/全部」二选一
		'delete'=>'owner',                     //锁死本人：不给选、不进授权页
		'trace'=>false,                        //显式压掉上面的基线
	],
	*/
];
