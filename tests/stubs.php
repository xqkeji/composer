<?php
/**
 * golden 回归用的 Composer 桩：插件在真实宿主里由 Composer 注入这些类，
 * 测试只需要「项目根目录 + 控制台 IO + 目录删除」三件事，故用最小实现。
 * 只给 tests/golden.php 与 tests/hooks.php 用，不参与打包（宿主装的是 vendor/xqkeji/composer 里的真 Composer）。
 */

namespace Composer {
    class Factory
    {
        /** @var string 沙箱 composer.json 的绝对路径，由测试设置 */
        public static $composerFile = '';

        public static function getComposerFile()
        {
            return self::$composerFile;
        }
    }

    class Composer
    {
        public function getPackage() { return null; }
        public function getConfig() { return null; }
    }

    class Config
    {
        public function get($key) { return null; }
    }
}

namespace Composer\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents();
    }
}

namespace Composer\Plugin {
    interface PluginInterface
    {
        public function activate(\Composer\Composer $composer, \Composer\IO\IOInterface $io);
        public function deactivate(\Composer\Composer $composer, \Composer\IO\IOInterface $io);
        public function uninstall(\Composer\Composer $composer, \Composer\IO\IOInterface $io);
    }

    interface Capable
    {
        public function getCapabilities();
    }

    class PluginEvents
    {
        const COMMAND = 'command';
    }

    class CommandEvent
    {
    }
}

namespace Composer\Script {
    class ScriptEvents
    {
        const POST_AUTOLOAD_DUMP = 'post-autoload-dump';
    }
}

namespace Composer\Installer {
    class PackageEvents
    {
        const POST_PACKAGE_INSTALL = 'post-package-install';
        const POST_PACKAGE_UPDATE = 'post-package-update';
        const POST_PACKAGE_UNINSTALL = 'post-package-uninstall';
    }

    class PackageEvent
    {
    }
}

namespace Composer\Util {
    class Filesystem
    {        public function removeDirectory($directory, $io = null)
        {
            if (!is_dir($directory)) { return true; }
            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') { continue; }
                $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $entry;
                if (is_link($path)) { @unlink($path); continue; }
                is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
            }
            return @rmdir($directory);
        }
    }
}

namespace Composer\IO {
    interface IOInterface
    {
        public function write($messages, $newline = true, $verbosity = null);
        public function ask($question, $default = null);
        public function askConfirmation($question, $default = true);
        public function isInteractive();
    }

    class BufferIO implements IOInterface
    {
        /** @var array 逐行输出（已去标签） */
        public $log = [];

        /** @var array 预置答案，按询问顺序消费；用尽后回退到询问的默认值 */
        public $answers = [];

        public function write($messages, $newline = true, $verbosity = null)
        {
            foreach ((array) $messages as $message) {
                $this->log[] = strip_tags((string) $message);
            }
        }

        public function ask($question, $default = null)
        {
            $answer = array_shift($this->answers);
            return $answer === null ? $default : $answer;
        }

        public function askConfirmation($question, $default = true)
        {
            $answer = array_shift($this->answers);
            return $answer === null ? $default : $answer;
        }

        public function isInteractive()
        {
            return false;
        }
    }
}
