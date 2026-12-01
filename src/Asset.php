<?php
namespace xqkeji\composer;

class Asset
{
    use PathTrait;

    /**
     * Asset 允许处理的静态资源扩展名白名单（小写、不含点）。在目录作用域守卫之外再加一层
     * 内容类型限制：只放行脚本/样式/图片/字体/文本等静态资源，杜绝把 .php/.so/.env 等
     * 文件拷进 web 可达目录。仅约束"拷贝写入"，不约束删除（卸载需把历史文件清干净）。
     */
    protected static $allowedExtensions = [
        'js', 'css', 'map',
        'gif', 'png', 'jpg', 'jpeg',
        'woff', 'woff2', 'ttf', 'otf', 'eot', 'ttc',
        'md', 'txt',
    ];

    /**
     * 取文件扩展名：最后一个点之后的部分，小写。无点、或以点开头的隐藏文件（.env/.gitkeep）
     * 返回空串，交由白名单判为不允许。
     */
    public static function fileExtension(string $path) : string
    {
        $name = basename(str_replace('\\', '/', $path));
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return '';
        }
        return strtolower(substr($name, $dot + 1));
    }

    /**
     * 单个文件的类型守卫：扩展名不在白名单（含无扩展名）即抛错。
     */
    public static function assertAllowedFile(string $path) : void
    {
        $ext = static::fileExtension($path);
        if ($ext === '' || !in_array($ext, static::$allowedExtensions, true)) {
            throw new \RuntimeException("Asset 操作被拒绝：不允许的文件类型 - $path" . ($ext === '' ? '（无扩展名）' : '（.' . $ext . '）'));
        }
    }

    /**
     * Asset 读写范围守卫：路径归一后必须位于项目根内，且落在 www/asset 目录或
     * 任一层 resource 目录之下，防止把 config/.env/runtime 等敏感目录读拷到 web 可访问处
     * 或越权删除。越界/越出根直接抛错。
     */
    public static function assertAssetScope(string $path) : void
    {
        $abs=self::withinRoot($path);
        if($abs === null)
        {
            throw new \RuntimeException("Asset 操作被拒绝：路径越出项目根目录 - $path");
        }
        $root=self::normalizeAbs(self::getRootPath());
        $rel=ltrim(substr($abs, strlen($root)), DIRECTORY_SEPARATOR);
        $segs=array_values(array_filter(explode(DIRECTORY_SEPARATOR, $rel), fn($s)=>$s!==''));
        // www/asset/... （含目录本身）
        if(count($segs) >= 2 && strcasecmp($segs[0], 'www') === 0 && strcasecmp($segs[1], 'asset') === 0)
        {
            return;
        }
        // 任一路径段为 resource（src 端 vendor/.../src/resource/... 与 dst 端 resource/... 都覆盖）
        foreach($segs as $s)
        {
            if(strcasecmp($s, 'resource') === 0)
            {
                return;
            }
        }
        throw new \RuntimeException("Asset 操作被拒绝：仅允许 www/asset 或 resource 目录内的读写 - $path");
    }

    public static function createDir($path, $mode = 0775, $recursive = true)
    {
        if (is_dir($path)) {
            return true;
        }
        $parentDir = dirname($path);
        if ($recursive && !is_dir($parentDir) && $parentDir !== $path) {
            static::createDir($parentDir, $mode, true);
        }
        try {
            if (!mkdir($path, $mode)) {
                return false;
            }
        } catch (\Exception $e) {
            if (!is_dir($path)) {
                throw new \Exception("Failed to create directory \"$path\": " . $e->getMessage(), $e->getCode());
            }
        }
        try {
            return chmod($path, $mode);
        } catch (\Exception $e) {
            throw new \Exception("Failed to change permissions for directory \"$path\": " . $e->getMessage(), $e->getCode());
        }
    }
    public static function copyDirs(array $paths) : void
    {
        if(!empty($paths))
        {
            foreach($paths as $src=>$dst)
            {
                self::copyDir($src,$dst);
            }
        }
    }
    public static function rmDirs(array $paths) : void
    {
        if(!empty($paths))
        {
            foreach($paths as $dst)
            {
                self::rmDir($dst);
            }
        }
    }
    public static function copyDir(string $src,string $dst) : void
    {
        static::assertAssetScope($src);
        static::assertAssetScope($dst);
        $dstExists = is_dir($dst);
        if (!$dstExists) {
            self::createDir($dst);
        }

        $handle = opendir($src);
        if ($handle === false) {
            throw new \InvalidArgumentException("Unable to open directory: $src");
        }
        while (($file = readdir($handle)) !== false) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $from = $src . DIRECTORY_SEPARATOR . $file;
            $to = $dst . DIRECTORY_SEPARATOR . $file;
            if (is_file($from)) {
                static::assertAllowedFile($from);
                copy($from, $to);
                @chmod($to, 0775);

            } else {
                static::copyDir($from, $to);
            }
        }
        closedir($handle);
    }

    /**
     * 递归删除目录。
     *
     * Windows 上不再吞掉文件删除失败：任何一项删不掉都会抛出带路径的异常，
     * 并在删除前给出残留项，避免最后只报含糊的 "Directory not empty"。
     */
    public static function rmDir(string $dir)
    {
        static::assertAssetScope($dir);
        clearstatcache(true, $dir);
        if (!is_dir($dir)) {
            return;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            // 目录自身只读也会导致子文件删不掉。
            @chmod($dir, 0775);
        }

        // 链接/junction 直接删链接本身，绝不递归进入目标目录。
        if (static::isLocalLink($dir)) {
            static::unlink($dir);
            return;
        }

        $handle = @opendir($dir);
        if ($handle === false) {
            $error = error_get_last();
            throw new \RuntimeException("无法打开目录: $dir" . ($error ? ' - ' . $error['message'] : ''));
        }
        while (($file = readdir($handle)) !== false) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            clearstatcache(true, $path);
            if (is_link($path) || static::isLocalLink($path)) {
                static::unlink($path);
            } elseif (is_dir($path)) {
                static::rmDir($path);
            } else {
                static::unlink($path);
            }
        }
        closedir($handle);

        clearstatcache(true, $dir);
        $entries = @scandir($dir);
        if ($entries === false) {
            if (!is_dir($dir)) {
                return;
            }
            $error = error_get_last();
            throw new \RuntimeException("无法读取目录: $dir" . ($error ? ' - ' . $error['message'] : ''));
        }
        $remain = array_values(array_diff($entries, ['.', '..']));
        if (!empty($remain)) {
            throw new \RuntimeException("目录删除失败，仍有残留项: $dir (" . implode(', ', $remain) . ")");
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            @chmod($dir, 0775);
        }
        if (!@rmdir($dir)) {
            $error = error_get_last();
            throw new \RuntimeException("无法删除目录: $dir" . ($error ? ' - ' . $error['message'] : ''));
        }
    }

    /**
     * 删除文件或目录链接。
     *
     * Windows 上先清除只读属性，再重试若干次；最终失败时抛出异常并携带系统错误信息。
     */
    public static function unlink(string $path)
    {
        clearstatcache(true, $path);
        $isDirLink = static::isLocalLink($path) && is_dir($path);

        if (DIRECTORY_SEPARATOR === '\\' && !$isDirLink) {
            // Windows 的 chmod 实际是切换只读属性，0666 可清除只读位。
            // 不要先用 is_file() 判断：权限不足时 is_file() 也会返回 false。
            @chmod($path, 0666);
            // chmod 在某些 ACL/文件系统上不生效，attrib 再兜底清一次只读。
            @exec('attrib -R ' . escapeshellarg(str_replace('/', '\\', $path)) . ' 2>NUL');
            clearstatcache(true, $path);
        }

        $attempts = DIRECTORY_SEPARATOR === '\\' ? 8 : 2;
        $lastError = null;
        for ($i = 0; $i < $attempts; $i++) {
            // 无条件尝试删除。file_exists()/is_link() 在权限不足时都可能返回 false，
            // 不能拿它们当“已经删掉”的依据。
            $ok = $isDirLink ? @rmdir($path) : @unlink($path);
            if ($ok) {
                return true;
            }
            $error = error_get_last();
            $message = $error['message'] ?? '';
            $lastError = $message !== '' ? $message : 'unknown error';

            // 只有明确是“文件不存在”才视为已删除；权限错误不能吞掉。
            if (stripos($message, 'No such file') !== false
                || stripos($message, '系统找不到指定的文件') !== false) {
                if (!@lstat($path)) {
                    return true;
                }
            }
            if ($i + 1 < $attempts) {
                usleep(DIRECTORY_SEPARATOR === '\\' ? 200000 : 100000);
            }
        }
        throw new \RuntimeException("无法删除" . ($isDirLink ? '链接目录' : '文件') . ": $path - $lastError");
    }

    /**
     * 判断路径是否为 symlink 或 Windows junction。
     * junction 的 is_link() 返回 false，需要用 realpath 与自身路径比对来识别。
     */
    private static function isLocalLink(string $path): bool
    {
        if (is_link($path)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        $absolute = $path;
        $isAbsolute = strlen($path) >= 3
            && $path[1] === ':'
            && ($path[2] === '\\' || $path[2] === '/');
        if (!$isAbsolute) {
            $absolute = getcwd() . DIRECTORY_SEPARATOR . $path;
        }
        $normalized = rtrim(str_replace('/', '\\', $absolute), '\\');
        $real = realpath($path);
        return $real !== false && strcasecmp(rtrim($real, '\\'), $normalized) !== 0;
    }
}
