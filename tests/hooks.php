<?php
/**
 * 包事件钩子路径的回归（无第三方依赖，直接 php tests/hooks.php 跑）
 *
 * golden.php 驱动的是生成器类，插件自己的事件链路（Plugin::execute / App / AutoLoad / Asset）
 * 原先一处测试都没有，于是 1.2.29 把「宿主升级那一次运行里 trait 还驻留在旧版」的
 * Call to undefined method Plugin_composer_tmp0::pathWithin() 直接发到了用户机器上。
 * 本文件把这条链路当黑盒跑一遍，并静态守住「工具方法只能写成 Path::」这条不变量。
 *
 *   php tests/hooks.php     全部通过退出码 0，任一失败退出码 1
 */

$root = dirname(__DIR__);
$srcDir = $root . '/src';
require $root . '/tests/stubs.php';

$sb = str_replace('\\', '/', sys_get_temp_dir()) . '/xq-hooks';
if (is_dir($sb)) { xh_rrmdir($sb); }
@mkdir($sb . '/config', 0777, true);
@mkdir($sb . '/vendor/xqkeji/xq-app-demo/src', 0777, true);
@mkdir($sb . '/vendor/evil/spoof/src', 0777, true);
file_put_contents($sb . '/composer.json', json_encode(['name' => 'host/hooks', 'require' => new stdClass()], JSON_PRETTY_PRINT) . "\n");
file_put_contents($sb . '/config/composer.php', "<?php\r\nreturn [];");
file_put_contents($sb . '/config/loader.php', "<?php\r\nreturn [];");
// 正在安装的包自带的钩子类（autoload 尚未刷新，走 packageClassFile 包含）
file_put_contents($sb . '/vendor/xqkeji/xq-app-demo/src/Hook.php',
    "<?php\r\nnamespace xqkeji\\app\\demo;\r\nclass Hook\r\n{\r\n    public static function run()\r\n    {\r\n    }\r\n}\r\n");
// 命名空间伪装：声明 xqkeji\ 前缀但代码落在 vendor/evil 下
file_put_contents($sb . '/vendor/evil/spoof/src/Spoof.php',
    "<?php\r\nnamespace xqkeji\\spoof;\r\nclass Spoof\r\n{\r\n    public static function run()\r\n    {\r\n    }\r\n}\r\n");
// xqkeji:path 登记的本地联调包：vendor/xqkeji/<包> 是指向沙箱外开发树的联接，
// 已加载类的定义文件解析到开发树（xq-app-home 的 postInstall 就是这么被误拒的）
$devRoot = $sb . '-dev';
if (is_dir($devRoot)) { xh_rrmdir($devRoot); }
@mkdir($devRoot . '/xq-app-link/src', 0777, true);
file_put_contents($devRoot . '/xq-app-link/src/Linked.php',
    "<?php\r\nnamespace xqkeji\\app\\linked;\r\nclass Linked\r\n{\r\n    public static function run()\r\n    {\r\n    }\r\n}\r\n");
// 对照：同样经联接，但链接本身不在 vendor/xqkeji 下 → 仍须拒
@mkdir($sb . '/vendor/other', 0777, true);
@mkdir($devRoot . '/xq-app-outside/src', 0777, true);
file_put_contents($devRoot . '/xq-app-outside/src/Out.php',
    "<?php\r\nnamespace xqkeji\\app\\outside;\r\nclass Out\r\n{\r\n    public static function run()\r\n    {\r\n    }\r\n}\r\n");
if (is_dir($sb . '/vendor/xqkeji/xq-app-link')) { @unlink($sb . '/vendor/xqkeji/xq-app-link') || @rmdir($sb . '/vendor/xqkeji/xq-app-link'); }
if (is_dir($sb . '/vendor/other/xq-app-outside')) { @unlink($sb . '/vendor/other/xq-app-outside') || @rmdir($sb . '/vendor/other/xq-app-outside'); }
$linked = xh_mklink($devRoot . '/xq-app-link', $sb . '/vendor/xqkeji/xq-app-link');
if ($linked) { require $sb . '/vendor/xqkeji/xq-app-link/src/Linked.php'; }
$linkedOut = xh_mklink($devRoot . '/xq-app-outside', $sb . '/vendor/other/xq-app-outside');
if ($linkedOut) {
    require $sb . '/vendor/other/xq-app-outside/src/Out.php';
}
\Composer\Factory::$composerFile = $sb . '/composer.json';

