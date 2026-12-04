<?php
namespace xqkeji\composer\command;

use Composer\Command\BaseCommand;
use Composer\Util\Filesystem;
use Composer\Util\ProcessExecutor;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use xqkeji\composer\ConfirmTrait;

class PathCommand extends BaseCommand
{
    use NormalizesShortOptions;
    use ConfirmTrait;

    protected function configure()
    {
        $this->setName('xqkeji:path')
            ->setAliases(['xq:path'])
            ->setDescription('将 composer 包注册为本地路径包（path 仓库 + symlink）')
            ->addArgument('package', InputArgument::REQUIRED, '包名（如 xqkeji/composer）')
            ->addArgument('path', InputArgument::REQUIRED, '本地路径（包根目录，需包含 composer.json）')
            ->addOption('copy', null, InputOption::VALUE_NONE, '装副本而非链接（写 path 仓库的 options.symlink=false，由 Composer 执行）')
            ->addOption('no-update', null, InputOption::VALUE_NONE, '只改 composer.json，不自动跑 update/require')
            ->addOption('require', null, InputOption::VALUE_NONE, '强制走 composer require（默认自动判定：包未安装→require，已安装→update）')
            ->addOption('local-alias', null, InputOption::VALUE_NONE, '版本别名写进【本地包】的 extra.branch-alias（会改动本地包 composer.json）；默认只写宿主的内联别名')
            ->addOption('no-alias', null, InputOption::VALUE_NONE, '完全不做版本别名：宿主 require 写 *，也不动本地包')
            ->setHelp(<<<'EOF'
将 composer 包注册为本地路径包（path 仓库），改本地源码即时生效

<info>用法示例（xqkeji:* 与 xq:* 等价）：</info>

  <comment># 默认建链接并自动安装/更新（相对路径与绝对路径均可）</comment>
  composer xqkeji:path xqkeji/composer F:/docker/code/php/composer
  composer xqkeji:path xqkeji/xq-app-content ../xq-app-content

  <comment># 装副本（改完源码要重跑本命令同步）/ 只改 composer.json / 强制走 require</comment>
  composer xqkeji:path xqkeji/composer ../composer --copy
  composer xqkeji:path xqkeji/composer ../composer --no-update
  composer xqkeji:path xqkeji/composer ../composer --require

  <comment># 版本别名的落点：默认写宿主 require 的内联别名；--local-alias 改写入本地包；--no-alias 完全不写</comment>
  composer xqkeji:path xqkeji/composer ../composer --local-alias
  composer xqkeji:path xqkeji/composer ../composer --no-alias

<info>要点：</info>

  - 写两处宿主配置：repositories 的 path 条目（本次排在最前，沿用宿主原有的数组/对象形式）
    与 require 约束；并兜底 minimum-stability: dev + prefer-stable: true，
    本地包 type 为 composer-plugin 时自动放行 allow-plugins
  - 建链还是复制完全交给 Composer（只写仓库项的 options.symlink）：
    Windows 建 junction，普通权限即可，不需要开发者模式或管理员
  - 看安装日志判断结果：Junctioning/Symlinking from = 链接建成；
    Mirroring from = 走了复制（查 options.symlink 或环境变量 COMPOSER_MIRROR_PATH_REPOS）；
    Extracting archive = 输给别的源
  - 本地包没有 version 字段时报的是 dev-<分支>，会被其它包的 ^x 稳定约束卡住；
    默认把别名写进【宿主】require 的 "dev-<分支> as <系列>.x-dev"，本地包文件零改动
  - 装完校验 vendor/{包} 是否真指向本地目录，没指向就自动跑换来源阶梯
    （update → reinstall →（包没装才）require → 删 vendor 目录 + install → 空提交换 reference），
    每步复查、链上就返回；不用 composer remove
  - 阶梯每步为什么必要、系列号与分支名的取值顺序见仓库 AGENTS.md

EOF
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $package = trim((string) $input->getArgument('package'));
        $rawPath = trim((string) $input->getArgument('path'));
        $useCopy = (bool) $input->getOption('copy');
        $noUpdate = (bool) $input->getOption('no-update');
        $forceRequire = (bool) $input->getOption('require');
        $noAlias = (bool) $input->getOption('no-alias');
        $localAlias = (bool) $input->getOption('local-alias');

        if ($noAlias && $localAlias) {
            $output->writeln('<error>--no-alias 与 --local-alias 互斥：前者不做任何版本别名，后者把别名写进本地包</error>');
            return 1;
        }

        // 校验包名
        if (!preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/', $package)) {
            $output->writeln('<error>包名格式无效，应为 vendor/name（全小写，如 xqkeji/composer）</error>');
            return 1;
        }

        // 规范化本地路径
        $localPath = str_replace('\\', '/', $rawPath);
        $localPath = rtrim($localPath, '/');
        $absPath = $this->resolvePath($localPath);
        if ($absPath === null || !is_dir($absPath)) {
            $output->writeln("<error>本地路径不存在：{$localPath}</error>");
            return 1;
        }
        $pkgComposer = $absPath . '/composer.json';
        if (!is_file($pkgComposer)) {
            $output->writeln("<error>本地路径下未找到 composer.json：{$absPath}</error>");
            $output->writeln('<info>请在包根目录（包含 composer.json 的目录）下指定路径</info>');
            return 1;
        }

        // 读本地包信息（判断是否为 composer-plugin）
        $pkgInfo = json_decode((string) file_get_contents($pkgComposer), true) ?: [];
        $isPlugin = isset($pkgInfo['type']) && $pkgInfo['type'] === 'composer-plugin';

        // 校验传入包名与本地包 composer.json 声明的 name 是否一致：path 仓库与 require 都以 $package 为键，
        // 拼错（如少打一个 k）会注册一个解析不到、装不上的死引用，故在写入任何宿主配置前先拦下。
        $declaredName = isset($pkgInfo['name']) && is_string($pkgInfo['name']) ? trim($pkgInfo['name']) : '';
        if ($declaredName !== '' && strcasecmp($declaredName, $package) !== 0) {
            $output->writeln("<error>包名不匹配：你输入的是 \"{$package}\"，但 {$absPath}/composer.json 声明为 \"{$declaredName}\"。</error>");
            if (levenshtein(strtolower($declaredName), strtolower($package)) === 1) {
                $output->writeln('<comment>两者仅差一个字符，疑似拼写笔误。</comment>');
            }
            $output->writeln("<info>请改用：composer xqkeji:path \"{$declaredName}\" {$rawPath}</info>");
            return 1;
        }

        // 版本别名策略：默认只在宿主 require 写内联别名（不动本地包）；--local-alias 改写进本地包；--no-alias 不做
        $requireConstraint = '*';
        if ($localAlias) {
            $this->ensureBranchAlias($package, $absPath, $pkgComposer, $pkgInfo, $output);
        } elseif (!$noAlias) {
            $requireConstraint = $this->inlineAliasConstraint($package, $absPath, $pkgInfo, $output);
        }

        // 定位当前项目 composer.json
        $projectFile = $this->getProjectComposerJson();
        if (!is_file($projectFile)) {
            $output->writeln("<error>当前目录未找到 composer.json：{$projectFile}</error>");
            return 1;
        }
        $project = json_decode((string) file_get_contents($projectFile), true) ?: [];
        if (!is_array($project)) {
            $output->writeln('<error>composer.json 解析失败</error>');
            return 1;
        }

        // 1) repositories：追加/覆盖 path 仓库，并保持宿主原有的容器形式（顺序数组 / 键值对象）
        $project['repositories'] = $this->registerPathRepository($project, $package, $absPath, !$useCopy, $output);

        // 2) require：追加/覆盖该包约束（默认是宿主侧内联别名，见 inlineAliasConstraint）
        if (!isset($project['require']) || !is_array($project['require'])) {
            $project['require'] = [];
        }
        $oldRequire = $project['require'][$package] ?? null;
        if ($oldRequire !== null && $oldRequire !== $requireConstraint) {
            $output->writeln("<comment>require.{$package} 由 \"{$oldRequire}\" 改为 \"{$requireConstraint}\"</comment>");
        }
        $project['require'][$package] = $requireConstraint;

        // 3) 兜底 minimum-stability: dev + prefer-stable: true（dev 分支可解析）
        //    这两个键决定整棵依赖树的取值偏好，属于宿主全局策略，改动必须逐条说明并给出还原命令。
        $oldStability = $project['minimum-stability'] ?? null;
        $project['minimum-stability'] = 'dev';
        if ($oldStability !== null && $oldStability !== 'dev') {
            $output->writeln("<comment>minimum-stability 由 \"{$oldStability}\" 改为 \"dev\"（本地包报的是 dev-* 版本，不改这一项解析不到）</comment>");
            $output->writeln('<comment>包装好后若要还原原策略：composer config minimum-stability ' . $oldStability . '</comment>');
        }
        $oldPrefer = $project['prefer-stable'] ?? null;
        $project['prefer-stable'] = true;
        if ($oldPrefer === false) {
            $output->writeln('<comment>prefer-stable 由 false 改为 true：stability 为 dev 时若不优先稳定版，全树会跟着装 dev 分支</comment>');
        }

        // 4) 若本地包是 composer-plugin，在 allow-plugins 中放行
        if ($isPlugin) {
            if (!isset($project['config']) || !is_array($project['config'])) {
                $project['config'] = [];
            }
            if (!isset($project['config']['allow-plugins']) || !is_array($project['config']['allow-plugins'])) {
                $project['config']['allow-plugins'] = [];
            }
            if (!isset($project['config']['allow-plugins'][$package])) {
                $project['config']['allow-plugins'][$package] = true;
                $output->writeln("<comment>已在 allow-plugins 中放行插件包 {$package}</comment>");
            }
        }

        // 写回 composer.json
        $written = file_put_contents(
            $projectFile,
            json_encode($project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
        if ($written === false) {
            $output->writeln("<error>写入 composer.json 失败：{$projectFile}</error>");
            return 1;
        }

        $repoLabel = self::isListArray($project['repositories']) ? 'repositories[]' : "repositories.{$package}";

        $output->writeln("<info>已将 {$package} 注册为本地路径包：</info>");
        $output->writeln('  ' . $repoLabel . ' = path, url=' . $absPath . ', options.symlink=' . ($useCopy ? 'false' : 'true'));
        $output->writeln("  require.{$package} = {$requireConstraint}");
        $output->writeln("  minimum-stability = dev, prefer-stable = true");

        // 5) 自动安装：包未安装 → composer require（完整安装事件流，含模块包 post-package-install 钩子/插件激活）；
        //    包已存在 → composer update（转为本地路径包）。--require 可强制走 require 流程。
        $installed = $this->isPackageInstalled($package);
        $useRequire = $forceRequire || !$installed;
        $verb = $useRequire ? 'require' : 'update';

        if ($noUpdate) {
            $output->writeln('');
            $manual = $useRequire ? "require \"{$package}:{$requireConstraint}\"" : "update {$package}";
            $output->writeln("<comment>已跳过自动执行，请手动运行：composer {$manual}</comment>");
            if (!$useCopy && $installed) {
                $output->writeln("<comment>若跑完 vendor 仍不是本地链接，依次再试：composer update {$package} → composer reinstall {$package}</comment>");
            }
            return 0;
        }

        $output->writeln('');
        if ($useRequire) {
            $output->writeln("<info>该包尚未安装，运行 composer require {$package}（触发与 composer require 相同的安装事件）...</info>");
        } else {
            $output->writeln("<info>包已安装，运行 composer update {$package} 将其转为本地路径包 ...</info>");
        }

        // require 需显式带上刚写入的约束（可能是内联别名），避免被改写成解析出的具体版本；update 只接包名
        $installerInput = $useRequire
            ? ['command' => 'require', 'packages' => ["{$package}:{$requireConstraint}"], '--no-interaction' => true]
            : ['command' => 'update', 'packages' => [$package], '--no-interaction' => true];
        $code = $this->runApplicationCommand($installerInput, $output);

        if ($code !== 0) {
            $output->writeln("<error>composer {$verb} 退出码 {$code}，请检查上方输出</error>");
            return $code;
        }

        // 6) 校验 vendor 是否真的指向本地目录。composer 的安装来源取 vendor/composer/installed.json 记的那一条，
        //    版本与 reference 都没变时 update/require 都会判定“无需改动”，vendor 里仍是原来那个普通目录。
        if (!$useCopy) {
            $relinkCode = $this->relinkIfNeeded($package, $absPath, $requireConstraint, $input, $output);
            if ($relinkCode !== 0) {
                return $relinkCode;
            }
        }

        $output->writeln("<info>完成：{$package} 已" . ($useRequire ? '安装' : '更新') . "为本地路径包（" . ($useCopy ? '复制' : '符号链接') . "）</info>");
        return 0;
    }

    /**
     * vendor/{包名} 解析后是否就是本地目录（Windows 上 Composer 建 junction，realpath 会跟到源目录；
     * 复制出来的普通目录只会解析到自身）。
     * 必须先 clearstatcache：本进程里之前查过这个路径，PHP 的 realpath 缓存会一直返回旧结果 ——
     * composer 刚把普通目录换成 junction 时就会因此误判"仍未链接"（实测：日志已输出 Junctioning from、
     * 末尾再看 vendor 已经是本地目录，命令却报错退出）。
     */
    private function vendorPointsToLocal(string $package, string $absPath): bool
    {
        clearstatcache(true);
        $vendorPath = $this->vendorPath($package) ?? getcwd() . '/vendor/' . $package;
        $real = realpath($vendorPath);
        if ($real === false) {
            return false;
        }
        return strtolower(rtrim(str_replace('\\', '/', $real), '/'))
            === strtolower(rtrim($absPath, '/'));
    }

    /**
     * vendor 没指向本地目录时，按固定顺序用 Composer 自己的命令换安装来源，每跑一步就复查一次链接：
     *   ① composer update —— lock 里记的还是远端 dist 时，这一步就把来源换成 path 并输出 Junctioning from；
     *      lock 已是 path 而 vendor 是普通目录时它判定"已是最新"，什么都不做（但会把本次的 path 仓库
     *      transport-options 写进 lock，后面几步靠这份新记录才能建链）。
     *   ② composer reinstall —— 跳过解析直接重装，但它按 vendor/composer/installed.json 里那条旧
     *      transport-options 装，上一次是 --copy 装的照旧输出 Mirroring from。
     *   ③ composer require —— 包根本不在 installed.json 里（前两步都无从下手）时才跑。
     *   ④ 删掉 vendor/{包名} 那个复制出来的目录再 composer install —— 目录没了 composer 才发现这个包没装，
     *      改按 lock 里的 path dist + 本次 transport-options 重装（实测：删目录 → Installing …: Junctioning from …，
     *      同时把 installed.json 那份旧记录刷新）。只删解析到自身的普通目录；已是指向别处的链接就绝不删。
     *   ⑤ 本地包空提交换 reference 后再 update —— 版本与 reference 都没变时 Composer 认为无需重装，
     *      只有 reference 变了才会真的重装（夹具实测 dev-main af46c18 => 813fde9 → Junctioning from）。
     *
     * 不用 composer remove：该包被别的包传递依赖时，remove 会把宿主 require 行（连同内联别名）一起删掉再自己重解析一轮，
     * 那轮要么以 "That repository is canonical ... not installable" 失败并把 composer.json 还原（之后的 require 必然空转），
     * 要么以 "Removal failed, ... is still present" 报错退出 —— 两种都换不了来源，只会刷一屏错误。
     */
    private function relinkIfNeeded(string $package, string $absPath, string $requireConstraint, InputInterface $input, OutputInterface $output): int
    {
        if ($this->vendorPointsToLocal($package, $absPath)) {
            $output->writeln("<info>✓ vendor/{$package} 已指向 {$absPath}</info>");
            return 0;
        }

        $output->writeln('');
        $output->writeln("<comment>vendor/{$package} 还没指向 {$absPath}，用 Composer 自己的命令换安装来源：</comment>");

        $updateArgs = ['command' => 'update', 'packages' => [$package], '--no-interaction' => true];
        if ($this->relinkStep($updateArgs, $package, $absPath, $output)) {
            return 0;
        }
        if ($this->relinkStep(['command' => 'reinstall', 'packages' => [$package], '--no-interaction' => true], $package, $absPath, $output)) {
            return 0;
        }
        if (!$this->isPackageInstalled($package)
            && $this->relinkStep(['command' => 'require', 'packages' => ["{$package}:{$requireConstraint}"], '--no-interaction' => true], $package, $absPath, $output)) {
            return 0;
        }
        if ($this->relinkByRemovingVendor($package, $absPath, $output)) {
            return 0;
        }

        if ($this->bumpReference($absPath, $input, $output) && $this->relinkStep($updateArgs, $package, $absPath, $output)) {
            return 0;
        }

        $real = realpath($this->vendorPath($package) ?? getcwd() . '/vendor/' . $package);
        $output->writeln("<error>仍未链接：vendor/{$package} "
            . ($real === false ? '不存在（请跑一次 composer install 装回来）' : '实际指向 ' . str_replace('\\', '/', $real))
            . '</error>');
        $output->writeln('<comment>先分辨上方日志：</comment>');
        $output->writeln("  1) 是 Extracting archive → 赢的是别的源（镜像源也供同一个 dev-<分支> 且 reference 相同），用 composer show {$package} -a 核对来源");
        $output->writeln("  2) 是 Mirroring from → Composer 建链失败退成了复制（本机 COMPOSER_MIRROR_PATH_REPOS=1 也会导致这个）");
        $output->writeln("  3) 接受副本就用 composer xqkeji:path {$package} {$absPath} --copy，改完源码重跑本命令同步");
        return 1;
    }

    /**
     * 删掉 vendor 里这个包的目录，再跑一次 composer install：
     * update/reinstall 都以 vendor/composer/installed.json 为准，那份记录里还留着上一次的
     * transport-options（symlink=false），所以①只会 "Nothing to install, update or remove"、②只会 Mirroring from；
     * 而 composer.lock 里的 transport-options 是①刚按本次仓库配置重写的（symlink=true）。
     * 目录被删掉后 composer 才发现这个包没装，转是按 lock 重装 —— 实测输出 Junctioning from 并把 installed.json 那份旧记录刷新。
     */
    private function relinkByRemovingVendor(string $package, string $absPath, OutputInterface $output): bool
    {
        $vendorPath = $this->vendorPath($package);
        if ($vendorPath === null) {
            return false;
        }

        if (is_dir($vendorPath)) {
            $real = realpath($vendorPath);
            if ($real === false
                || strtolower(rtrim(str_replace('\\', '/', $real), '/')) !== strtolower(rtrim(str_replace('\\', '/', $vendorPath), '/'))) {
                // 它是指向别处的链接，不是复制出来的普通目录：删它可能伤到那头的源码，交回人工处理
                $output->writeln("<error>  vendor/{$package} 是指向 " . str_replace('\\', '/', (string) $real) . ' 的链接（不是复制出来的目录），本命令不动它</error>');
                return false;
            }
            if (!(new Filesystem())->remove($vendorPath)) {
                $output->writeln("<error>  删不掉 {$vendorPath}（可能被进程占用），跳过这一步</error>");
                return false;
            }
            $output->writeln("<comment>  已删除 {$vendorPath}：installed.json 里那条旧 transport-options（symlink=false）还让 update/reinstall 认为无需改动</comment>");
        }

        return $this->relinkStep(['command' => 'install', '--no-interaction' => true], $package, $absPath, $output);
    }

    /**
     * vendor/{包名} 的绝对路径（用 Composer 自己的 vendor-dir 配置，可能是自定义目录）。
     */
    private function vendorPath(string $package): ?string
    {
        try {
            $vendorDir = $this->requireComposer()->getConfig()->get('vendor-dir');
        } catch (\Throwable $e) {
            return null;
        }
        $path = rtrim(str_replace('\\', '/', (string) $vendorDir), '/');
        if (!preg_match('#^([a-zA-Z]:/|/)#', $path)) {
            $path = rtrim(str_replace('\\', '/', (string) getcwd()), '/') . '/' . $path;
        }
        return $path . '/' . $package;
    }

    /**
     * 跑一步换来源并复查链接；本机 composer 没有这个命令时跳过（老版本没有 reinstall）。
     */
    private function relinkStep(array $args, string $package, string $absPath, OutputInterface $output): bool
    {
        $name = (string) $args['command'];
        if (!$this->applicationHasCommand($name)) {
            $output->writeln("<comment>  本机 composer 没有 {$name} 命令，跳过</comment>");
            return false;
        }

        $label = $name . (isset($args['packages']) ? ' ' . implode(' ', (array) $args['packages']) : '');
        $output->writeln("<info>尝试 composer {$label} ...</info>");
        $code = $this->runApplicationCommand($args, $output);
        if ($this->vendorPointsToLocal($package, $absPath)) {
            $output->writeln("<info>✓ composer {$label} 已把 vendor/{$package} 链接到 {$absPath}</info>");
            return true;
        }

        $output->writeln("<comment>  composer {$label} 退出码 {$code}，vendor 仍未指向本地目录，换下一步</comment>");
        return false;
    }

    /**
     * 在本地包做一次空提交，把 path 仓库报出的 dist.reference 换掉（版本没变时这是唯一能让 composer 重装的开关）。
     */
    private function bumpReference(string $absPath, InputInterface $input, OutputInterface $output): bool
    {
        if (!file_exists($absPath . '/.git')) {
            $output->writeln("<comment>  {$absPath} 不是 git 仓库（无 .git），没法用空提交换 reference</comment>");
            return false;
        }
        if (!$input->isInteractive()) {
            $output->writeln("<comment>  非交互模式：请在 {$absPath} 里执行 git commit --allow-empty -m sync 后重跑本命令</comment>");
            return false;
        }
        $io = $this->getIO();
        if (!$this->confirmIO($io, "composer 只在版本/reference 真的变了才重装。是否在 {$absPath} 里做一次空提交（git commit --allow-empty）换掉 reference？", false)) {
            $output->writeln('<comment>  已跳过空提交</comment>');
            return false;
        }

        $executor = new ProcessExecutor($io);
        $message = 'chore: refresh dist reference for composer path link';
        $gitOutput = '';
        $code = $executor->execute('git commit --allow-empty -m ' . escapeshellarg($message), $gitOutput, $absPath);
        if ($code !== 0) {
            $output->writeln("<error>  空提交失败（git 退出码 {$code}）：" . trim($executor->getErrorOutput()) . '</error>');
            return false;
        }
        $output->writeln("<info>  已在 {$absPath} 创建空提交：" . trim((string) $gitOutput) . '</info>');
        return true;
    }

    /**
     * 宿主 composer 是否装了某条命令（reinstall 是 Composer 2.x 才有的）。
     */
    private function applicationHasCommand(string $name): bool
    {
        $application = $this->getApplication();
        if ($application === null) {
            return false;
        }
        try {
            $application->find($name);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 按名称在宿主 Application 里跑一条 composer 命令；每次先 resetComposer，让它重新读取改动后的 composer.json/lock。
     */
    private function runApplicationCommand(array $args, OutputInterface $output): int
    {
        $name = (string) $args['command'];
        $application = $this->getApplication();
        $application->resetComposer();
        return $application->find($name)->run(new ArrayInput($args), $output);
    }

    /**
     * 判断某包当前是否已安装（读本地仓库/installed.json，不联网、不受刚写入的 require 影响）。
     * 用于决定 xqkeji:path 用 composer require（未安装，走完整安装事件流）还是 update（已存在，转本地路径）。
     */
    private function isPackageInstalled(string $package): bool
    {
        try {
            $local = $this->requireComposer()->getRepositoryManager()->getLocalRepository();
            return $local->findPackage($package, '*') !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 解析本地路径为绝对路径（相对路径基于当前工作目录）
     */
    private function resolvePath(string $path): ?string
    {
        if (preg_match('#^[a-zA-Z]:/#', $path) || str_starts_with($path, '/')) {
            $real = realpath($path);
            return $real === false ? null : str_replace('\\', '/', $real);
        }
        $real = realpath(getcwd() . '/' . $path);
        return $real === false ? null : str_replace('\\', '/', $real);
    }

    /**
     * 写入 path 仓库，并保持宿主 repositories 原有的容器形式。
     *
     * Composer 的 repositories 只接受两种结构：顺序数组（每项是仓库定义，或 {"packagist.org": false}
     * 这类"以源名为键"的单项）和以仓库名为键的对象（值必须是带 type 的仓库定义或 false）。
     * 把顺序数组的整数键改成 repo-0 之类的字符串键，会得到 {"repo-0": {"packagist.org": false}}，
     * 这种值既没有 type 也不是布尔，composer 直接判定 composer.json 不符合 schema 并拒绝运行。
     *
     * 两种形式都把本次的 path 条目放在**最前**：同名同版本的多个候选，Composer 取先注册的那条。宿主的
     * 镜像/composer 源通常排在数组前面、也提供同一个 dev-<分支>（本地包已推送过，reference 完全相同），
     * 追加在末尾就会被它抢走 —— 安装日志表现为 Extracting archive 而不是 Junctioning from，vendor 永远是副本。
     *
     * 链接还是复制写在 `options.symlink`，不用自己判断平台：Composer 只认这个键
     * （PathRepository 把 repoConfig['options'] 里 symlink/relative 两项塞进 transport-options，
     * PathDownloader 据此在 STRATEGY_SYMLINK / STRATEGY_MIRROR 之间切换；Windows 走 mklink /J 建 junction，
     * 类 Unix 走 symlink()）。顶层的 `symlink` 没有任何代码读取，写了等于没写 —— 老版本就在这里写，
     * 所以 --copy 从来没生效过，而默认建链接只是因为那本来就是 Composer 的默认行为。
     */
    private function registerPathRepository(array $project, string $package, string $absPath, bool $symlink, OutputInterface $output): array
    {
        $entry = ['type' => 'path', 'url' => $absPath, 'options' => ['symlink' => $symlink]];
        $repositories = $project['repositories'] ?? [];
        if (!is_array($repositories) || $repositories === []) {
            return [$package => $entry];
        }

        if (self::isListArray($repositories)) {
            $list = [];
            foreach ($repositories as $item) {
                if ($this->isIdenticalPathRepo($item, $absPath, $symlink)) {
                    continue; // 本次要写的条目已在，先摘出来再放回队首，内容没变就不声张
                }
                $stale = $this->stalePathRepoReason($item, $package, $absPath);
                if ($stale !== null) {
                    $output->writeln("<comment>已重写 repositories 中的旧 path 项（{$stale}）：{$package} → {$absPath}（options.symlink=" . ($symlink ? 'true' : 'false') . '）</comment>');
                    continue;
                }
                $list[] = $item;
            }
            // 放队首而不是追加：同名同版本的候选 Composer 取先注册的那条，宿主的 composer 镜像源常在数组前面
            // 且同样提供 dev-<分支>，追加在末尾就会输给镜像（表现为 Extracting archive 而不是 Junctioning from）。
            $list = array_merge([$entry], $list);
            return $list;
        }

        foreach (array_keys($repositories) as $key) {
            if ($key === $package) {
                continue;
            }
            $stale = $this->stalePathRepoReason($repositories[$key], $package, $absPath);
            if ($stale !== null) {
                unset($repositories[$key]);
                $output->writeln("<comment>已重写 repositories.{$key}（{$stale}）：{$package} → {$absPath}（options.symlink=" . ($symlink ? 'true' : 'false') . '）</comment>');
            }
        }
        if (isset($repositories[$package]) && !$this->isIdenticalPathRepo($repositories[$package], $absPath, $symlink)) {
            $output->writeln("<comment>repositories.{$package} 已存在，覆盖为 {$absPath}</comment>");
        }
        // 键序同样决定优先级：重建数组，把本次的包放在第一位
        $repositories = array_diff_key($repositories, [$package => 1]);
        return array_merge([$package => $entry], $repositories);
    }

    /**
     * 数组项是否已经与本次要写入的 path 条目完全一致（同 url 同 options.symlink），即重复运行无需声张。
     * 只认 options.symlink：老版本写在顶层，那个位置没人读，命中下面的 stalePathRepoReason 会被改写掉。
     */
    private function isIdenticalPathRepo($item, string $absPath, bool $symlink): bool
    {
        return is_array($item)
            && ($item['type'] ?? null) === 'path'
            && (($item['options']['symlink'] ?? null) === $symlink)
            && $this->isSamePathRepo($item, $absPath);
    }

    /**
     * 该仓库项会不会跟本次注册抢同一个包：同 url、以包名为键的包装、或指向的目录里 composer.json 就是同名包。
     * 命中返回原因文本，不相关返回 null。两个 path 源给出同名同版本时 Composer 取先注册的那条，
     * 旧条目不清掉，后面的 require 会再把包装回原目录。
     */
    private function stalePathRepoReason($item, string $package, string $absPath): ?string
    {
        if (!is_array($item)) {
            return null;
        }
        if (array_keys($item) === [$package]) {
            return "键 {$package}";
        }
        if (($item['type'] ?? null) !== 'path') {
            return null;
        }
        if ($this->isSamePathRepo($item, $absPath)) {
            return '同一目录 ' . $item['url'];
        }
        $dir = $this->resolvePath((string) ($item['url'] ?? ''));
        if ($dir === null) {
            return null;
        }
        $cfg = json_decode((string) @file_get_contents($dir . '/composer.json'), true) ?: [];
        if (($cfg['name'] ?? null) === $package) {
            return '同名包 ' . $item['url'];
        }
        return null;
    }

    /**
     * 顺序数组判定（不依赖 PHP 8.1 的 array_is_list）。
     */
    private static function isListArray(array $arr): bool
    {
        $i = 0;
        foreach ($arr as $key => $unused) {
            if ($key !== $i++) {
                return false;
            }
        }
        return true;
    }

    /**
     * 数组项是否已经是同一 url 的 path 仓库（统一分隔符、去尾斜杠、忽略大小写后比较）。
     */
    private function isSamePathRepo($item, string $absPath): bool
    {
        if (!is_array($item) || ($item['type'] ?? null) !== 'path') {
            return false;
        }
        $url = (string) ($item['url'] ?? '');
        if ($url === '') {
            return false;
        }
        return strtolower(rtrim(str_replace('\\', '/', $url), '/'))
            === strtolower(rtrim(str_replace('\\', '/', $absPath), '/'));
    }

    /**
     * 当前项目 composer.json 路径（composer 命令在根目录执行）
     */
    private function getProjectComposerJson(): string
    {
        return getcwd() . '/composer.json';
    }

    /**
     * 宿主侧内联别名：返回要写进宿主 require 的约束（默认别名模式）。
     *
     * path 仓库里无 version 字段的包会报成 dev-<分支>（Composer 无 VCS 信息时固定回退 dev-main），
     * 它不满足其它包对该包的 ^x 稳定约束，而 path 仓库是 canonical 不回退别的源，解析会直接失败。
     * 这里返回 "dev-<分支> as <系列>.x-dev"，把别名落在宿主项目自己的 composer.json 上，本地包文件不动；
     * 本地包已自带 version 或已声明当前分支的 extra.branch-alias（报出的版本已可用）时返回 '*'。
     */
    private function inlineAliasConstraint(string $package, string $absPath, array $pkgInfo, OutputInterface $output): string
    {
        if (isset($pkgInfo['version'])) {
            return '*';
        }

        $branch = $this->detectBranch($absPath);
        if ($branch === null || $branch === '' || $branch === 'HEAD') {
            // 读不到分支时先分辨两种情况（判据是 git 能否工作，而非 .git 目录是否存在）：
            //  ① 有效仓库但处于游离 HEAD / worktree → Composer 报最近 tag，猜 dev-<分支> 反会解析失败 → 跳过别名用 *；
            //  ② 无 .git 或 .git 已损坏（git 命令失败）→ Composer 固定回退 dev-main → 必须按 dev-main 写别名，
            //     否则 require 留 * 会让别的包的 ^x 约束命中不到（path 是 canonical 源，packagist 又高优先级被屏蔽）。
            if ($this->gitRepoUsable($absPath)) {
                $output->writeln('<comment>本地包处于游离 HEAD 或 worktree（读不到当前分支），跳过宿主内联别名，require 用 *；</comment>');
                $output->writeln('<comment>若解析报“版本不满足约束”，请切到固定分支后再跑本命令，或自行在宿主 require 里写内联别名</comment>');
                return '*';
            }
            if (file_exists($absPath . '/.git')) {
                $output->writeln('<comment>本地包 .git 不可用（git 命令失败，疑已损坏），按 Composer 的 dev-main 回退写宿主内联别名；</comment>');
                $output->writeln('<comment>建议另取一份完整的包仓库，否则该包无法在本目录正常提交/打标签</comment>');
            }
            // 无可用 git：Composer 猜不到版本，固定回退为 dev-main
            $branch = 'main';
        }
        $aliasKey = 'dev-' . $branch;

        $declared = $pkgInfo['extra']['branch-alias'][$aliasKey] ?? null;
        if (is_string($declared) && $declared !== '') {
            $output->writeln("<comment>本地包 extra.branch-alias.{$aliasKey} 已是 {$declared}，无需宿主内联别名（require 用 *）</comment>");
            return '*';
        }

        $resolved = $this->resolveAliasSeries($package, $absPath);
        if ($resolved === null) {
            $output->writeln("<comment>无法确定 {$package} 的稳定版本系列（未发布/未安装、无 git tag、且未交互输入），跳过宿主内联别名，require 用 *；</comment>");
            $output->writeln("<comment>若解析报“版本不满足约束”，请手动在宿主 composer.json 的 require 里把该包写成 \"{$aliasKey} as &lt;系列&gt;.x-dev\"</comment>");
            return '*';
        }
        [$series, $seriesSource] = $resolved;

        $constraint = $aliasKey . ' as ' . $series . '.x-dev';
        $output->writeln("<info>宿主 require 写入内联别名 {$constraint}（系列号来源：{$seriesSource}，本地包文件不改动）</info>");
        return $constraint;
    }

    /**
     * 稳定版本系列（major.minor）与其来源说明，供两种别名模式共用。
     * 优先级：① 包已发布/已安装的最新稳定版（无需 git）② 本地 git 最新 tag ③ 交互输入；都拿不到返回 null。
     *
     * @return array{0:string,1:string}|null
     */
    private function resolveAliasSeries(string $package, string $absPath): ?array
    {
        $io = $this->getIO();

        $series = $this->registryLatestStable($package);
        if ($series !== null) {
            return [$series, '包最新版本'];
        }

        $tag = $this->detectLatestTag($absPath);
        if ($tag !== null && preg_match('/(\d+\.\d+)\.\d+/', $tag, $m)) {
            return [$m[1], '本地 git tag'];
        }

        $ans = $io->ask("无法确定 {$package} 对应的稳定版本系列（如 1.2），请手动输入：", null);
        if (is_string($ans) && preg_match('/^\d+\.\d+$/', trim((string) $ans))) {
            return [trim((string) $ans), '手动输入'];
        }

        return null;
    }

    /**
     * --local-alias：把别名写进【本地包】composer.json 的 extra.branch-alias.dev-<分支> = <系列>.x-dev，
     * 使 path 仓库自身报告出满足 ^x 稳定约束的版本（换任何宿主都生效，代价是改动本地包文件）。
     *
     * 分支名取自本地 git HEAD，无 git 时交互提示（默认 main）；系列号见 resolveAliasSeries，
     * 每次运行会按最新版本自动推进（如 1.2.x-dev → 1.3.x-dev）。
     */
    private function ensureBranchAlias(string $package, string $absPath, string $pkgComposer, array &$pkgInfo, OutputInterface $output): void
    {
        if (isset($pkgInfo['version'])) {
            return;
        }

        $io = $this->getIO();

        // 分支名：本地 git HEAD；无 git 时交互提示（默认 main）
        $branch = $this->detectBranch($absPath);
        if ($branch === null || $branch === '' || $branch === 'HEAD') {
            $ans = $io->ask("该包未检测到 git 分支，branch-alias 的键名用哪个分支（默认 main）？", 'main');
            $branch = is_string($ans) && trim((string) $ans) !== '' ? trim((string) $ans) : 'main';
        }
        $aliasKey = 'dev-' . $branch;

        $resolved = $this->resolveAliasSeries($package, $absPath);
        if ($resolved === null) {
            $output->writeln("<comment>无法确定 {$package} 的稳定版本系列（未发布/未安装、无 git tag、且未交互输入），跳过 branch-alias；</comment>");
            $output->writeln("<comment>其依赖若要求稳定版本（如 ^1.0），请手动在该包 composer.json 的 extra.branch-alias.{$aliasKey} 写入 &lt;系列&gt;.x-dev</comment>");
            return;
        }
        [$series, $seriesSource] = $resolved;

        $alias = $series . '.x-dev';

        if (!isset($pkgInfo['extra']) || !is_array($pkgInfo['extra'])) {
            $pkgInfo['extra'] = [];
        }
        if (!isset($pkgInfo['extra']['branch-alias']) || !is_array($pkgInfo['extra']['branch-alias'])) {
            $pkgInfo['extra']['branch-alias'] = [];
        }

        $existing = $pkgInfo['extra']['branch-alias'][$aliasKey] ?? null;
        if ($existing === $alias) {
            $output->writeln("<comment>本地包 extra.branch-alias.{$aliasKey} 已为 {$alias}（来源：{$seriesSource}），跳过</comment>");
            return;
        }
        if ($existing !== null) {
            $output->writeln("<comment>本地包 extra.branch-alias.{$aliasKey} 由 {$existing} 更新为 {$alias}（来源：{$seriesSource}，版本系列已推进）</comment>");
        }

        $pkgInfo['extra']['branch-alias'][$aliasKey] = $alias;
        $written = file_put_contents(
            $pkgComposer,
            json_encode($pkgInfo, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
        if ($written === false) {
            $output->writeln("<error>写入本地包 branch-alias 失败：{$pkgComposer}</error>");
            return;
        }
        $action = $existing === null ? '写入' : '更新';
        $output->writeln("<info>已在本地包 composer.json {$action} extra.branch-alias.{$aliasKey} = {$alias}（来源：{$seriesSource}，path 仓库版本将满足依赖的稳定约束）</info>");
    }

    /**
     * 取该包已发布/已安装的最新稳定版本系列（major.minor），与 composer 最新版本直接对应。
     * 优先读本地已安装仓库（无需网络），回退到远程仓库（packagist/gitee，需网络）。失败返回 null。
     */
    private function registryLatestStable(string $package): ?string
    {
        try {
            $composer = $this->requireComposer();
            $rm = $composer->getRepositoryManager();

            // 1) 已安装版本（本地仓库，无需网络）
            $local = $rm->getLocalRepository();
            $installed = $local->findPackage($package, '*');
            if ($installed !== null) {
                $v = $installed->getVersion();
                if (preg_match('/^(\d+)\.(\d+)\.\d+\.\d+$/', $v, $m)) {
                    return $m[1] . '.' . $m[2];
                }
            }

            // 2) 远程仓库（需网络）
            foreach ($rm->findPackages($package) as $p) {
                $v = $p->getVersion();
                if (preg_match('/^(\d+)\.(\d+)\.\d+\.\d+$/', $v, $m)) {
                    return $m[1] . '.' . $m[2];
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * 读取本地包 .git/HEAD 获取当前分支名；无 .git 或 detached 返回 null。
     */
    private function detectBranch(string $absPath): ?string
    {
        $headFile = $absPath . '/.git/HEAD';
        if (!is_file($headFile)) {
            return null;
        }
        $head = trim((string) file_get_contents($headFile));
        if (str_starts_with($head, 'ref: refs/heads/')) {
            return substr($head, strlen('ref: refs/heads/'));
        }
        return null;
    }

    /**
     * 本地包目录是否是一个 git 能正常工作的仓库（含有效仓库的游离 HEAD / worktree，返回 true）。
     * 用于把"有效仓库但读不到分支"（Composer 报最近 tag）与"无 .git 或 .git 已损坏"（Composer 回退 dev-main）分开。
     * 判据取 rev-parse 的实际退出码而非 .git 目录是否存在：损坏的 .git 仍是目录，file_exists 会误判为可用。
     */
    private function gitRepoUsable(string $absPath): bool
    {
        try {
            $io = $this->getIO();
        } catch (\Throwable $e) {
            $io = null;
        }
        $executor = new ProcessExecutor($io);
        $out = '';
        $code = $executor->execute('git -C ' . escapeshellarg($absPath) . ' rev-parse --is-inside-work-tree', $out);
        return $code === 0 && trim($out) === 'true';
    }

    /**
     * 直接读取本地包 .git 目录获取最新 tag（合并 refs/tags/ 与 packed-refs），失败返回 null。
     * 避免 shell_exec 调 git（部分 Windows 环境下带路径参数会失败）。
     */
    private function detectLatestTag(string $absPath): ?string
    {
        $gitDir = $absPath . '/.git';
        if (!is_dir($gitDir)) {
            return null;
        }

        $tags = [];
        $tagDir = $gitDir . '/refs/tags';
        if (is_dir($tagDir)) {
            foreach (glob($tagDir . '/*') as $f) {
                if (is_file($f)) {
                    $tags[] = basename($f);
                }
            }
        }
        $packed = $gitDir . '/packed-refs';
        if (is_file($packed)) {
            foreach (file($packed) as $line) {
                $line = trim((string) $line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (preg_match('#^[\da-f]{40}\s+refs/tags/([^\s]+)$#', $line, $tm)) {
                    $tags[] = $tm[1];
                }
            }
        }
        if (empty($tags)) {
            return null;
        }
        usort($tags, static function ($a, $b): int {
            return version_compare(ltrim($a, 'vV'), ltrim($b, 'vV'));
        });
        return end($tags);
    }
}
