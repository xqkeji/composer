<?php
namespace xqkeji\composer\command;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use xqkeji\composer\CommandProvider;
use xqkeji\composer\Context;

/**
 * xqkeji:doc —— 反射导出全部 xqkeji:* 命令的结构化清单。
 *
 * 直接读取每个命令【活的】 configure()（name/description/arguments/options/help），
 * 生成 docs/commands.json（机器/AI 读）与 docs/commands.md（人读）。因为数据来自命令定义本身，
 * 加参数、改说明后重跑一次即可刷新，文档与代码不会漂移。
 */
class DocCommand extends BaseCommand
{
    /** 需要过滤掉的 Console/Symfony 内置全局选项（非命令自身定义） */
    private const GLOBAL_OPTIONS = [
        'help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction',
    ];

    protected function configure()
    {
        $this->setName('xqkeji:doc')
            ->setAliases(['xq:doc'])
            ->setDescription('导出全部 xqkeji:* 命令清单为 docs/commands.json 与 docs/commands.md（供 AI/文档快速读懂，改命令后重跑刷新）')
            ->addOption('output-dir', 'o', InputOption::VALUE_OPTIONAL, '输出目录（默认为插件仓库根下的 docs/）')
            ->setHelp(<<<'EOF'
反射导出全部 xqkeji:* 命令的定义为 docs/commands.json + docs/commands.md

<info>用法示例（xqkeji:* 与 xq:* 等价）：</info>

  composer xqkeji:doc                 <comment># 输出到本插件仓库根的 docs/</comment>
  composer xqkeji:doc -o ../docs      <comment># 指定输出目录</comment>

<info>要点：</info>

  - 数据取自各命令【活的】 configure()（name/description/arguments/options/help），改完命令重跑一次即刷新，不要手工编辑 docs/
  - 自动过滤 Console 全局选项（--help / --quiet / --verbose / --version / --ansi / --no-ansi / --no-interaction）
  - 默认输出目录由本文件位置定位到插件仓库根，与在哪个工程里运行无关

EOF
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        // 本文件位于 {repoRoot}/src/command/DocCommand.php，向上两级才是插件仓库根
        $repoRoot = realpath(dirname(__DIR__, 2));
        if ($repoRoot === false) {
            $repoRoot = dirname(__DIR__, 2);
        }

        $outDir = $input->getOption('output-dir');
        if (empty($outDir)) {
            $outDir = $repoRoot . DIRECTORY_SEPARATOR . 'docs';
        } else {
            // 归一为绝对路径再使用：既让下面打印的落点是真位置，也能判断它是否在当前工程/插件仓库之外
            $outDir = self::absoluteDir((string) $outDir);
            if (!Context::pathWithin($outDir, Context::normalizeAbs($repoRoot))
                && !Context::pathWithin($outDir, Context::getRootPath())) {
                $this->getIO()->write("<comment>注意：输出目录在当前工程与本插件仓库之外，写出位置 {$outDir}</comment>");
            }
        }
        if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
            $this->getIO()->write("<error>无法创建输出目录: {$outDir}</error>");
            return 1;
        }

        $commands = (new CommandProvider())->getCommands();

        $data = [
            'generatedBy'  => 'xqkeji:doc',
            'sourceOfTruth' => '各命令 configure() 的运行时反射',
            'commandCount' => 0,
            'commands'     => [],
        ];
        foreach ($commands as $cmd) {
            $data['commands'][] = $this->describe($cmd, $repoRoot);
        }
        $data['commandCount'] = count($data['commands']);

        $jsonPath = $outDir . DIRECTORY_SEPARATOR . 'commands.json';
        $mdPath   = $outDir . DIRECTORY_SEPARATOR . 'commands.md';

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $this->getIO()->write('<error>JSON 编码失败</error>');
            return 1;
        }
        Context::writeFile($jsonPath, $json . "\n");
        Context::writeFile($mdPath, $this->renderMarkdown($data));

