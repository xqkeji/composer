<?php
/**
 * golden 回归（无第三方依赖，直接 php tests/golden.php 跑）
 *
 * 在临时沙箱里真跑五个生成器（module/controller/form/table/element/remove），
 * 把产出的每个文件与 tests/expected 下的基线逐字节比对；控制台输出归一化后存进 _console.txt 一起比。
 *
 *   php tests/golden.php            比对，不一致退出码 1
 *   php tests/golden.php --update   重跑并刷新基线（改了生成逻辑后先确认差异符合预期，再刷新）
 *
 * Composer 自身的类用本文件末尾的桩替代：沙箱 composer.json 由 Factory::getComposerFile() 指过去，
 * 宿主真实文件不参与读写。生成路径里不含随机值与时间戳（Container::random 只在交互式 postInstall 用），
 * 故产物可复现；沙箱绝对路径在比对前统一替换成 {SB}。
 */

// ---------------- 用例 ----------------
$root = dirname(__DIR__);
$srcDir = $root . '/src';
$expDir = $root . '/tests/expected';
$update = in_array('--update', array_slice($argv, 1), true);

require $root . '/tests/stubs.php';

$sb = str_replace('\\', '/', sys_get_temp_dir()) . '/xq-golden';
$pkg = str_replace('\\', '/', sys_get_temp_dir()) . '/xq-golden-pkg';
if (is_dir($sb)) { xq_rrmdir($sb); }
if (is_dir($pkg)) { xq_rrmdir($pkg); }
// 包模块单独放一个沙箱：它会在宿主 vendor/ 下建软链，混在主沙箱里会让快照递归进包目录
@mkdir($pkg, 0777, true);
@mkdir($sb . '/runtime/composer', 0777, true);
@mkdir($sb . '/config', 0777, true);
file_put_contents($sb . '/composer.json', json_encode(['name' => 'host/golden', 'require' => new stdClass()], JSON_PRETTY_PRINT) . "\n");
file_put_contents($sb . '/config/composer.php', "<?php\r\nreturn [];");
\Composer\Factory::$composerFile = $sb . '/composer.json';

spl_autoload_register(function ($class) use ($srcDir) {
    if (strpos($class, 'xqkeji\\composer\\') === 0) {
        $f = $srcDir . '/' . str_replace('\\', '/', substr($class, strlen('xqkeji\\composer\\'))) . '.php';
        if (is_file($f)) { require $f; }
    }
});

use Composer\Composer;
use Composer\IO\BufferIO;
use xqkeji\composer\Context;
use xqkeji\composer\Controller;
use xqkeji\composer\Element;
use xqkeji\composer\Form;
use xqkeji\composer\Module;
use xqkeji\composer\Table;

$io = new BufferIO();
$composer = new Composer();
$run = function (string $label, callable $fn) {
    global $io;
    echo "- {$label}\n";
    try {
        $fn($io);
    } catch (\Throwable $e) {
        $io->write('<error>用例抛错：' . get_class($e) . ': ' . $e->getMessage() . '</error>');
    }
};

// 1. 本地模块骨架
$run('xqkeji:module demo', function ($io) use ($composer) {
    (new Module($io, $composer))->createModule('demo');
});

// 2. 控制器：虚拟 + 落地文件 + 显式图标
$run('xqkeji:use demo', function ($io) use ($composer) {
    (new Context($io, $composer))->saveContext('demo');
});
$run('xqkeji:controller user_login -t 用户登录 -f', function ($io) use ($composer) {
    (new Controller($io, $composer))->createController('user_login', 'admin', 'auth', [], true, '用户登录', '');
});
$run('xqkeji:controller index（虚拟）', function ($io) use ($composer) {
    (new Controller($io, $composer))->createController('index', 'admin', 'auth', [], false, null, '');
});
$run('xqkeji:controller course -t 课程 -i bi-person -f', function ($io) use ($composer) {
    (new Controller($io, $composer))->createController('course', 'admin', 'auth', [], true, '课程', 'bi-person');
});

// 3. 表单：普通元素 + select_ 约定 + base 引用
$run('xqkeji:form article -e title,status,select_dept,content', function ($io) use ($composer) {
    (new Form($io, $composer))->createForm('article', ['title', 'status', 'select_dept', 'content']);
});

// 4. 表格：普通表（顺带建表单与控制器）
$run('xqkeji:table article_list -e id,title,status,created_at', function ($io) use ($composer) {
    (new Table($io, $composer))->createTable('article_list', ['id', 'title', 'status', 'created_at']);
});

// 5. 表格：树表
$run('xqkeji:table dept -T -e id,name,parent_id', function ($io) use ($composer) {
    (new Table($io, $composer))->createTable('dept', ['id', 'name', 'parent_id'], null, null, true, true, false, true, false, null, [], '');
});

