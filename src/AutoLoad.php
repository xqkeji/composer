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
    public static function removeLoad(string $packageName,array $autoload)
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
                    self::processRemove($configFile,$data,$autoload,'psr-4',$packageName);
                }
                elseif(isset($autoload['psr-0']))
                {
                    self::processRemove($configFile,$data,$autoload,'psr-0',$packageName);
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
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-4');
                $data=include($configFile);
                self::processPrune($configFile,$data,$autoload,'psr-4',$packageName);
            }
            elseif(isset($autoload['psr-0']))
            {
                self::processAdd($configFile,$data,$packageName,$autoload,'psr-0');
                $data=include($configFile);
                self::processPrune($configFile,$data,$autoload,'psr-0',$packageName);
            }
        }
    }
    /**
     * 校验单条将写入 config/loader.php 的自动加载映射，防止命名空间仿冒与路径穿越导致
     * 的类覆盖（RCE）。拒绝三类：
     *  1) 空/根命名空间——会把项目全部类的解析兜底到本包目录；
     *  2) 非 xqkeji 命名空间的包注册官方 xqkeji\ 命名空间（伪装官方类）；
     *  3) 目录值带 .. 或绝对路径——越出包目录。
     * 官方 xqkeji/* 包到此为止（保持登记自由）。非官方包另加两条：
     *  4) 不得注册宿主本地模块的保留根 app\；
     *  5) 不得往别家 vendor 已占用的命名空间键里追加路径（本包在该键下已有条目的更新/追加除外）。
     * $existing 为该键当前已登记的条目（vendor/package/path 形式）。
     */
    private static function checkEntry(string $packageName,string $ns,string $path,array $existing=[]) : void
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
        if($vendor==='xqkeji')
        {
            return;
        }
        if(strcasecmp($root,'app')===0)
        {
            throw new \Exception("被安全策略拒绝的自动加载定义：非官方包 \"$packageName\" 试图注册宿主本地模块的保留命名空间 \"$ns\"。",500);
        }
        $owners=[];
        $hasOwn=false;
        foreach($existing as $one)
        {
            if(!is_string($one))
            {
                continue;
            }
            $owner=self::entryPackage($one);
            if($owner==='')
            {
                continue;
            }
            if($owner===$packageName)
            {
                $hasOwn=true;
                continue;
            }
            $owners[$owner]=str_contains($owner,'/')?substr($owner,0,strpos($owner,'/')):'';
        }
        // 本包在该键下已有条目（更新/追加路径）不算抢占；全新声明才要求同 vendor
        if(!$hasOwn)
        {
            foreach($owners as $owner=>$ownerVendor)
            {
                if($ownerVendor!==$vendor)
                {
                    throw new \Exception("被安全策略拒绝的自动加载定义：命名空间 \"$ns\" 已由 \"$owner\" 登记，非官方包 \"$packageName\" 不能追加同命名空间路径。",500);
                }
            }
        }
    }

    /**
     * loader.php 条目形如 vendor/package/path/，取回它归属的包名；无法判定时返回空串。
     */
    private static function entryPackage(string $entry) : string
    {
        $parts=explode('/', str_replace('\\', '/', $entry));
        return count($parts) >= 2 ? $parts[0].'/'.$parts[1] : '';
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
                    $existing=isset($psrData[$key])&&is_array($psrData[$key])?$psrData[$key]:[];
                    self::checkEntry($packageName,(string)$key,$one,$existing);
                    $entry=$packageName.'/'.$one;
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

    private static function processRemove(string $configFile,array $data,array $autoload,string $type,string $packageName) : void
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
                $entries=$psrData[$key]??null;
                if(!is_array($entries))
                {
                    // 键不存在或形态异常：无法逐条归属，不动它（避免误删其它包的映射）
                    continue;
                }
                // 只摘掉属于本包的条目，同键下别的包登记的映射原样保留
                $rest=array_values(array_filter(
                    $entries,
                    fn($entry) => !(is_string($entry) && self::entryPackage($entry) === $packageName)
                ));
                if(empty($rest))
                {
                    unset($psrData[$key]);
                }
                else
                {
                    $psrData[$key]=$rest;
                }
            }
        }
        $data[$type]=$psrData;
        self::filePutContents($configFile,$data);
    }

    /**
     * 更新时用：只摘掉本包在本次声明里不再列出的旧路径，本包保留的与其它包的条目原样不动。
     * 顺序必须是先 processAdd 再本方法——共享命名空间键时，本包的旧条目在场，
     * 才不会被 checkEntry 判成跨包抢占。
     */
    private static function processPrune(string $configFile,array $data,array $autoload,string $type,string $packageName) : void
    {
        $psr=$autoload[$type];
        if(!empty($psr) && is_array($psr) && isset($data[$type]) && is_array($data[$type]))
        {
            $psrData=$data[$type];
            foreach($psr as $key=>$val)
            {
                $entries=$psrData[$key]??null;
                if(!is_array($entries))
                {
                    continue;
                }
                $keep=[];
                foreach((is_array($val)?$val:[$val]) as $one)
                {
                    if(is_string($one) && $one!=='')
                    {
                        $keep[$packageName.'/'.$one]=true;
                    }
                }
                $rest=array_values(array_filter(
                    $entries,
                    fn($entry) => !is_string($entry)
                        || self::entryPackage($entry) !== $packageName
                        || isset($keep[$entry])
                ));
                if(empty($rest))
                {
                    unset($psrData[$key]);
                }
                else
                {
                    $psrData[$key]=$rest;
                }
            }
            $data[$type]=$psrData;
            self::filePutContents($configFile,$data);
        }
    }

}