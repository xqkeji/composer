<?php
namespace xqkeji\composer\command;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use xqkeji\composer\CommandProvider;

/**
 * xqkeji —— 命令索引，一屏列出全部生成命令的作用。
 *
 * 清单反射自 CommandProvider 的活命令，不手写第二份列表：新增命令或改说明后这里自动跟进。
 * `composer xqkeji -h` 由 Symfony HelpCommand 渲染，execute() 根本不会被调用，所以索引经 getHelp()
 * 供 -h、经 execute() 供不带 -h，两条入口输出一致。
 *
 * 索引必须**惰性**生成：Symfony `Command::__construct()` 末尾就调用 `configure()`，若在 `configure()`
 * 里 new CommandProvider()（它会 new 本类）就是构造 → configure → 构造 的无限递归，实测直接打爆内存。
 * 所以这里不用 setHelp()。
 */
class IndexCommand extends BaseCommand
{
    protected function configure()
    {
        $this->setName('xqkeji')
            ->setAliases(['xq'])
            ->setDescription('列出全部 xqkeji:* 生成命令（简版帮助）');
    }

    /**
     * -h 路径：HelpCommand 渲染本命令时取此文本（getProcessedHelp 会调它）。
     */
    public function getHelp(): string
    {
        return $this->render();
    }

    /**
     * 本命令不接受任何选项：-h 渲染时（TextDescriptor 以 mergeArgs=false 调用）不并入 Console 全局
     * 选项，省掉 11 行与索引无关的噪音。正常执行仍按原样并入，否则参数绑定会因缺少
     * `command` 位置参数而报「Too many arguments」。
     */
    public function mergeApplicationDefinition(bool $mergeArgs = true): void
    {
        if ($mergeArgs) {
            parent::mergeApplicationDefinition(true);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $this->getIO()->write($this->render());
        return 0;
    }

    /**
     * 渲染命令索引：名称列按显示宽度对齐（中文占 2 列），说明取各命令活的 setDescription。
     */
    private function render(): string
    {
        $rows = [];
        $width = 0;
        foreach ((new CommandProvider())->getCommands() as $cmd) {
            // 索引自身不入表
            if ($cmd instanceof self) {
                continue;
            }
            $name = (string) $cmd->getName();
            $desc = trim((string) $cmd->getDescription());
            $width = max($width, mb_strwidth($name));
            $rows[] = [$name, $desc];
        }

        $lines = ['生成命令（xqkeji:* 与 xq:* 等价；composer xqkeji:xxx -h 看参数与示例）', ''];
        foreach ($rows as $row) {
            $lines[] = '  ' . $row[0] . str_repeat(' ', $width - mb_strwidth($row[0]) + 2) . $row[1];
        }
        $lines[] = '';
        $lines[] = '完整参数表见 docs/commands.md（由 composer xqkeji:doc 从命令定义反射生成）';

        return implode("\n", $lines);
    }
}
