<?php
namespace xqkeji\composer;

class AutoLoad
{
    use PathTrait;
    public static function addLoad(string $packageName,array $autoload)
    {
        $configPath=self::getRootConfigPath();
        $configFile=$configPath.DIRECTORY_SEPARATOR.'loader.php';
        if(is_dir($configPath))
        {
            if(is_file($configFile))
            {
                $data=include($configFile);
            }
            else
            {
                $data=[];
            }
            
            if(isset($autoload['psr-4']))
            {
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-4');
            }
            elseif(isset($autoload['psr-0']))
            {
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-0');
            }
        }
        
    }
    public static function removeLoad(array $autoload)
    {
        $configPath=self::getRootConfigPath();
        $configFile=$configPath.DIRECTORY_SEPARATOR.'loader.php';
        if(is_dir($configPath))
        {
            if(is_file($configFile))
            {
                $data=include($configFile);
                if(isset($autoload['psr-4']))
                {
                    self::processRemove($configFile,$data,$autoload,'psr-4');
                }
                elseif(isset($autoload['psr-0']))
                {
                    self::processRemove($configFile,$data,$autoload,'psr-0');
                }
            }
        }
    }
    public static function updateLoad(string $packageName,array $autoload)
    {
        $configPath=self::getRootConfigPath();
        $configFile=$configPath.DIRECTORY_SEPARATOR.'loader.php';
        if(is_dir($configPath))
        {
            if(is_file($configFile))
            {
                $data=include($configFile);
            }
            else
            {
                $data=[];
            }

            if(isset($autoload['psr-4']))
            {
                self::processRemove($configFile,$data,$autoload,'psr-4');
                $data=include($configFile);
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-4');
            }
            elseif(isset($autoload['psr-0']))
            {
                self::processRemove($configFile,$data,$autoload,'psr-0');
                $data=include($configFile);
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-0');
            }
        }
    }
    /**
     * 校验单条将写入 config/loader.php 的自动加载映射，防止命名空间仿冒与路径穿越导致
     * 的类覆盖（RCE）。拒绝三类：
     *  1) 空/根命名空间——会把项目全部类的解析兜底到本包目录；
     *  2) 非 xqkeji 命名空间的包注册官方 xqkeji\ 命名空间（伪装官方类）；
     *  3) 目录值带 .. 或绝对路径——越出包目录。
     */
    private static function checkEntry(string $packageName,string $ns,string $path) : void
    {
        $vendor=str_contains($packageName,'/')?substr($packageName,0,strpos($packageName,'/')):'';
        $nsNorm=rtrim(str_replace('/','\\',$ns),'\\');
        if($nsNorm==='')
        {
            throw new \Exception("被安全策略拒绝的自动加载定义：包 \"$packageName\" 试图注册空/根命名空间映射到 \"$path\"，会劫持项目全部类的解析。",500);
        }
        $root=str_contains($nsNorm,'\\')?substr($nsNorm,0,strpos($nsNorm,'\\')):$nsNorm;
        if(strcasecmp($root,'xqkeji')===0 && $vendor!=='xqkeji')
        {
            throw new \Exception("被安全策略拒绝的自动加载定义：非官方包 \"$packageName\" 试图注册官方命名空间 \"$ns\"。",500);
        }
        if($path!=='' && (
            $path[0]==='/' || $path[0]==='\\'
            || strpos($path,'..')!==false
            || preg_match('/^[A-Za-z]:/',$path)
        ))
        {
            throw new \Exception("被安全策略拒绝的自动加载路径：包 \"$packageName\" 的目录 \"$path\" 越出包目录（含 .. 或绝对路径）。",500);
        }
    }

    private static function processAdd(string $configFile,array $data,string $packageName,array $autoload,string $type) : void
    {
        $psr=$autoload[$type];//composer包里自动加载的配置数据
        $psrData=$data[$type] ?? [];//项目配置里的自动加载数据

        if(!empty($psr)&&is_array($psr))
        {
            foreach($psr as $key=>$val)
            {
                if(empty($val))
                {
                    continue;
                }
                $paths=is_array($val)?$val:[$val];
                foreach($paths as $one)
                {
                    if(!is_string($one)||$one==='')
                    {
                        continue;
                    }
                    self::checkEntry($packageName,(string)$key,$one);
                    $entry=$packageName.'/'.$one;
                    $existing=isset($psrData[$key])&&is_array($psrData[$key])?$psrData[$key]:[];
                    if(!in_array($entry,$existing,true))
                    {
                        $psrData[$key][]=$entry;
                    }
                }
            }
        }
        $data[$type]=$psrData;
        self::filePutContents($configFile,$data);
    }

    private static function processRemove(string $configFile,array $data,array $autoload,string $type) : void
    {
        $psr=$autoload[$type];//composer包里自动加载的配置数据
        if(isset($data[$type]))
        {
            $psrData=$data[$type];//项目配置里的自动加载数据
        }
        else
        {
            $psrData=[];
        }

        if(!empty($psr)&&is_array($psr))
        {
            foreach($psr as $key=>$val)
            {
                unset($psrData[$key]);
            }
        }
        $data[$type]=$psrData;
        self::filePutContents($configFile,$data);
    }
    
}