        $io = $this->getIO();
        $io->write("<info>✓ 已导出 {$data['commandCount']} 个命令清单：</info>");
        $io->write("  JSON:     {$jsonPath}");
        $io->write("  Markdown: {$mdPath}");
        return 0;
    }

    /**
     * 把 -o 的取值归一为绝对路径（相对当前工作目录，词法折叠 . 与 ..，目录可尚不存在）。
     */
    private static function absoluteDir(string $dir): string
    {
        if (!preg_match('#^([A-Za-z]:)?[\\\\/]#', $dir)) {
            $cwd = getcwd();
            $dir = ($cwd === false ? '' : $cwd . DIRECTORY_SEPARATOR) . $dir;
        }
        return Context::normalizeAbs($dir);
    }

    /**
     * 反射单个命令为结构化数组。
     */
    private function describe(BaseCommand $cmd, string $repoRoot): array
    {
        $definition = $cmd->getDefinition();

        $arguments = [];
        foreach ($definition->getArguments() as $arg) {
            $arguments[] = [
                'name'        => $arg->getName(),
                'required'    => $arg->isRequired(),
                'isArray'     => $arg->isArray(),
                'description' => $arg->getDescription(),
            ];
        }

        $options = [];
        foreach ($definition->getOptions() as $opt) {
            if (in_array($opt->getName(), self::GLOBAL_OPTIONS, true)) {
                continue;
            }
            $valueMode = 'none';
            if ($opt->isValueRequired()) {
                $valueMode = 'required';
            } elseif ($opt->isValueOptional()) {
                $valueMode = 'optional';
            }
            $options[] = [
                'name'        => $opt->getName(),
                'shortcut'    => $opt->getShortcut(),
                'acceptValue' => $opt->acceptValue(),
                'valueMode'   => $valueMode,
                'isArray'     => $opt->isArray(),
                'description' => $opt->getDescription(),
            ];
        }

        return [
            'name'        => $cmd->getName(),
            'aliases'     => $cmd->getAliases(),
            'description' => $cmd->getDescription(),
            'source'      => $this->relativeSource($cmd, $repoRoot),
            'arguments'   => $arguments,
            'options'     => $options,
            'help'        => (string) $cmd->getHelp(),
        ];
    }

    /**
     * 取命令类文件相对仓库根的路径（src/command/XxxCommand.php）。
     */
    private function relativeSource(BaseCommand $cmd, string $repoRoot): string
    {
        try {
            $file = (new \ReflectionClass($cmd))->getFileName() ?: '';
        } catch (\Throwable $e) {
            return '';
        }
        $file = str_replace('\\', '/', $file);
        $root = str_replace('\\', '/', rtrim($repoRoot, '/\\')) . '/';
        if ($file !== '' && strpos($file, $root) === 0) {
            return substr($file, strlen($root));
        }
        return basename($file);
    }

    /**
     * 把结构化清单渲染为可读 Markdown。
     */
    private function renderMarkdown(array $data): string
    {
        $lines = [];
        $lines[] = '# xqkeji 生成器命令清单';
        $lines[] = '';
        $lines[] = '> 本文件由 `composer xqkeji:doc` 从各命令 configure() 反射自动生成，请勿手工编辑；改命令后重跑刷新。';
        $lines[] = '> 共 ' . $data['commandCount'] . ' 个命令。机器可读版见同目录 `commands.json`。';
        $lines[] = '';

        // 概览表
        $lines[] = '## 命令一览';
        $lines[] = '';
        $lines[] = '| 命令 | 短别名 | 说明 | 源文件 |';
        $lines[] = '| --- | --- | --- | --- |';
        foreach ($data['commands'] as $c) {
            $desc = str_replace(['|', "\n"], ['\\|', ' '], (string) $c['description']);
            $lines[] = '| `' . $c['name'] . '` | ' . $this->aliasCell($c['aliases']) . ' | ' . $desc . ' | ' . ($c['source'] ?: '-') . ' |';
        }
        $lines[] = '';

        // 逐命令详情
        foreach ($data['commands'] as $c) {
            $lines[] = '## ' . $c['name'];
            $lines[] = '';
            $lines[] = (string) $c['description'];
            $lines[] = '';
            $lines[] = '- 源文件：`' . ($c['source'] ?: '-') . '`';
            $lines[] = '- 短别名：' . $this->aliasCell($c['aliases']);
            $lines[] = '';

            if (!empty($c['arguments'])) {
                $lines[] = '### 位置参数';
                $lines[] = '';
                $lines[] = '| 名称 | 必填 | 数组 | 说明 |';
                $lines[] = '| --- | --- | --- | --- |';
                foreach ($c['arguments'] as $a) {
                    $d = str_replace(['|', "\n"], ['\\|', ' '], (string) $a['description']);
                    $lines[] = '| `' . $a['name'] . '` | ' . ($a['required'] ? '是' : '否')
                        . ' | ' . ($a['isArray'] ? '是' : '否') . ' | ' . $d . ' |';
                }
                $lines[] = '';
            }

            if (!empty($c['options'])) {
                $lines[] = '### 选项';
                $lines[] = '';
                $lines[] = '| 选项 | 短名 | 取值 | 数组 | 说明 |';
                $lines[] = '| --- | --- | --- | --- | --- |';
                foreach ($c['options'] as $o) {
                    $d = str_replace(['|', "\n"], ['\\|', ' '], (string) $o['description']);
                    $valueLabel = ['none' => '不需要值', 'optional' => '可选值', 'required' => '需要值'][$o['valueMode']] ?? $o['valueMode'];
                    $lines[] = '| `--' . $o['name'] . '` | ' . ($o['shortcut'] ? '-' . $o['shortcut'] : '-')
                        . ' | ' . $valueLabel . ' | ' . ($o['isArray'] ? '是' : '否') . ' | ' . $d . ' |';
                }
                $lines[] = '';
            }

            if (trim((string) $c['help']) !== '') {
                $lines[] = '### 帮助 / 示例';
                $lines[] = '';
                $lines[] = '```';
                $lines[] = rtrim($this->stripAnsi((string) $c['help']));
                $lines[] = '```';
                $lines[] = '';
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * 短别名单元格：多个别名用顿号分隔，无别名写占位符。
     */
    private function aliasCell(array $aliases): string
    {
        if (empty($aliases)) {
            return '—';
        }
        $cells = [];
        foreach ($aliases as $alias) {
            $cells[] = '`' . str_replace('|', '\\|', (string) $alias) . '`';
        }
        return implode('、', $cells);
    }

    /**
     * 去掉 help 文本里的 Symfony Console 标记（<info>/<comment>/<question> 等）与 ANSI 码，保留可读正文。
     */
    private function stripAnsi(string $text): string
    {
        $text = preg_replace('/\033\[[0-9;]*m/', '', $text) ?? $text;
        $text = preg_replace('/<\/?(?:info|comment|question|error|fg=\w+|href=[^>]+)>/', '', $text) ?? $text;
        return $text;
    }
}
