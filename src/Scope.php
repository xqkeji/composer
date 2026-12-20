<?php
namespace xqkeji\composer;

use Composer\IO\IOInterface;

/**
 * 模块 config/scope.php（数据权限目录）的读改写，挂在 acl.php 的写入点上。
 *
 * 目录是三层「入口 ⇒ 控制器 ⇒ 方法」（框架侧 xqkeji\config\Scope::process 编译），动作格与
 * acl.php 的动作列表同形。控制器一旦纳入范围管理，授权面板按方法格出行，目录里缺的那一格
 * 就永远无法单独设档——所以 acl.php 登记新动作时要把动作名一并补进目录。
 *
 * 只在「显式列出」的形态下写盘，其余形态目录自身已经覆盖新增成员，改写文件只是噪音：
 *   入口值 true / false / 范围名     —— 整级已定（全纳入、全不受管、或整级锁死同一档）
 *   入口或控制器数组含整数键 true    —— 本层基线，未列出的成员也算已纳入
 *   控制器值 false                   —— 显式压掉上层兜底，该控制器不受管
 *   控制器值是字符串                 —— 锁死单一范围，不进授权面板
 * guest 入口整体跳过：框架编译 scope.php 时不处理 guest（游客没有归属）。
 */
class Scope
{
    /**
     * 把刚写进 acl.php 的动作补登记到 scope.php，返回是否改了文件。
     *
     * @param array  $actions 与 acl 同一次写入的动作名列表（原样写入，不做大小写转换）
     */
    public static function syncActions(IOInterface $io, string $modulePath, string $entry, string $controller, array $actions): bool
    {
        if ($entry === 'guest' || $actions === []) {
            return false;
        }

        $file = $modulePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'scope.php';
        if (!is_file($file)) {
            return false;
        }

        $config = include $file;
        if (!is_array($config) || !isset($config[$entry]) || !is_array($config[$entry])) {
            return false;
        }
        $entryValue = $config[$entry];
        if (self::hasBaseline($entryValue)) {
            return false;
        }
        if (!isset($entryValue[$controller])) {
            $io->write("<comment>⊘ 数据权限：控制器 '{$controller}' 未在 scope.php 的 '{$entry}' 里声明，本次不登记（需要行级管理就把控制器名加进该入口）</comment>");
            return false;
        }

        $value = $entryValue[$controller];
        if (!is_array($value) || self::hasBaseline($value)) {
            return false;
        }

        $declared = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $declared[] = $key;
            } elseif (is_string($item)) {
                $declared[] = $item;
            }
        }
        $missing = array_values(array_diff($actions, $declared));
        if ($missing === []) {
            return false;
        }

        foreach ($missing as $action) {
            $value[] = $action;
        }
        $entryValue[$controller] = $value;
        $config[$entry] = $entryValue;
        Path::writeFile($file, "<?php\r\nreturn " . Path::exportArray($config) . ";");
        $io->write("<info>✓ 已同步数据权限: $file 为控制器 '{$controller}' 补登记动作 " . implode(', ', $missing) . "</info>");

        return true;
    }

    /**
     * 数组里是否存在整数键 true，即「本层基线」记号。
     */
    private static function hasBaseline(array $value): bool
    {
        foreach ($value as $key => $item) {
            if (is_int($key) && $item === true) {
                return true;
            }
        }

        return false;
    }
}