// 6. 表格：拖拽排序表（覆盖 order 控制器模板复制与占位符替换）
$run('xqkeji:table banner -D -e id,title,ordernum', function ($io) use ($composer) {
    (new Table($io, $composer))->createTable('banner', ['id', 'title', 'ordernum'], null, null, false, true, true, true, false, null, [], '');
});

// 7. 元素：表单模式与表格模式各建一个
$run('xqkeji:element remark（表单模式）', function ($io) use ($composer) {
    $ctx = new Context($io, $composer);
    $ctx->saveContext('demo');
    $ctx->switchMode('form');
    (new Element($io, $composer))->createElement('remark');
});
$run('xqkeji:element stat（表格模式）', function ($io) use ($composer) {
    $ctx = new Context($io, $composer);
    $ctx->switchMode('table');
    (new Element($io, $composer))->createElement('stat');
});

// 8. 再建一个模块并删除，覆盖模块登记与清理
$run('xqkeji:module site2 + xqkeji:remove site2', function ($io) use ($composer) {
    (new Module($io, $composer))->createModule('site2');
    (new Module($io, $composer))->removeModule('site2');
    (new Context($io, $composer))->saveContext('demo');
});

// 9. composer 包模块骨架：复制源是 example 整目录（src/ 多一层），与本地模块走不同分支
$run('xqkeji:module xqkeji/xq-app-demo -p {PKG}', function ($io) use ($composer, $pkg) {
    (new Module($io, $composer))->createModule('xqkeji/xq-app-demo', $pkg, '示例包');
});

// 10. 数据权限目录：入口级 true 与整数键基线已经覆盖新增成员，生成器不该改写 scope.php
$run('scope.php 基线形态不改写', function ($io) use ($composer, $sb) {
    $demo = $sb . '/app/demo';
    file_put_contents($demo . '/config/scope.php', "<?php\r\nreturn ['admin' => true];");
    (new Controller($io, $composer))->mergeControllerActions($demo, 'user_login', ['b_close']);
    file_put_contents($demo . '/config/scope.php', "<?php\r\nreturn ['admin' => [true, 'article' => ['admin' => ['owner', 'all']]]];");
    (new Controller($io, $composer))->mergeControllerActions($demo, 'article', ['delete']);
});

// 11. 数据权限目录：控制器显式列出才补登记动作；锁死/不受管的值与未声明的控制器都不写；guest 入口整体跳过
//     这份基线里 scope.php 的最终内容即本次写入结果（course 多出 export，log 仍是 false，member 空数组不夹空行）
$run('scope.php 与 acl 联动补登记', function ($io) use ($composer, $sb) {
    $demo = $sb . '/app/demo';
    file_put_contents($demo . '/config/scope.php',
        "<?php\r\nreturn ['admin' => ['course' => ['admin'], 'log' => false], 'guest' => ['index' => ['index']], 'member' => []];");
    (new Controller($io, $composer))->mergeControllerActions($demo, 'course', ['export']);
    (new Controller($io, $composer))->mergeControllerActions($demo, 'log', ['index']);
    (new Controller($io, $composer))->mergeControllerActions($demo, 'dept', ['export']);
    (new Controller($io, $composer))->createController('help', 'guest', 'auth', ['index'], false, '帮助', '');
});

// 12. 只给模块名 + -p：推导包名建到父目录，不再静默建进宿主 app/
$run('xqkeji:module demo2 -p {PKG}', function ($io) use ($composer, $pkg) {
    (new Module($io, $composer))->createModule('demo2', $pkg, '推导语义');
});

// 13. 缺 xq-app-/xq-res- 前缀的包名：拒建，父目录里不该出现包目录
$run('xqkeji:module xqkeji/xq-tool-bad -p {PKG}', function ($io) use ($composer, $pkg) {
    (new Module($io, $composer))->createModule('xqkeji/xq-tool-bad', $pkg, '拒建');
});

// ---------------- 快照与比对 ----------------
$actual = xq_snapshot($sb, $root, $io->log, $pkg);
ksort($actual);

if (!is_dir($expDir)) { @mkdir($expDir, 0777, true); }
$expected = [];
foreach (xq_iterate_files($expDir) as $rel => $abs) {
    $expected[$rel] = file_get_contents($abs);
}

$same = 0; $diff = [];
if (count($actual) < 40) {
    // 桩没接好或用例整体抛错时，快照会只剩几个沙箱骨架文件；此时不能算「通过」
    echo '生成产物仅 ' . count($actual) . " 个，疑似用例没有跑起来（看 tests/expected/_console.txt 里有没有抛错）\n";
    xq_rrmdir($sb);
    xq_rrmdir($pkg);
    exit(1);
}
foreach ($actual as $rel => $content) {
    if ($update) {
        $target = $expDir . '/' . $rel;
        @mkdir(dirname($target), 0777, true);
        file_put_contents($target, $content);
    }
    if (array_key_exists($rel, $expected) && $expected[$rel] === $content) { $same++; continue; }
    $diff[] = $rel;
}
foreach (array_keys($expected) as $rel) {
    if (!isset($actual[$rel])) { $diff[] = $rel . '（基线里有、本次没生成）'; }
}