spl_autoload_register(function ($class) use ($srcDir) {
    if (strpos($class, 'xqkeji\\composer\\') === 0) {
        $f = $srcDir . '/' . str_replace('\\', '/', substr($class, strlen('xqkeji\\composer\\'))) . '.php';
        if (is_file($f)) { require $f; }
    }
});

require $sb . '/vendor/evil/spoof/src/Spoof.php';

use xqkeji\composer\App;
use xqkeji\composer\Asset;
use xqkeji\composer\AutoLoad;
use xqkeji\composer\Path;
use xqkeji\composer\Plugin;

$pass = 0;
$fail = [];

/**
 * $want 为 null 表示不应抛错；否则为异常 message 必须包含的子串（不允许用「任意异常」蒙混）。
 * \Error（undefined method/class 之类）一律算失败——那正是发出去的 1.2.29 的形态。
 */
$check = function (string $label, ?string $want, callable $fn) use (&$pass, &$fail, $srcDir) {
    try {
        $fn();
        if ($want === null) { $pass++; echo "  ✓ {$label}\n"; return; }
        $fail[] = "{$label}（期望异常「{$want}」，实际没抛）";
        echo "  ✗ {$label}：期望异常「{$want}」，实际没抛\n";
    } catch (\Error $e) {
        $fail[] = "{$label}（" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . xh_short($e->getFile(), $srcDir) . ':' . $e->getLine() . '）';
        echo '  ✗ ' . $label . '：' . get_class($e) . ': ' . $e->getMessage()
            . ' @ ' . xh_short($e->getFile(), $srcDir) . ':' . $e->getLine() . "\n";
    } catch (\Throwable $e) {
        if ($want !== null && strpos($e->getMessage(), $want) !== false) { $pass++; echo "  ✓ {$label}\n"; return; }
        $fail[] = "{$label}（" . ($want === null ? '不应抛错，实际抛了' : "期望「{$want}」")
            . '，实际 ' . get_class($e) . ': ' . $e->getMessage() . '）';
        echo '  ✗ ' . $label . ($want === null ? '：不应抛错' : "：期望「{$want}」")
            . '，实际 ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
};

echo "包事件链路（宿主升级那一次运行也会走到这里）\n";

// Plugin::execute —— extra 里 cmd 的四种结局
$hook = function (array $cmd, ?array $param = null) {
    return function () use ($cmd, $param) {
        $entry = ['cmd' => $cmd];
        if ($param !== null) { $entry['param'] = $param; }
        Plugin::execute(['post-package-install' => [$entry]], 'post-package-install', 'xqkeji/xq-app-demo');
    };
};
$check('官方类 Asset::assertAssetScope 放行并执行', null, $hook(['xqkeji\\composer\\Asset', 'assertAssetScope'], ['www/asset/logo.png']));
$check('cmd 不是 [类, 方法] 形态', '非法的钩子定义', $hook(['xqkeji\\composer\\Asset']));
$check('命名空间伪装、文件在 vendor/evil 下的类', '被安全策略拒绝的钩子调用', $hook(['xqkeji\\spoof\\Spoof', 'run']));
$check('正在安装包内的类（autoload 未刷新，按包目录包含）', null, $hook(['xqkeji\\app\\demo\\Hook', 'run']));
// 本地联调包（path 仓库 = vendor/xqkeji 下的联接）：类已加载且定义文件解析到开发树，须放行；
// 同一条联接若不在 vendor/xqkeji 下，仍须拒——多出来的可信根只来自官方包目录本身。
if ($linked) {
    $check('vendor/xqkeji 下的联接指向开发树，其已加载类放行', null, $hook(['xqkeji\\app\\linked\\Linked', 'run']));
} else {
    echo "  - 跳过（本机建不了目录链接）：vendor/xqkeji 下的联接放行\n";
}
if ($linkedOut) {
    $check('联接不在 vendor/xqkeji 下（vendor/other）仍拒', '被安全策略拒绝的钩子调用', $hook(['xqkeji\\app\\outside\\Out', 'run']));
} else {
    echo "  - 跳过（本机建不了目录链接）：vendor/other 联接仍拒\n";
}
$check('类名里带 .. 的包内类', '被安全策略拒绝的钩子调用', $hook(['xqkeji\\app\\demo\\..\\..\\..\\evil\\Bad', 'run']));
$check('param 先收进项目根，再按 Asset 作用域判定', 'Asset 操作被拒绝', $hook(['xqkeji\\composer\\Asset', 'assertAssetScope'], ['config/app.php']));

// 参数落点约束
$check('processParams 拒掉越出项目根的参数', '越出项目根目录', function () { Plugin::processParams(['file' => '../../etc/passwd']); });

// 模块登记与自动加载登记
$check('App::addModule 写 config/composer.php', null, function () { App::addModule('demo', 'xqkeji/xq-app-demo'); });
$check('登记内容确实是 模块 => 包名', null, function () use ($sb) {
    $config = include $sb . '/config/composer.php';
    if (($config['demo'] ?? null) !== 'xqkeji/xq-app-demo') { throw new \Exception('config/composer.php 里没有 demo => xqkeji/xq-app-demo，实际 ' . var_export($config, true)); }
});
$check('App::addModule 拒绝非法模块名', '被安全策略拒绝的模块名', function () { App::addModule('../../x', 'xqkeji/xq-app-demo'); });
$check('App::addModule 拒绝非法包名', '被安全策略拒绝的包名', function () { App::addModule('demo', 'evil-name'); });
$check('App::removeModule 清掉登记', null, function () use ($sb) {
    App::removeModule('demo');
    $config = include $sb . '/config/composer.php';
    if (isset($config['demo'])) { throw new \Exception('removeModule 之后 demo 仍在 config/composer.php 里'); }
});
$check('AutoLoad::addLoad 写 config/loader.php', null, function () {
    AutoLoad::addLoad('xqkeji/xq-app-demo', ['psr-4' => ['xqkeji\\app\\demo\\' => 'src/']]);
});
$check('AutoLoad::removeLoad 收回登记', null, function () use ($sb) {
    AutoLoad::removeLoad('xqkeji/xq-app-demo', ['psr-4' => ['xqkeji\\app\\demo\\' => 'src/']]);
    $loader = include $sb . '/config/loader.php';
    if (in_array('xqkeji/xq-app-demo', $loader, true)) { throw new \Exception('removeLoad 之后 loader.php 仍登记着该包'); }
});

// Asset 侧守卫
$check('Asset::assertAllowedFile 拒绝 .php', '不允许的文件类型', function () { Asset::assertAllowedFile('www/asset/shell.php'); });
$check('Asset::assertDeleteScope 不清空目录本身', '不能整体清空', function () { Asset::assertDeleteScope('www/asset'); });

echo "\n静态资源版本戳（xq-res-* 落地后必须换 ?v=）\n";

// 沙箱根只有 composer.json，没有 config/container.php → 不该去引导框架，只回报跳过原因
$check('非 xq 站点只回报跳过原因，不引导框架', null, function () {
    $reason = Asset::bumpStaticVersion();
    if (!is_string($reason)) { throw new \Exception('未回报跳过原因：' . var_export($reason, true)); }
    if (strpos($reason, '静态资源版本戳未更新') === false) { throw new \Exception('原因没有点明未更新：' . $reason); }
    if (class_exists('xqkeji\\App') && strpos($reason, 'config/container.php') === false) {
        throw new \Exception('已装载扩展时应报缺 container.php，实际：' . $reason);
    }
});
$check('跳过不置位，同进程后续真站点仍会抬', null, function () {
    if (!is_string(Asset::bumpStaticVersion())) { throw new \Exception('首次跳过被当成已抬戳，同进程的下一个包不会再试'); }
});
$check('Plugin 对 xq-res-* 包调用版本戳抬升', null, function () use ($srcDir) {
    $text = file_get_contents($srcDir . '/Plugin.php');
    if (!preg_match("/if\\(str_starts_with\\(\\\$name,'xq-res-'\\)\\)\\s*\\{\\s*self::notifyStaticVersion\\(\\);/m", $text)) {
        throw new \Exception('runPackageHooks 里没有 xq-res-* → notifyStaticVersion 的分支');
    }
    if (!method_exists(Asset::class, 'bumpStaticVersion')) { throw new \Exception('Asset::bumpStaticVersion 不存在'); }
});

echo "\n框架配置缓存清理（post-autoload-dump 收尾）\n";

@mkdir($sb . '/runtime/app/cache/config', 0777, true);
@mkdir($sb . '/runtime/app/cache/lang/zh_cn', 0777, true);
@mkdir($sb . '/runtime/session', 0777, true);
@mkdir($sb . '/runtime/tree', 0777, true);
file_put_contents($sb . '/runtime/app/cache/config/admin_config.php', "<?php\r\nreturn [];");
file_put_contents($sb . '/runtime/app/cache/config/system_config.php', "<?php\r\nreturn [];");
file_put_contents($sb . '/runtime/app/cache/lang/zh_cn/lang.php', "<?php\r\nreturn [];");
// 同目录下的非缓存文件、以及 runtime 的其它子目录，都不该被这一次清理碰
file_put_contents($sb . '/runtime/app/cache/config/readme.txt', 'keep');
file_put_contents($sb . '/runtime/session/sess_demo', 'keep');
file_put_contents($sb . '/runtime/tree/dept.log', 'keep');

$check('只清 runtime/app/cache 里的 .php，session/uploads/日志不动', null, function () use ($sb) {
    $removed = Asset::clearConfigCache();
    if ($removed !== 3) { throw new \Exception("应清 3 个缓存文件，实际 {$removed}"); }
    foreach (['runtime/app/cache/config/admin_config.php', 'runtime/app/cache/config/system_config.php', 'runtime/app/cache/lang/zh_cn/lang.php'] as $gone) {
        if (is_file($sb . '/' . $gone)) { throw new \Exception("没删掉：{$gone}"); }
    }
    foreach (['runtime/app/cache/config/readme.txt', 'runtime/session/sess_demo', 'runtime/tree/dept.log'] as $keep) {
        if (!is_file($sb . '/' . $keep)) { throw new \Exception("误删：{$keep}（登录态或上传件被清掉是不可接受的）"); }
    }
});
$check('没有缓存时返回 0（幂等，重复派发不会报错）', null, function () use ($sb) {
    if (Asset::clearConfigCache() !== 0) { throw new \Exception('第二次调用仍报清理了文件'); }
    xh_rrmdir($sb . '/runtime');
    if (Asset::clearConfigCache() !== 0) { throw new \Exception('宿主没有 runtime 目录时不该报错或有返回值'); }
});
$check('clearCache 订到 post-autoload-dump 且实现在 Plugin 上', null, function () {
    $events = Plugin::getSubscribedEvents();
    $handler = $events[\Composer\Script\ScriptEvents::POST_AUTOLOAD_DUMP][0][0] ?? null;
    if ($handler !== 'clearCache') { throw new \Exception('post-autoload-dump 未指向 clearCache，实际 ' . var_export($handler, true)); }
    if (!method_exists(Plugin::class, 'clearCache')) { throw new \Exception('Plugin::clearCache 不存在'); }
    if (!method_exists(Asset::class, 'clearConfigCache')) { throw new \Exception('Asset::clearConfigCache 不存在'); }
});

echo "\n静态不变量（工具方法只能经由 Path:: 调用）\n";

// Path 的方法名全部来自活的类，新增方法不必改本测试
$helpers = get_class_methods(Path::class);
$offenders = [];
foreach (xh_iterate($srcDir) as $file) {
    if (strpos($file, '/example/') !== false || basename($file) === 'Path.php') { continue; }
    $text = file_get_contents($file);
    $declared = [];
    foreach ($helpers as $h) {
        if (preg_match('/function\s+' . preg_quote($h, '/') . '\s*\(/', $text)) { $declared[] = $h; }
        foreach (['self::' . $h, 'static::' . $h, '$this->' . $h, 'Context::' . $h, 'PathTrait::' . $h] as $bad) {
            if (strpos($text, $bad) !== false && !in_array($h, $declared, true)) {
                $offenders[] = xh_short($file, $srcDir) . ' 里的 ' . $bad . '()';
            }
        }
    }
}
foreach ($offenders as $o) { $fail[] = $o . '（应写成 Path::）'; echo '  ✗ ' . $o . "（应写成 Path::）\n"; }
if ($offenders === []) { $pass++; echo "  ✓ 全仓 " . count($helpers) . " 个工具方法无一经由 trait/self 调用\n"; }

// 用了顶层生成器类的裸短名，就必须解析到 xqkeji\composer\<类>（同命名空间或 import）
// 只认 `new X(` 与 `X::` 两种代码位置：字符串字面量里的 'Admin.php' 之类不参与。
// 本项是 1.2.33 那次实跑炸出来的：ActionCommand 里 new Controller() 少了 import，
// 命名空间解析成 xqkeji\composer\command\Controller → 命令在写完动作类与语言键之后 fatal，
// acl/scope 一步都没落，golden 因为不驱动命令层而全绿。
$topClasses = [];
foreach (glob($srcDir . '/*.php') ?: [] as $f) {
    $text = file_get_contents($f);
    if (preg_match('/^class\s+(\w+)/m', $text, $m)) { $topClasses[] = $m[1]; }
}
$unresolved = [];
foreach (xh_iterate($srcDir) as $file) {
    if (strpos($file, '/example/') !== false) { continue; }
    $text = file_get_contents($file);
    $ns = null;
    if (preg_match('/^namespace\s+([^;]+);/m', $text, $m)) { $ns = trim($m[1]); }
    foreach ($topClasses as $cls) {
        if ($ns === 'xqkeji\\composer') { continue; }
        $used = preg_match('/\bnew\s+' . $cls . '\s*\(/', $text) || preg_match('/\b' . $cls . '::/', $text);
        if (!$used) { continue; }
        if (strpos($text, 'use xqkeji\\composer\\' . $cls . ';') !== false) { continue; }
        $unresolved[] = xh_short($file, $srcDir) . '（namespace ' . ($ns ?? '全局') . '，用了裸 ' . $cls . ' 但未 import）';
    }
}
foreach ($unresolved as $u) { $fail[] = $u; echo '  ✗ ' . $u . "\n"; }
if ($unresolved === []) { $pass++; echo "  ✓ " . count($topClasses) . " 个顶层生成器类的裸短名引用点全部可解析\n"; }

xh_rrmdir($sb);

echo "\n";
if ($fail === []) {
    echo "hooks 通过：{$pass} 项\n";
    exit(0);
}
echo 'hooks 失败：' . count($fail) . " 项（另有 {$pass} 项通过）\n";
foreach ($fail as $f) { echo "  ✗ {$f}\n"; }
exit(1);

// ---------------- 辅助 ----------------
function xh_iterate(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (substr($f->getPathname(), -4) === '.php') { $out[] = str_replace('\\', '/', $f->getPathname()); }
    }
    sort($out);
    return $out;
}

