<?php
namespace xqkeji\composer;

use Composer\Factory;

/**
 * 路径与命名工具的唯一实现。
 *
 * 原实现是 PathTrait，由各业务类 use 后以 self:: 调用。trait 的方法是在类声明时展平进类里的，
 * 于是插件自更新的那一次运行会出错：Composer 只把 extra.class 指向的 Plugin.php 以临时类名
 * Plugin_composer_tmpN eval 出来，`use PathTrait` 展平到的仍是内存里升级前的旧 trait，
 * 新代码里凡是调用本系列新增方法的地方都成了 undefined method
 * （1.2.29 在宿主升级时即炸在 Plugin_composer_tmp0::pathWithin()）。
 * 类是按需 autoload 的，本文件没被加载过时读到的一定是磁盘上的新版，所以工具方法一律写成 Path::xxx()。
 */
class Path
{
    public static function getRootPath() : string
    {
        // 使用 Composer 获取项目根目录
        $composerFile = Factory::getComposerFile();
        return dirname(realpath($composerFile));
    }
    public static function getRootConfigPath() : string
    {
        return self::getRootPath().DIRECTORY_SEPARATOR.'config';
    }
    public static function getDs() : string
    {
        return DIRECTORY_SEPARATOR;
    }
    public static function getRuntimePath() : string
    {
        return self::getRootPath().DIRECTORY_SEPARATOR.'runtime';
    }
    public static function getVendorPath() : string
    {
        return self::getRootPath().DIRECTORY_SEPARATOR.'vendor';
    }
    public static function filePutContents(string $filename,array $data) : void
    {
        // 只允许写项目 config/ 下的数据文件：钩子可以把本方法当作落盘入口，
        // 写入内容虽只能是 var_export 出来的数组，但落点不该由外部决定。
        $target=self::withinRoot($filename);
        $configDir=self::normalizeAbs(self::getRootConfigPath());
        if($target === null || !self::pathWithin($target,$configDir))
        {
            throw new \Exception("被安全策略拒绝的配置文件写入（不在项目 config 目录内）：$filename" , 500);
        }
        self::writeFile($target,"<?php\r\n return ".self::exportArray($data).';');
    }