if ($update) {
    // 基线里多出来的旧产物要一并删掉，否则改了生成逻辑后 --update 仍会被「基线里有、本次没生成」卡住
    foreach (array_keys($expected) as $rel) {
        if (isset($actual[$rel])) { continue; }
        @unlink($expDir . '/' . $rel);
        $dir = dirname($expDir . '/' . $rel);
        if (is_dir($dir) && xq_iterate_files($dir) === []) { @rmdir($dir); }
    }
}

xq_rrmdir($sb);
xq_rrmdir($pkg);

echo "\n";
if ($update) {
    echo '基线已刷新：' . count($actual) . " 个文件 → {$expDir}\n";
    exit(0);
}
if ($diff === []) {
    echo "golden 通过：{$same} 个文件与基线逐字节一致\n";
    exit(0);
}
echo 'golden 失败：' . count($diff) . " 个文件有差异（共 " . count($actual) . " 个）\n";
foreach ($diff as $rel) {
    echo "  ✗ {$rel}\n";
    if (isset($actual[$rel], $expected[$rel])) { xq_show_diff($expected[$rel], $actual[$rel]); }
}
echo "\n确认差异符合预期后执行：php tests/golden.php --update\n";
exit(1);

// ---------------- 辅助函数 ----------------
function xq_snapshot(string $sb, string $root, array $log, string $pkg = ''): array
{
    $files = [];
    foreach (xq_iterate_files($sb) as $rel => $abs) {
        // vendor/ 下只有包模块建的软链，落点与形态都跟机器权限有关，不进基线
        if (strpos($rel, 'vendor/') === 0) { continue; }
        $files[$rel] = xq_normalize(@file_get_contents($abs), $sb, $root, $pkg);
    }
    // 包模块沙箱并同一份基线，键加 pkg/ 前缀；路径归一为 {PKG} 以免基线带上机器目录
    foreach (xq_iterate_files($pkg) as $rel => $abs) {
        $files['pkg/' . $rel] = xq_normalize(file_get_contents($abs), $sb, $root, $pkg);
    }
    $lines = array_map(function ($l) use ($sb, $root, $pkg) { return xq_normalize($l, $sb, $root, $pkg); }, $log);
    $files['_console.txt'] = implode("\n", $lines) . "\n";
    return $files;
}

function xq_iterate_files(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) { return $out; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $abs = $f->getPathname();
        // 包模块会在宿主 vendor/ 下留一个指向包目录的软链：链接本身进基线没有意义，读它还会报权限错
        if (is_link($abs) || $f->isDir()) { continue; }
        $rel = str_replace('\\', '/', substr(str_replace('\\', '/', $abs), strlen($dir) + 1));
        $out[$rel] = $abs;
    }
    return $out;
}

function xq_forms(string $path): array
{
    // 同一路径在产出里有四种写法：正斜杠、反斜杠（PHP 在 Windows 上 realpath 后的原样）、
    // 以及它们各自被 addslashes 之后的转义形态（写进单引号 PHP 字面量时）。只替正斜杠那一种，
    // 基线就会落下当台机器的临时目录，换机器跑必然整片变红。
    $fwd = str_replace('\\', '/', $path);
    $nat = str_replace('/', '\\', $path);
    return [$fwd, addslashes($fwd), $nat, addslashes($nat)];
}

function xq_normalize(string $text, string $sb, string $root, string $pkg = ''): string
{
    // 先替换包沙箱：它是 {SB} 目录名的前缀超集（xq-golden-pkg 包含 xq-golden），顺序反了会留下 -pkg 尾巴
    if ($pkg !== '') {
        $text = str_replace(xq_forms($pkg), '{PKG}', $text);
    }
    $text = str_replace(xq_forms($sb), '{SB}', $text);
    $text = str_replace(xq_forms($root), '{ROOT}', $text);
    return $text;
}

function xq_show_diff(string $a, string $b): void
{
    $la = explode("\n", $a);
    $lb = explode("\n", $b);
    $n = min(count($la), count($lb));
    for ($i = 0; $i < $n; $i++) {
        if ($la[$i] !== $lb[$i]) {
            echo '      第 ' . ($i + 1) . " 行起不同\n";
            echo '        - ' . str_replace("\r", '\r', $la[$i]) . "\n";
            echo '        + ' . str_replace("\r", '\r', $lb[$i]) . "\n";
            return;
        }
    }
    echo '      前 ' . $n . " 行相同，长度不同：" . strlen($a) . ' → ' . strlen($b) . "\n";
}

function xq_rrmdir(string $dir): void
{
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') { continue; }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? xq_rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}
