<?php
namespace xqkeji\composer;

class App
{
    use PathTrait;
    /**
     * 校验模块登记项的格式，防止畸形名/包名被写入 config/composer.php 后，
     * 由框架后续当作目录或标识符使用时引发路径穿越或键冲突。
     * 模块名须为字母开头的标识符（可含下划线、连字符），包名须为 vendor/name 形式。
     */
    private static function assertModule(string $name,string $packageName) : void
    {
        if(!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/',$name))
        {
            throw new \Exception("被安全策略拒绝的模块名：\"$name\"（仅允许字母开头的标识符）。",500);
        }
        if(!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$#',$packageName))
        {
            throw new \Exception("被安全策略拒绝的包名：\"$packageName\"（须为 vendor/name 形式）。",500);
        }
    }

    public static function addModule($name,string $packageName) : void
    {
        self::assertModule((string)$name,$packageName);
        $configPath=self::getRootConfigPath();

        $configFile=$configPath.DIRECTORY_SEPARATOR.'composer.php';
        if(is_dir($configPath))
        {
            if(is_file($configFile))
            {
                $config=include($configFile);
            }
            else
            {
                $config=[];
            }
            $config[$name]=$packageName;
            self::filePutContents($configFile,$config);
        }
    }
    public static function updateModule($name,string $packageName) : void
    {
        self::addModule($name,$packageName);
    }
    public static function removeModule($name) : void
    {
        $configPath=self::getRootConfigPath();
        $configFile=$configPath.DIRECTORY_SEPARATOR.'composer.php';
        if(is_file($configFile))
        {
            $config=include($configFile);
            if(isset($config[$name]))
            {
                unset($config[$name]);
                self::filePutContents($configFile,$config);
            }
        }
    }
}