    /**
     * 词法折叠绝对路径中的 . 与 ..（不访问文件系统，目标可不存在）。
     * 盘符统一大写，分隔符统一为当前平台目录分隔符。
     */
    public static function normalizeAbs(string $path) : string
    {
        $path=str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $volume='';
        if(strlen($path) >= 2 && $path[1] === ':')
        {
            $volume=strtoupper(substr($path, 0, 2));
            $rest=substr($path, 2);
        }
        elseif($path !== '' && $path[0] === DIRECTORY_SEPARATOR)
        {
            $rest=$path;
        }
        else
        {
            $rest=DIRECTORY_SEPARATOR.$path;
        }
        $segs=[];
        foreach(explode(DIRECTORY_SEPARATOR, $rest) as $seg)
        {
            if($seg === '' || $seg === '.')
            {
                continue;
            }
            if($seg === '..')
            {
                if(!empty($segs))
                {
                    array_pop($segs);
                }
                continue;
            }
            $segs[]=$seg;
        }
        return $volume.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, $segs);
    }

    /**
     * $path 归一化后是否严格位于 $root 之内（含边界）。Windows 不区分大小写。
     */
    public static function pathWithin(string $path, string $root) : bool
    {
        $path=rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $root=rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR);
        if($path === '' || $root === '')
        {
            return false;
        }
        $prefix=$root.DIRECTORY_SEPARATOR;
        return DIRECTORY_SEPARATOR === '\\'
            ? stripos($path.DIRECTORY_SEPARATOR, $prefix) === 0
            : strpos($path.DIRECTORY_SEPARATOR, $prefix) === 0;
    }

    /**
     * 标识符形态：会以目录名、类名或配置键使用的名字，只允许字母开头，
     * 后接字母、数字、下划线与连字符。杜绝 .. / \ ; ' 之类的片段流入路径与生成的代码。
     */
    public static function isIdentifier(string $name) : bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name) === 1;
    }

    /**
     * composer 包名形态：vendor/name，两段均为字母数字开头的 [A-Za-z0-9._-] 序列。
     */
    public static function isPackageName(string $name) : bool
    {
        return preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$#', $name) === 1;
    }

    /**
     * 模块名 → 官方包名：包短名必须带 xq-app-（后台模块）前缀，插件按这个前缀判定模块
     * （见 Plugin 的 str_starts_with($name,'xq-app-')），vendor 全家族只有 xqkeji 一个取值。
     * 与 Context::normalizeModuleName（包名 → 模块名）是反向配对。
     */
    public static function packageName(string $moduleName) : string
    {
        return 'xqkeji/xq-app-' . $moduleName;
    }

    /**
     * 可作为 PHP 命名空间段的模块名形态：小写字母开头，仅小写字母、数字与下划线。
     * 比 isIdentifier 严（不许连字符、不许大写）：登记侧宽松是为了不破坏既有安装的模块映射，
     * 但生成类文件的 namespace 段一旦带连字符就是非法 PHP（`namespace xqkeji\app\edu-old\form;`）。
     */
    public static function isModuleName(string $name) : bool
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $name) === 1;
    }

    /**
     * 模块名即将拼进生成代码的 namespace 时使用：形态不合就抛出，别写出无法解析的文件。
     */
    public static function moduleNamespace(string $moduleName) : string
    {
        if(!self::isModuleName($moduleName))
        {
            throw new \Exception("模块名 \"{$moduleName}\" 无法用作命名空间段（须以小写字母开头，仅含小写字母、数字和下划线）。请在 config/composer.php 里修正该模块登记，或改用合规的模块名。", 500);
        }
        return $moduleName;
    }

    /**
     * 单引号 PHP 字面量的内容转义（先反斜杠、再单引号）。
     * 用于生成类文件里手写拼接的字符串（元素中文名、按钮文案等）；
     * 数组类配置一律走 exportArray 的 var_export，不需要本函数。
     */
    public static function escapePhpString(string $value) : string
    {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], $value);
    }

    /**
     * 下划线/小写名转大驼峰：类名、元素引用与生成类的类名统一由此得出。
     * 原先在 9 个类里各存了一份逐字节等价的副本，改名规则要翻九处，故收在此处。
     */
    public static function toCamelCase(string $string) : string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }

    /**
     * 大驼峰转小写下划线：配置文件里的名字与命名空间/目录片段用的形态。
     * 连续大写按 XMLParser -> xml_parser 处理。
     */
    public static function toSnakeCase(string $string) : string
    {
        $result = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $string);
        $result = preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $result);
        return strtolower($result);
    }

    /**
     * 统一的落盘入口：写失败（文件只读、被其它程序占用、目录不存在、磁盘满）直接抛出。
     * 各处生成命令原先不判 file_put_contents 的返回值，写失败仍照常打印「✓ 已生成」。
     * 已有自办错误处理的调用点（判 === false 的那些）不必改用本函数。
     */
    public static function writeFile(string $path, string $content) : void
    {
        if(@file_put_contents($path, $content) === false)
        {
            throw new \Exception("写入失败：{$path}（文件只读、被其它程序占用或目录不存在）。", 500);
        }
    }

    /**
     * 把路径（相对则拼到项目根）词法归一；越出项目根返回 null，否则返回归一后的绝对路径。
     */
    public static function withinRoot(string $path) : ?string
    {
        $root=self::getRootPath();
        $isAbsolute=(strlen($path) >= 2 && $path[1] === ':')
            || ($path !== '' && ($path[0] === '/' || $path[0] === '\\'));
        $joined=$isAbsolute ? $path : $root.DIRECTORY_SEPARATOR.$path;
        $nRoot=self::normalizeAbs($root);
        $nAbs=self::normalizeAbs($joined);
        return self::pathWithin($nAbs, $nRoot) ? $nAbs : null;
    }

    /**
     * 将数组导出为短数组语法格式
     */
    public static function exportArray(array $data, int $indent = 1): string
    {
        $isAssoc = array_keys($data) !== range(0, count($data) - 1);
        $spaces = str_repeat('    ', $indent);
        $spacesClose = str_repeat('    ', $indent - 1);
        $lines = [];

        foreach ($data as $key => $value) {
            $exportedValue = is_array($value) ? self::exportArray($value, $indent + 1) : var_export($value, true);
            if ($isAssoc) {
                $lines[] = $spaces . var_export($key, true) . ' => ' . $exportedValue . ',';
            } else {
                $lines[] = $spaces . $exportedValue . ',';
            }
        }

        // 空数组不夹空行，与 Controller::exportArray 逐字节同款，生成的配置文件风格才一致
        if ($lines === []) {
            return "[\n" . $spacesClose . ']';
        }

        return "[\n" . implode("\n", $lines) . "\n" . $spacesClose . ']';
    }
}