function xh_short(string $file, string $root): string
{
    return str_replace([str_replace('\\', '/', $root) . '/src/', '\\'], ['', '/'], str_replace('\\', '/', $file));
}

function xh_rrmdir(string $dir, ?string $base = null): void
{
    $base = $base ?? realpath($dir);
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') { continue; }
        $p = $dir . '/' . $e;
        if (is_dir($p) && !xh_escapes($p, $base)) { xh_rrmdir($p, $base); }
        else { @unlink($p) || @rmdir($p); }   // 联接/符号链接：只删链接本身（unlink 对 Windows 联接无效，走 rmdir）
    }
    @rmdir($dir);
}

/** 链接指向沙箱外（Windows 联接不算 is_link，故比 realpath）——递归删会连带删掉真实目录 */
function xh_escapes(string $p, ?string $base): bool
{
    if (is_link($p)) { return true; }
    $r = realpath($p);
    return $r !== false && $base !== null && stripos($r, $base . DIRECTORY_SEPARATOR) !== 0;
}

/** 造一条目录链接：POSIX 用 symlink，Windows 用 mklink /J（联接不需要管理员权限，且 PHP 视其为普通目录） */
function xh_mklink(string $target, string $link): bool
{
    if (@symlink($target, $link)) { return true; }
    $win = static function (string $p): string { return str_replace('/', '\\', $p); };
    @exec('cmd /c mklink /J "' . $win($link) . '" "' . $win($target) . '" >nul 2>&1', $out, $rc);
    return $rc === 0 && is_dir($link);
}
