<?php
namespace xqkeji\composer;

use Composer\Factory;

trait PathTrait{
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
        file_put_contents($target,"<?php\r\n return ".self::exportArray($data).';');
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
     * 单引号 PHP 字面量的内容转义（先反斜杠、再单引号）。
     * 用于生成类文件里手写拼接的字符串（元素中文名、按钮文案等）；
     * 数组类配置一律走 exportArray 的 var_export，不需要本函数。
     */
    public static function escapePhpString(string $value) : string
    {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], $value);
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

        return "[\n" . implode("\n", $lines) . "\n" . $spacesClose . ']';
    }
}