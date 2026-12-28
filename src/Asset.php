<?php
namespace xqkeji\composer;

class Asset
{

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
     * 归一并校验路径落在项目根内，返回相对根的路径段。越出根直接抛错。
     */
    private static function segmentsInRoot(string $path) : array
    {
        $abs=Path::withinRoot($path);
        if($abs === null)
        {
            throw new \RuntimeException("Asset 操作被拒绝：路径越出项目根目录 - $path");
        }
        $root=Path::normalizeAbs(Path::getRootPath());
        $rel=ltrim(substr($abs, strlen($root)), DIRECTORY_SEPARATOR);
        return array_values(array_filter(explode(DIRECTORY_SEPARATOR, $rel), fn($s)=>$s!==''));
    }

    /**
     * 是否为静态资源目录：www/asset/... 或任一层 resource/...
     */
    private static function isWebAssetPath(array $segs) : bool
    {
        if(count($segs) >= 2 && strcasecmp($segs[0], 'www') === 0 && strcasecmp($segs[1], 'asset') === 0)
        {
            return true;
        }
        foreach($segs as $s)
        {
            if(strcasecmp($s, 'resource') === 0)
            {
                return true;
            }
        }
        return false;
    }

    /**
     * 写侧/删侧作用域：目标必须落在 www/asset 或 resource 目录内，防止把
     * config/.env/runtime 等敏感目录读拷到 web 可访问处，或越权删除。
     */
    public static function assertAssetScope(string $path) : void
    {
        if(!self::isWebAssetPath(self::segmentsInRoot($path)))
        {
            throw new \RuntimeException("Asset 操作被拒绝：仅允许 www/asset 或 resource 目录内的读写 - $path");
        }
    }

    /**
     * 读侧作用域：静态资源目录之外，额外放行包源码目录 vendor/{vendor}/{package}/src/...
     * 官方资源包钩子的实际形态是 {"vendor/xqkeji/xq-res-jquery/src/":"resource/jquery/"}，
     * 源端没有 resource 段，故只读一侧必须允许包内 src；写入一侧仍锁在静态资源目录。
     */
    public static function assertSourceScope(string $path) : void
    {
        $segs=self::segmentsInRoot($path);
        if(self::isWebAssetPath($segs))
        {
            return;
        }
        if(count($segs) >= 4 && strcasecmp($segs[0], 'vendor') === 0 && strcasecmp($segs[3], 'src') === 0)
        {
            return;
        }
        throw new \RuntimeException("Asset 读取被拒绝：仅允许 www/asset、resource 目录或包源码目录 vendor/*/*/src/ 内的读取 - $path");
    }

    /**
     * 删除作用域：写侧规则之外，还要求至少落在锚点目录下一层，
     * 不许把 www/asset 或某个 resource 目录整体清空（卸载只应删自己的子目录）。
     */
    public static function assertDeleteScope(string $path) : void
    {
        $segs=self::segmentsInRoot($path);
        if(!self::isWebAssetPath($segs))
        {
            throw new \RuntimeException("Asset 删除被拒绝：仅允许 www/asset 或 resource 目录内的删除 - $path");
        }
        $isAssetAnchor=count($segs) === 2 && strcasecmp($segs[0], 'www') === 0 && strcasecmp($segs[1], 'asset') === 0;
        if($isAssetAnchor || strcasecmp((string)end($segs), 'resource') === 0)
        {
            throw new \RuntimeException("Asset 删除被拒绝：不能整体清空 www/asset 或 resource 目录本身，请指定其子目录 - $path");
        }
    }

    public static function createDir($path, $mode = 0775, $recursive = true)
    {
        static::assertAssetScope((string)$path);
        return static::makeDir((string)$path, $mode, $recursive);
    }

