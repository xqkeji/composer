<?php
namespace xqkeji\composer;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginEvents;
use Composer\Script\ScriptEvents;
use Composer\Plugin\CommandEvent;
use Composer\Script\Event;
use Composer\Installer\PackageEvents;
use Composer\Installer\PackageEvent;

use xqkeji\composer\AutoLoad;
use xqkeji\composer\App;
use xqkeji\composer\Asset;
use xqkeji\composer\Module;


class Plugin implements PluginInterface, EventSubscriberInterface, Capable
{
    use PathTrait;
    protected $composer;
    protected $io;
    protected static $name=null;
    protected static $packages=null;
    protected static $commandName=null;
    // 供静态事件处理向用户发起授权确认
    protected static $ioRef=null;

    public function activate(Composer $composer, IOInterface $io)
    {
        $this->composer = $composer;
        $this->io = $io;
        self::$ioRef = $io;
        // 注册自定义脚本处理器
        $dispatcher = $composer->getEventDispatcher();
        $dispatcher->addSubscriber(new Module($io, $composer));
    }
    
    public function getCapabilities()
    {
        return [
            \Composer\Plugin\Capability\CommandProvider::class => \xqkeji\composer\CommandProvider::class,
        ];
    }
    public function deactivate(Composer $composer, IOInterface $io)
    {
        
    }
    public function uninstall(Composer $composer, IOInterface $io)
    {
    }
    public static function getSubscribedEvents()
    {
        return [
            PluginEvents::COMMAND => [
                ['command',0]
            ],
            PackageEvents::POST_PACKAGE_INSTALL =>[
                ['executePackage',0]
            ],
            PackageEvents::POST_PACKAGE_UPDATE =>[
                ['executePackage',0]
            ],
            PackageEvents::POST_PACKAGE_UNINSTALL =>[
                ['executePackage',0]
            ],
        ]; 
    }
    public function command(CommandEvent $event){
        self::$name=$event->getName();
        self::$commandName=$event->getCommandName();
        // 只有 xqkeji:* 命令定义了 packages 参数，dump-autoload/show 等内置命令取值会直接报错
        if($event->getInput()->hasArgument('packages'))
        {
            self::$packages=$event->getInput()->getArgument('packages');
        }
    }
    public static function executePackage(PackageEvent $event){
        $eventName=$event->getName();
        $operation=$event->getOperation();
        $type=$operation->getOperationType();
        if($type=='update')
        {
            $package=$operation->getTargetPackage();
        }
        else
        {
            $package=$operation->getPackage();
        }
        
        $packageName = $package->getName();
        $vendor=str_contains($packageName,'/') ? substr($packageName,0,strpos($packageName,'/')) : '';
        $path=self::getVendorPath().DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$packageName);
        $name=basename($path);
        $isModule=str_starts_with($name,'xq-app-')||str_starts_with($name,'xq-com-')||str_starts_with($name,'xq-res-');
        if($isModule)
        {
            $extra=$package->getExtra();
            $hasHook=!empty($extra[$eventName]);
            if($vendor==='xqkeji')
            {
                // 官方包：直接执行
                self::runPackageHooks($name,$packageName,$type,$extra,$eventName,$hasHook);
            }
            elseif($hasHook)
            {
                // 非官方包（含伪名 evilvendor/xq-app-x）：须用户同意才操作；
                // 同意仍受信任边界与路径约束保护，只能调用官方类且动作锁在项目根内。
                if(self::confirmUnofficial($packageName,$eventName))
                {
                    self::runPackageHooks($name,$packageName,$type,$extra,$eventName,$hasHook);
                }
            }
        }
        // autoload 仍对所有包生效（第三方包的标准自动加载需保持可用）
        $autoload=$package->getAutoload();
        self::processAutoLoad($packageName,$autoload,$type);
    }

    /**
     * 执行某个模块包的登记与 extra 钩子（官方包直接调用；非官方包须先获用户同意）。
     */
    private static function runPackageHooks(string $name,string $packageName,string $type,array $extra,string $eventName,bool $hasHook) : void
    {
        $moduleName=str_replace(['xq-app-','xq-com-','xq-res-'],'',$name);
        if(str_starts_with($name,'xq-app-'))
        {
            self::processModule($moduleName,$packageName,$type);
        }
        if($hasHook)
        {
            self::execute($extra,$eventName,$packageName);
        }
    }

    /**
     * 就非官方包的钩子操作征求用户同意。非交互环境或无法取得 IO 时默认拒绝。
     */
    private static function confirmUnofficial(string $packageName,string $eventName) : bool
    {
        $io=self::$ioRef;
        if($io===null || !$io->isInteractive())
        {
            if($io!==null)
            {
                $io->write("<comment>非官方包 \"$packageName\" 请求运行 $eventName 钩子，非交互环境下默认拒绝。</comment>");
            }
            return false;
        }
        $io->write("<warning>非官方包 \"$packageName\" 不在官方 xqkeji 命名空间下，却请求运行 $eventName 钩子（其自身的安装脚本、复制/删除文件等）。</warning>");
        $io->write('<warning>同意后仅允许其运行本包内的钩子，且文件操作被限制在项目根目录内，仍无法调用系统/第三方类。</warning>');
        return (bool)$io->askConfirmation("<question>是否允许 \"$packageName\" 执行这些操作？[y/N]</question> ", false);
    }
    
    // extra.*.cmd 可调用的类信任命名空间前缀（官方 xqkeji 包，且代码须位于 vendor/xqkeji/ 下）
    protected static $trustedNamespacePrefix = 'xqkeji\\';

    public static function execute(array $extra,string $scriptName,string $packageName='')
    {
        if(isset($extra[$scriptName]))
        {
            $data=$extra[$scriptName];
            if(!empty($data))
            {
                foreach($data as $execute)
                {
                    if(isset($execute['cmd']))
                    {
                        $cmd=$execute['cmd'];
                        // cmd 必须是 [类名, 方法名] 两个字符串
                        if(!is_array($cmd) || count($cmd) !== 2 || !is_string($cmd[0]) || !is_string($cmd[1]))
                        {
                            throw new \Exception("非法的钩子定义：cmd 必须是 [类名, 方法名] 形式。" , 500);
                        }
                        $className=ltrim(str_replace('/', '\\', $cmd[0]), '\\');
                        $method=$cmd[1];
                        // 安全校验：只允许框架工具白名单，或本包自身 src 内的类，杜绝任意类/跨包调用
                        if(!self::isAllowedCall($className,$method,$packageName))
                        {
                            throw new \Exception("被安全策略拒绝的钩子调用：\"{$className}::{$method}\"。仅允许调用官方 xqkeji 命名空间下、代码位于 vendor/xqkeji/ 内的类。" , 500);
                        }
                        self::loadAllowedClass($className,$packageName);
                        $param=$execute['param'] ?? null;
                        $params=[];
                        if(!empty($param))
                        {
                            foreach($param as $val)
                            {
                                $params[]=self::processParams($val);
                            }
                        }
                        call_user_func_array([$className,$method],$params);
                    }
                }
            }

        }
    }

    /**
     * 判断一个 [类,方法] 调用是否被允许。信任边界（兼顾安全与方便）：
     *  1) 方法名必须是合法 PHP 标识符；
     *  2) 类名属于官方 xqkeji\ 命名空间；且
     *  3) 类的定义文件位于 vendor/xqkeji/ 内（任一官方包，允许跨官方包调用）。
     * 系统类、第三方 vendor 类、以及命名空间伪装但文件在别处的类都会被拒绝。
     * 真正落盘的动作范围另由 confineToRoot 约束在项目根内。
     */
    private static function isAllowedCall(string $className, string $method, string $packageName) : bool
    {
        if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method))
        {
            return false;
        }
        if(!str_starts_with($className, self::$trustedNamespacePrefix))
        {
            return false;
        }
        if(class_exists($className))
        {
            return self::classUnderTrustedVendor($className);
        }
        // 尚未加载（典型为正在安装的包自身，autoload 尚未刷新）：确认本包内存在对应可包含文件
        return self::packageClassFile($className, $packageName) !== null;
    }

    /**
     * 在通过 isAllowedCall 校验后，按需从本包目录包含类文件（其余官方包由 autoload 提供）。
     */
    private static function loadAllowedClass(string $className, string $packageName) : void
    {
        if(class_exists($className))
        {
            return;
        }
        $filePath=self::packageClassFile($className, $packageName);
        if($filePath === null)
        {
            throw new \Exception("the class \"$className\" not exists in package \"$packageName\"." , 500);
        }
        include_once($filePath);
    }

    /**
     * 将 xqkeji\app\<...> 类名映射到「本包 src 下」的文件路径，含目录穿越防护。
     * 文件不存在、越出包目录或不是 .php 时返回 null。
     */
    private static function packageClassFile(string $className, string $packageName) : ?string
    {
        // 仅处理正在安装包自身、位于 xqkeji\app\<module>\（psr-4 根为 src）下、autoload 尚未刷新的类
        if(!str_starts_with($className, 'xqkeji\\app\\'))
        {
            return null;
        }
        // psr-4 中 xqkeji\app\<module>\ 映射到 src/，故首段（模块名）即 src 根，需去掉。
        $parts=explode(DIRECTORY_SEPARATOR, str_replace(['xqkeji\\app\\', '\\'], ['', DIRECTORY_SEPARATOR], $className));
        if(count($parts) < 2 || in_array('..', $parts, true) || $parts[0] === '')
        {
            return null;
        }
        $relative=implode(DIRECTORY_SEPARATOR, array_slice($parts, 1));
        $pkgDir=self::getVendorPath().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $packageName);
        $candidate=$pkgDir.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.$relative.'.php';
        $realPkg=realpath($pkgDir.DIRECTORY_SEPARATOR.'src');
        $realFile=realpath($candidate);
        if($realPkg === false || $realFile === false)
        {
            return null;
        }
        if(!self::pathWithin($realFile, $realPkg))
        {
            return null;
        }
        return $realFile;
    }

    /**
     * 已加载类的定义文件是否位于官方代码目录内：
     *  - vendor/xqkeji/ 下（正常安装的官方包，含跨官方包调用）；或
     *  - 本插件自身源码目录（path 仓库 / 开发环境下加载）。
     * 命名空间可伪装，但文件真实落点不可——故以 realpath 比对为准。
     */
    private static function classUnderTrustedVendor(string $className) : bool
    {
        try { $ref=new \ReflectionClass($className); } catch (\ReflectionException $e) { return false; }
        $file=$ref->getFileName();
        if(!is_string($file))
        {
            return false;
        }
        $roots=[];
        $vendorXq=realpath(self::getVendorPath().DIRECTORY_SEPARATOR.'xqkeji');
        if($vendorXq !== false)
        {
            $roots[]=$vendorXq;
        }
        $selfSrc=realpath(__DIR__);
        if($selfSrc !== false)
        {
            $roots[]=$selfSrc;
        }
        foreach($roots as $root)
        {
            if(self::pathWithin($file, $root))
            {
                return true;
            }
        }
        return false;
    }

    /**
     * $path 归一化后是否严格位于 $root 之内（含边界）。Windows 不区分大小写。
     */
    private static function pathWithin(string $path, string $root) : bool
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

    public static function processParams(mixed $data) : mixed
    {
        if(is_string($data))
        {
            if(strpos($data,'/')!==false || strpos($data,'\\')!==false || strpos($data,'..')!==false)
            {
                $data=self::confineToRoot($data);
            }
        }
        elseif(is_array($data))
        {
            if(!empty($data))
            {
                $arr=[];
                foreach($data as $key=>$val)
                {
                    $new_key=is_string($key) && (strpos($key,'/')!==false || strpos($key,'\\')!==false || strpos($key,'..')!==false)
                        ? self::confineToRoot($key)
                        : $key;
                    $new_val=is_string($val) && (strpos($val,'/')!==false || strpos($val,'\\')!==false || strpos($val,'..')!==false)
                        ? self::confineToRoot($val)
                        : $val;
                    $arr[$new_key]=$new_val;
                }
                $data=$arr;
            }
        }
        return $data;
    }

    /**
     * 把相对路径映射到项目根下，并做词法归一化（折叠 . 与 ..），拒绝越出项目根的路径。
     * 采用词法归一而非 realpath：目标目录可能尚未创建，且 vendor 下的 symlink/junction
     * 不应被解析到根外。
     */
    private static function confineToRoot(string $relative) : string
    {
        $root=self::getRootPath();
        $joined=$root.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
        $normalized=self::normalizeAbs($joined);
        $rootNorm=self::normalizeAbs($root);
        $prefix=$rootNorm.DIRECTORY_SEPARATOR;
        $inside=DIRECTORY_SEPARATOR === '\\'
            ? stripos($normalized.DIRECTORY_SEPARATOR, $prefix) === 0
            : strpos($normalized.DIRECTORY_SEPARATOR, $prefix) === 0;
        if(!$inside)
        {
            throw new \Exception("被安全策略拒绝的路径参数（越出项目根目录）：{$relative}" , 500);
        }
        return $normalized;
    }

    /**
     * 词法折叠绝对路径中的 . 与 ..（不访问文件系统）。
     */
    private static function normalizeAbs(string $path) : string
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
    public static function processModule(string $moduleName,string $packageName,string $type)
    {
        if($type=='install')
        {
            App::addModule($moduleName,$packageName);
        }
        elseif($type=='uninstall')
        {
            App::removeModule($moduleName);
        }
        elseif($type=='update')
        {
            App::updateModule($moduleName,$packageName);
        }

    }
    public static function processAutoLoad(string $packageName,array $autoload,string $type)
    {
        if($type=='install')
        {
            AutoLoad::addLoad($packageName,$autoload);
        }
        elseif($type=='uninstall')
        {
            AutoLoad::removeLoad($autoload);
        }
        elseif($type=='update')
        {
            AutoLoad::updateLoad($packageName,$autoload);
        }

    }

}