    /**
     * 建目录的实际执行体。父级补建不再重复作用域校验：`www/asset` 的父级 `www`
     * 本身不在资源目录内，但补建它是必要的，且守卫已在最外层入口判过落点。
     */
    private static function makeDir(string $path, $mode = 0775, bool $recursive = true) : bool
    {
        if (is_dir($path)) {
            return true;
        }
        $parentDir = dirname($path);
        if ($recursive && !is_dir($parentDir) && $parentDir !== $path) {
            static::makeDir($parentDir, $mode, true);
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

    /**
     * 清掉框架写在 runtime/app/cache 下的配置缓存文件（config 与 lang 各语言目录里的 .php）。
     *
     * 只删文件、不删目录、不递归遍历：框架写缓存的形状就这两种（AbstractConfigCache::getFilename
     * 与 LangConfig 的重写），而它见到文件不存在会自己 buildCacheFile 并 mkdir 补回目录，
     * 常驻 worker 也按 mtime 各自失效一次，所以删文件就够。runtime 下的 session（登录态）、
     * rr-uploads（上传件）、日志与 runtime/tree 一律不碰。
     *
     * 候选逐个过 realpath：缓存目录被人换成 junction 时 glob 照样匹配得到，不核对就会删到根外。
     * 删不动就抛错（只读、被占用），让调用方提示用户补点后台「更新缓存文件」，
     * 不许报「已清理」而缓存其实还在。
     *
     * @return int 删掉的文件数；没有缓存时为 0（幂等）
     */
    public static function clearConfigCache() : int
    {
        $cacheDir=Path::withinRoot(Path::getRuntimePath().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'cache');
        if($cacheDir === null)
        {
            return 0;
        }
        $files=array_merge(
            glob($cacheDir.DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'*.php') ?: [],
            glob($cacheDir.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'*.php') ?: []
        );
        $removed=0;
        foreach($files as $file)
        {
            $real=realpath($file);
            if($real === false || Path::withinRoot($real) === null || !is_file($real))
            {
                continue;
            }
            // Windows 上只读位会让 unlink 直接失败，先清一次再试。
            @chmod($real, 0666);
            if(@unlink($real))
            {
                $removed++;
                continue;
            }
            $error=error_get_last();
            throw new \RuntimeException("无法删除框架缓存文件: {$real}" . (($error['message'] ?? '') !== '' ? ' - '.$error['message'] : ''));
        }
        return $removed;
    }

    public static function copyDir(string $src,string $dst) : void
    {
        static::assertSourceScope($src);
        static::assertAssetScope($dst);
        $srcAnchor=realpath($src);
        if ($srcAnchor === false) {
            throw new \InvalidArgumentException("Unable to open directory: $src");
        }
        if (!is_dir($dst)) {
            self::createDir($dst);
        }
        $dstAnchor=realpath($dst);
        if ($dstAnchor === false) {
            throw new \RuntimeException("Asset 拷贝失败：无法解析目标目录 - $dst");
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
            // 词法作用域之外再核对真实落点：包里可能带符号链接（--prefer-source、path 仓库
            // 的本地目录、旧版 Composer 解压），锚点取 realpath($src)/realpath($dst)，
            // 因此 vendor 下的 junction 不会被误判，只有指向包外的链接会被拦下。
            $fromReal = realpath($from);
            if ($fromReal === false || !Path::pathWithin($fromReal, $srcAnchor)) {
                throw new \RuntimeException("Asset 拷贝被拒绝：$from 指向源目录之外（符号链接）");
            }
            $toReal = realpath($to);
            if ($toReal !== false && !Path::pathWithin($toReal, $dstAnchor)) {
                throw new \RuntimeException("Asset 拷贝被拒绝：$to 已存在且指向目标目录之外（符号链接）");
            }
            if (is_link($from)) {
                throw new \RuntimeException("Asset 拷贝被拒绝：不拷贝符号链接 - $from");
            }
            if (!is_file($from) && self::samePath($fromReal, $srcAnchor)) {
                throw new \RuntimeException("Asset 拷贝被拒绝：目录链接指回自身，会造成无限递归 - $from");
            }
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
     * 两个绝对路径是否指向同一位置（Windows 不区分大小写、忽略尾部分隔符）。
     */
    private static function samePath(string $a, string $b) : bool
    {
        $trim=function(string $p) : string { return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $p), DIRECTORY_SEPARATOR); };
        $a=$trim($a);
        $b=$trim($b);
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    /**
     * 递归删除目录。
     *
     * Windows 上不再吞掉文件删除失败：任何一项删不掉都会抛出带路径的异常，
     * 并在删除前给出残留项，避免最后只报含糊的 "Directory not empty"。
     */
    public static function rmDir(string $dir)
    {
        static::assertDeleteScope($dir);
        static::removeDir($dir);
    }

    /**
     * 递归删除的实际执行体：作用域只在入口判一次，子目录里再出现名为 resource
     * 的合法子目录不会被"不许清空 resource 本体"的规则误伤。
     */
    private static function removeDir(string $dir) : void
    {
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
                static::removeDir($path);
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
        static::assertAssetScope($path);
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

    /**
     * 抬一次后台静态资源版本戳（config 集合的 xq_static_version），让页面里的 ?v= 跟着变。
     *
     * 必须跟着资产拷贝走：站点 nginx 对 www/asset 下发的是 max-age=315360000，文件换了而 URL
     * 没换，取过旧文件的浏览器永远不会重新取——rmDirs/copyDirs 只把新文件放到位，页面真用上
     * 它还差这一步。
     *
     * 写入走框架自己的 Config::set（后台「更新缓存文件」按钮 mvc/action/update/Cache.zep:15-16
     * 是同一条路），它的 afterWrite 会重建 runtime 下的 admin_config.php 缓存。抬戳这一侧既不直连
     * Mongo、也不动缓存文件：集合名与缓存重建规则归框架，抄一份就要跟着框架改。让缓存失效是另一件事，
     * 走 clearConfigCache（删文件，重建规则仍由框架执行），不在这里另起一套。
     *
     * 返回 null 表示已抬（或本进程此前已抬过），返回字符串表示跳过原因，交由调用方提示。
     */
    public static function bumpStaticVersion() : ?string
    {
        static $bumped = false;

        if ($bumped) {
            return null;
        }
        if (!class_exists('xqkeji\\App')) {
            return '运行 composer 的 PHP 未装载 xqkeji 扩展，静态资源版本戳未更新，请到后台点一次「更新缓存文件」';
        }
        $root = Path::getRootPath();
        if (!is_file($root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'container.php')) {
            return '项目根没有 config/container.php，不是已装配的 xq 站点，静态资源版本戳未更新';
        }
        // 先立标记再干活：引导或写库抛异常时，同进程里下一个包不再重跑同一处失败
        $bumped = true;
        \xqkeji\App::bootstrap($root);
        \xqkeji\mvc\model\Config::set('xq_static_version', time());
        return null;
    }
}
