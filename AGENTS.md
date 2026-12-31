# AGENTS.md — xqkeji 低代码 Composer 生成器（面向 AI 的速读地图）

本仓库是一个 **Composer 插件**（`type: composer-plugin`，`extra.class = xqkeji\composer\Plugin`），
为新齐低代码框架提供一组 `composer xqkeji:*` 脚手架命令，用来在**目标业务工程**里生成模块、控制器、
表单、表格、元素、模型等代码骨架。所有命令实现位于 `src/command/`，实际生成逻辑位于 `src/` 根
（`Form`、`Table`、`Element`、`Module`、`Controller`、`Model`、`Context`、`Lang` 等业务类）。

> 运行前提：命令需在**已安装本插件的业务工程**中执行（`composer xqkeji:xxx`）。本仓库自身不是自己的宿主，
> 在这里直接跑 `composer xqkeji:doc` 不会生效。插件依赖闭源扩展 `php-xqkeji`。

## 文档真相源（先读这两个）

- `docs/commands.json` — 全部命令的**结构化清单**（name / description / source / arguments / options / help），最适合程序与 AI 读取。
- `docs/commands.md` — 同一数据的可读版（命令一览表 + 每命令参数表 + help/示例）。

两者由 `composer xqkeji:doc` 从各命令活的 `configure()`（`setName/setDescription/addArgument/addOption/setHelp`）
反射生成。**改了命令参数或说明后重跑一次即可刷新，不要手工编辑 docs/。**

**内容分工（改命令时照此摆放）**：`setDescription` / `addOption` 说明 / `setHelp` 是**给人在终端 `-h` 一屏看完**的概览，
一条选项说明控制在一行、示例只留主流流程；**给 AI 与人的完整规则**（边界条件、互斥关系、幂等语义、非交互行为、为什么这么设计）
写在本文件的对应小节里。所以精简 help 不会丢信息——丢的那部分本来就该在本文件。新增命令细节时优先补本文件，不要往 help 里堆长段落。

## 核心心智模型

生成命令围绕一条链路和一个“当前上下文”展开：

```
module（模块）  →  controller（控制器）  →  form / table（表单 / 表格）  →  element（元素 / 列）
                          ↑ model（模型，配合控制器）
```

- **当前上下文**由 `xqkeji:use` 设置并持久化在 `runtime/composer/context.php`（当前模块 / 当前控制器 / 当前模式 form|table）。
  多数生成命令依赖它，**先 `use` 切到目标模块再操作**。
- `xqkeji:form` 建完自动切到 **表单模式**、`xqkeji:table` 建完自动切到 **表格模式**；`xqkeji:element` 依据“当前模式”决定生成到 `form/element/` 还是 `table/element/`。
- **改工具方法前要知道的机制：插件自更新的那一次运行是混合状态**。Composer 启动时按旧版把插件类全加载进内存，装完新版只用 `eval` 把 `extra.class` 指向的 `src/Plugin.php` 以临时类名 `Plugin_composer_tmp0` 再解一份（`PluginManager::evalFileWithTmpClassName`）。`use Trait` 在类声明时就展平，所以新 `Plugin.php` 展平到的还是**内存里的旧 trait**，而 `require`/autoload 的兄弟类是新从磁盘读的——同一个类里一半新逻辑、一半旧实现。1.2.29 就是踩了这个坑（`PathTrait` 里新加的 `pathWithin()` 在升级那一次必炸 `Call to undefined method Plugin_composer_tmp0::pathWithin()`）。所以：
  - 路径/命名工具的唯一实现是 `src/Path.php` 的静态方法，**不用 trait、不用 `self::`**（trait 会展平到旧版；类是按需 autoload 的，读到的是磁盘上的新版）。同类原因：`Plugin::ownSrcPath()` 不用 `__DIR__`（eval 出的临时类里 `__DIR__` 指向 Composer 自己的目录，会把官方类全误拒），改用 `ReflectionClass(Context::class)` 定位插件源码目录。
  - 由此推论：**升级那一次运行不能用新加的类**（旧 autoload 映射里没有它）。要修宿主的兼容问题，得让旧版插件先跑通（或让用户再跑一次 `composer update`），别指望新版本身纠正当次运行。

### 命名与引用约定（读懂生成代码的关键）

- 名称大小写自适应：输入 `user` / `user_login` → 类名大驼峰 `User` / `UserLogin`；配置文件里的名字用小写下划线（蛇形）。这套转换只在 `Path::toCamelCase` / `Path::toSnakeCase` 各存一份实现（原先在 9 个类里各有等价副本，改规则要翻九处），全仓一律 `Path::` 调用（中间的 `PathTrait` 版本已删，原因见上节）。
- **名称按形态校验后才可用于路径/类名/配置键**（校验集中在 `Path::isIdentifier` / `Path::isPackageName`，`App::assertModule` 复用）：模块、控制器、表单、表格、模型、`-m` 模型名与交互询问的字段名须为 `[A-Za-z][A-Za-z0-9_]*`；`-e` 元素名在 `Form/Table::processElement` 处校验**转换后的类名**（含 `/`、`..`、引号的输入直接报错，不再写出损坏的类文件；交互循环虽接受 `-`，但转换后类名带 `-` 会被这条拒掉——原先那样会写出非法 PHP）；`xqkeji:action` 动作名额外允许 `_`/`-` 分隔（`b_close`、`change_password`）；`xqkeji:remove` 的参数须是标识符或 `vendor/package`，非法形态（如 `../../x`）不参与 `vendor/` 路径拼接。
- **模块名即将拼进生成代码的 namespace 时另加一道形态关**（`Path::isModuleName` / `Path::moduleNamespace`）：命名空间段只接受 `[a-z][a-z0-9_]*`，`edu-old`、`Home` 这类名字在写文件前就抛「模块名 … 无法用作命名空间段」，不再写出 `namespace xqkeji\app\edu-old\form;` 这种无法解析的文件。`src/` 下 16 处 namespace 拼接（`Controller`/`Element`/`Form`/`Module`/`Table`/`ActionCommand`/`ModelCommand`）已全部走这道关；登记侧（`config/composer.php` 的键、`App::assertModule`）仍按 `isIdentifier` 宽松校验，避免打断既有安装的模块映射。
- **落盘统一走 `Path::writeFile()`**：`file_put_contents` 返回 false（文件只读、被编辑器或杀毒占用、目录不存在、磁盘满）即抛「写入失败：{路径}」，不再出现打印「✓ 已生成」而文件没写的假成功。原本已自办 `=== false` 提示的调用点（`Table`/`Form` 的局部改写、`xqkeji:path` 写 `composer.json`）保持原行为。
- **进入生成代码的自由文本一律转义**：类文件里手写拼接的单引号字面量（元素/表单/表格的中文名、由中文名派生的 `placeholder`、`--foot` 按钮文案、树表模板的 `{中文名称}`/`{中文名}`、`$items` 的键与值、`$defaultValue`）统一过 `Path::escapePhpString()`（先 `\` 再 `'`），带撇号或反斜杠的文案不会再写出语法错误的 PHP；数组类配置（acl/menu/lang/container）走 `exportArray` 的 `var_export`，无需额外转义；树表模板的占位符替换用 `strtr` 不用 `str_replace`（后者会把替换串里的 `\$` 当转义序列，反斜杠文案会丢字符）。转义只影响字符串内容，中文文案原样保留，不加白名单限制。
- `$el` 数组中的元素引用前缀：`@ElementName` = 复用 **base 模块**已有的元素；`~ElementName` = 复用/新建 **当前模块**的元素（`Form`/`Table::processElement` 先查 base 再查当前模块，都查不到才新建）。
- **`select_` 约定**：元素名转蛇形后以 `select_` 开头（`select_dept` 或 `SelectDept` 均可），自动创建**继承 `xqkeji\form\element\SelectModel` 的空子类**、不询问中文名，表单中以 `~SelectDept` 引用。表格侧对称：`xqkeji:table -e`/`-a`/`xqkeji:element`（表格模式）遇到 `select_` 列时免选类型、不询问中文名，生成**继承 `xqkeji\form\element\ListSelectModel` 的空子类**（无 `$name`/`$text`/`$attrs`，行为由基类提供），表格中以 `~SelectDept` 引用；表格元素类型列表也含 `ListSelectModel`（显式 `-y=ListSelectModel` 同样生成空子类）。
- 短选项支持 `-x值` / `-x=值` / `--opt=值` 多种写法，由 `src/command/NormalizesShortOptions.php` 统一规范化；`Form/Table/Element` 的 `execute` 还会直接扫描 `$_SERVER['argv']` 做分组（如 form 的 `-b/-g` tab/全局分组、element 的 `-c/-e/-r` 动作），因此这些命令的参数解析不完全走 Symfony。

### 命令短别名 `xq:`（与 `xqkeji:` 完全等价）

- 11 个生成命令都在 `configure()` 里挂了 `->setAliases(['xq:xxx'])`（`src/command/*.php` 的 `setName` 下一行），走 Symfony 原生别名机制：`Application::find('xq:form')` 解析回 canonical 名，执行时 `$this->getName()` **仍返回 `xqkeji:form`**，所以按名字判断的逻辑一律不受调用写法影响。`CommandProvider` 的注册链路不用改（别名随命令实例走）。
- **新增按 argv 定位命令 token 的代码时，匹配串必须是「canonical 名 + 全部别名」，不能只认 `$this->getName()`**：别名写法 `xq:form` 里**不包含** `xqkeji:form` 这个子串，只按 canonical 名匹配会永远匹配不上。统一用 `NormalizesShortOptions::commandTokenNames()`（`array_merge([getName()], getAliases())`，11 个生成命令都 use 这个 trait；`xqkeji` 索引命令不接选项，故不 use），两个扫描点是 `src/command/FormCommand.php:150`、`src/command/ElementCommand.php:138`。写成单一字面量或只认 canonical 名时，`xq:` 调用会让 `$foundCommand` 永远为假 → Tab/全局分组解析、element 的 `-c/-e/-r` 动作解析**静默降级**（不报错，只丢功能：实测 `tab=[]`、`global=[]`，而正确写法实测拿到完整分组），属于最难发现的那类 bug。
- 两处不认命令名的扫描无需改：`TableCommand::hasBareFootOption()` 只匹配 `--foot` token，`NormalizesShortOptions` 从 `argv` 切片后只按选项定义展开。
- 副作用（实测）：`composer list` 只在命令行尾多一个 `[xq:form]`，**不会**新增 `xq` 分组；但 `composer list xq` 这类按命名空间查询会多出一个可用命名空间 `xq`；`-h` / `help xq:form` 的 Usage 段多一行短别名（仍一屏可看完）。
- 文档同步：`DocCommand::describe()` 反射 `getAliases()` 写进 `commands.json` 的 `aliases`，`commands.md` 的「命令一览」多「短别名」列、每命令详情多「短别名」行；**改别名后重跑一次 `xqkeji:doc`**，不要手工编辑 docs/。
- 事件链路无关：`Plugin::command()` 记录的 `self::$name` / `$commandName` / `$packages` 全仓没有读取点，别名调用不破坏现有行为（`hasArgument('packages')` 那条针对内置命令的守卫照旧必要）。

## 命令索引 `composer xqkeji`（别名 `xq`）

- **入口**：`src/command/IndexCommand.php`（`setName('xqkeji')->setAliases(['xq'])`），注册在 `CommandProvider::getCommands()` 首位。
  清单反射自同一个 `CommandProvider`，**不要再手写一份命令列表**；新增生成命令后索引自动跟进（记得同步下节「命令速查」）。
- **为什么需要它**（实测 Composer 2.10.3 / PHP 8.5.12）：加之前 `composer xqkeji -h` 与 `composer xqkeji` 只有红框
  `Command "xqkeji" is not defined.` + 11 个裸命令名（**没有说明**、退出码 1、整段在 stderr）——`Application::doRun()` 的
  「命名空间回退」在 `-h` 这条路径上没渲染出清单；`composer list xqkeji` 有说明，但前面是 logo + 11 行全局选项，不算一屏索引。
- **索引必须惰性渲染**：Symfony `Command::__construct()` 末尾就调用 `configure()`，若在 `configure()` 里 `new CommandProvider()`
  （它会 `new IndexCommand()`）就是 构造 → configure → 构造 的无限递归，实测把 1.5G 内存打爆（`instanceof self` 的跳过来不及生效，
  判断发生在实例化之后）。所以本命令**不设 `setHelp()`**，改覆写 `getHelp()` 现算；`execute()` 复用同一个 `render()`，
  于是带不带 `-h` 输出一致。
- **`-h` 的全局选项噪音已掐掉**：覆写 `mergeApplicationDefinition(bool $mergeArgs)`，只在 `$mergeArgs === false`
  （`TextDescriptor::describeCommand()` 的调用形态）时跳过并入全局选项；`$mergeArgs` 为 `true`（正常执行的参数绑定）照旧 `parent::`，
  否则 `composer xqkeji` 会因定义里缺 `command` 位置参数报 `Too many arguments`。实测 `-h` 从 35 行降到 24 行。
- **命名空间无副作用**（实测）：`xqkeji` 不含 `:`，`extractNamespace()` 对它返回空 → `composer list xqkeji` 与 `--raw` 仍是 11 条生成命令，
  只有全量 `composer list` 多一行 `xqkeji [xq]`；`composer xqkeji 多余参数` 按 Symfony 默认报「No arguments expected」。
- 配套精简：`xqkeji:doc` 的 `setDescription` 从 79 字缩成「导出命令清单到 docs/commands.{json,md}」（过长会让索引说明列错位），完整说明仍在它的 `setHelp()`。

## 生成的文件布局（在目标模块目录下）

| 命令 | 主要产物 |
| --- | --- |
| `xqkeji:module` | 新模块目录（本地 `app/{module}` 或注册为 composer 包）；写菜单/语言 |
| `xqkeji:controller` | `controller/{Class}.php`（默认虚拟控制器，`-f` 才落地文件）；初始化 `config/acl.php`、`menu.php`（图标按名字自动推荐，`-i` 覆盖）、`zh_cn.php`；模块的 `config/scope.php` 显式列出该控制器时同步补登记动作 |
| `xqkeji:model` | `model/{Class}.php` |
| `xqkeji:action` | 控制器动作类；动作名写入语言文件；**动作键并入 `config/acl.php`**（acl 里没有该控制器时按 `admin/auth` 新建一格）并联动 `config/scope.php` |
| `xqkeji:form` | `form/{Class}.php`（继承 `Form`、`TabForm`（`-b`）或 `SearchForm`（`-s` 搜索表单，输入类元素带 `xq-s-字段,操作` 搜索规格、与 `-b/-g` 互斥））+ 所需 `form/element/{El}.php`；表单中文名入 lang |
| `xqkeji:table` | `table/{Class}.php`（继承 `Table`/`TreegridTable`，`-D` 加 `$isDrag`，**未传 `-D` 但列含 ordernum 自动等效 `-D`**；对**已存在**表格执行 `-D` 只补写/改写 `protected $isDrag = true;`，幂等不新建）+ `table/element/{El}.php`；`--foot=动作列表` 时另生成本表专属 `table/element/Foot{Class}.php`（继承 `ListFoot`、只声明 `$buttons`，见下节）；非 `-N` 时初始化 acl/menu/lang（**普通表默认动作集 `add/edit/admin/delete/change/b_delete`**，`b_delete` 必带：`ListFoot` 默认按钮为 `@AddButton` + `@BDeleteButton`，acl 不放行则点击无效），**控制器默认虚拟**（不落地 `controller/{Class}.php`，`-f` 才生成实体文件，树表例外；`-D`+ordernum 列时例外：复制 `src/example/src/controller/order/Admin.php` 模板落地 `controller/{表名蛇形}/Admin.php`，`$order=['ordernum'=>'asc']`，动作集加 `b_order`）；**默认同时用表格列自动派生同名 `form/{Class}.php`（`-F` 关闭，见下）** |
| `xqkeji:element` | 单个 `form/element/{Class}.php` 或 `table/element/{Class}.php`（可创建/修改/删除，交互选类型与项目列表） |
| `xqkeji:remove` | 删除 composer 模块（可选清理本地目录） |
| `xqkeji:path` | 把本地包目录注册为 path 仓库（便于本地联调）；链接/复制交给 Composer 的 `options.symlink`（`--copy` 写 `false`）；包未安装→`composer require`（走完整安装事件，含模块 `post-package-install` 钩子），包已安装→`composer update` 转本地；**装完校验 `vendor/{包}` 是否真指向本地目录，没指向就自动跑换来源阶梯 `update → reinstall →（包没装才）require → 删 vendor 目录 + install → 空提交换 reference`**（全程不用 `composer remove`，见下）；本地包无 `version` 时默认只在**宿主** `require` 写内联别名 `dev-<分支> as <系列>.x-dev`，不改本地包 |

表单/表格类里最核心的字段：`$name`（蛇形配置名）、`$el`（元素/列引用数组）、表格另有 `$foot`（操作栏）与可选 `$isDrag`（拖拽排序）。

**模块骨架目录**由 `xqkeji:module` 复制 `src/example/src/`（`Module::copyDirectory` 用 `RecursiveDirectoryIterator` + `SELF_FIRST`，空目录也会 `mkdir`，文件里的 `{MODULE_NAME}`/`{MODULE_CLASS}` 占位符自动替换）：`config/`（`acl.php`、`scope.php`、`menu.php`、`container.php`、`event.php`、`param.php`、`router.php`；出厂 `router.php` 只有形状注释——入口 `/` 由站点全局 `config/router.php` 声明（需扩展 ≥ 1.6.9），模块不注册 `/`；出厂 `scope.php` 返回空数组=该模块不做行级数据权限，写法见框架 README 的 `scope.php` 一节）、`controller/`、`event/`、`form/{element,template,validator}/`、`lang/`、`model/`、`table/{element,template}/`、`view/`。但有三个目录是 `xqkeji:table` 的**生成素材**、不随骨架复制（`Module::SKELETON_TEMPLATE_DIRS`）：`controller/tree/`、`controller/order/`、`table/element/tree/` — 里面带 `{CONTROLLER_NAME}` 占位符且类名与所在目录不符，只有建树表/拖拽表时由 `Table` 按表名替换后才落到正确位置。其中 **`form/validator/` 留给用户放自定义验证器**——生成命令不往这里写任何东西，也没有对应的子命令；包的 PSR-4 是 `xqkeji\app\{模块}\ => src/`（`src/example/composer.json`），所以放在这里的类命名空间即 `xqkeji\app\{模块}\form\validator\`。空目录靠一个 14 字节的 `.gitkeep` 占位（内容为 `*` + `!.gitignore`），复制时会一并带进新模块。

## 命令速查（一句话；精确参数见 docs/commands.json）

以下 `xqkeji:*` 全部可简写为 `xq:*`（等价调用，规则见上节「命令短别名」）。

- `xqkeji` — 一屏列出全部生成命令的作用（`composer xqkeji -h` / `composer xq` 同效，机制见上节）。
- `xqkeji:module {name} [-p 父目录] [-t 中文名]` — 创建/注册模块；不带 `-p` 建本地 `app/{模块名}`，带 `-p` 建 composer 包模块（只写模块名时包名自动补成 `xqkeji/xq-app-{name}`）。
- `xqkeji:controller {name} [-e 入口] [-a auth|login] [-A 动作列表] [-t 中文名] [-i 图标] [-f]` — 创建控制器 + 初始化 acl/menu/lang（菜单图标按名字自动推荐，见下节）。
- `xqkeji:use {name} [-m|-c|-f|-t]` — 切换当前模块/控制器，或设置 form/table 模式。
- `xqkeji:action {name} [-t 中文名]` — 创建控制器动作类；**预定义动作名统一小写**（`add`、`b_close`、`change_password`…，命令行大小写不敏感：`add`/`Add`/`ADD` 等价，匹配后规范为小写用于语言键与类名推导），生成的动作类文件仍为大驼峰（`add → Add.php`、`b_close → b/Close.php`），因为基类是大驼峰类名 `xqkeji\mvc\action\Add`、`xqkeji\mvc\action\b\Close`；自定义（非预定义）动作保持原始输入（须为标识符：字母开头，可含数字、`_`、`-`）。`admin` 动作交互式询问默认排序 `$order`（逐个输入字段 + asc/desc，可多组）与默认查询条件 `$conditions`（逐个输入字段/操作符(= <> > >= < <= like regex，默认 =)/值，可多组；纯数字按数字、其余按字符串），有设置才写入对应 `protected $order = [...]` / `protected $conditions = [['字段', '操作符', 值], ...]` 属性，留空/非交互不写。
- `xqkeji:model {name}` — 创建模型类。
- `xqkeji:form {name} [-e 元素...] [-b Tab] [-g 全局] [-s 搜索] [-a] [-r]` — 创建表单；`-s` 生成继承 `SearchForm` 的搜索表单（输入类元素自动带 `xq-s-` 搜索规格，见下；与 `-b/-g` 互斥）；`-a` 向**已存在**表单交互式追加元素、`-r` 从**已存在**表单交互式删除元素；带 `-e` 且末元素名不含 `submit` 时交互询问自动追加末尾按钮（普通表单 `@SubmitReset`，搜索表单 `-s` 为 `@SearchSubmit`）；**`-e` 不带值 = 交互循环逐个添加元素**（Tab 表单除外）。
- `xqkeji:table {name} [-e 列...] [-T 树] [-D 拖拽] [-N 不建控制器] [-f 建控制器文件] [-i 图标] [-F 不建表单] [-a] [-r] [--foot 按钮动作] [--no-check-all] [--no-pager]` — 创建表格；控制器默认虚拟、并默认顺带自动建同名表单（见下）；菜单图标按**表格中文名**（建表时询问）/表名词根自动推荐，`-i` 覆盖（见「菜单图标」节）；`-a` 向**已存在**表格交互式追加列、`-r` 从**已存在**表格交互式删除列；对已存在表格单独执行 `-D` 只补写 `protected $isDrag = true;`（幂等，不新建）；带 `-e` 时首列自动规范为 `Id`、末列名不含 `delete` 时交互询问自动追加 `@EditDelete`；`-D` 时若无 ordernum 列且其他有效列（非 ordernum/Id/含 delete）≥2 个，交互询问自动补 `@Ordernum` 为最后数据列（`@EditDelete` 之前）；`-D`+ordernum 列同时具备时（**未传 `-D` 但列含 ordernum 会自动等效 `-D`**：表格类同样写入 `$isDrag = true`，无需用户再补设置一次）：acl.php/zh_cn.php 自动加入 `b_order`（批量排序）动作，并复制模板 `src/example/src/controller/order/Admin.php` 生成 `controller/{表名蛇形}/Admin.php`（`$order=['ordernum'=>'asc']`，已存在跳过）；**`-e` 不带值 = 交互循环逐个添加列**（结束后执行上述首尾规范化，树表除外）。
- `xqkeji:element {name} [-c|-e|-r] [-y 类型] [-l 项目] [-D 默认] [-m 模型] [-f 过滤器] [-t 验证规则]` — 创建/修改/删除单个元素。`-f/-t` 仅表单元素生效（写入 `protected $filters` / `protected $vt`），表格模式会提示并忽略，`select_`/`ListSelectModel` 空子类不写这两个属性。
- `xqkeji:remove {name} [-p 路径] [-f]` — 删除模块。
- `xqkeji:path {package} {path} [--copy|--no-update|--require|--local-alias|--no-alias]` — 注册本地 path 包；**包未安装自动 `composer require`（触发安装事件），已安装则 `composer update`，随后校验 vendor 是否真指向本地目录、没指向就自动跑换来源阶梯（`update` → `reinstall` → 删 vendor 目录 + `install` → 空提交换 reference）**，`--require` 可强制；版本别名默认写进**宿主** `require`（`--local-alias` 才改本地包，`--no-alias` 完全不做），见下节。
- `xqkeji:doc [-o 输出目录]` — 反射导出 `docs/commands.json` + `commands.md`。

## `xqkeji:table` 细则（终端 help 已精简为一屏概览，完整规则以此为准）

命名大小写转换、`@base` / `~本模块` 引用形式见上「命名与引用约定」；`-a`/`-r`、`-F` 自动派生表单、`-f` 虚拟控制器、`--foot`、`-i` 图标各有专节（下方）。这里收录终端 help 精简掉的分支与幂等语义。

- **`-e` 的三种写法**：`-e id,Username`（逗号分隔）、`-e id -e Username`（可多次，`multiple values allowed`）、只给 `-e` 不带值 → 交互循环逐个加列（每次问列名，留空结束，加入后问是否继续）。值可引号包裹并在逗号后留空格 `-e "User Name, Login Time"`；**不加引号时逗号后不能有空格**，否则被 shell 拆成多个参数。`--no-interaction` 下走交互循环会报错退出。
- **树表 `-T` 忽略 `-e`**：改用内置默认列（首 `@Id`、尾 `~EditDelete{表}`），因此交互循环与下面的首尾规范化都不作用于树表；`-T` 同时不支持 `--foot`（底栏由 tree 模板生成）。
- **首尾自动规范化**（带了 `-e` 才做，元素先统一解析成 `@/~` 引用再判断）：**首列**必须是主键 `Id`——列表已含 `Id` 但不在首位 → 自动移到首位；完全不含 → 按 `xqkeji:element` 流程创建/复用 `Id` 并插到首位（**不询问**）。**末列**元素名不含 `delete` → 交互式询问是否追加操作列 `@EditDelete`（默认追加；非交互直接追加并提示）。
- 新建元素会询问中文名，已存在的元素不询问；`select_` 前缀列免选类型、生成继承 `ListSelectModel` 的空子类，`-a` 追加时同样适用。
- **`-D` 只多做一件事**：表格类仍继承 `Table`，额外生成 `protected $isDrag = true;`。序号列（`ordernum`）是拖拽排序的前端依赖（新顺序提交到 `/b-order`）：
  - **自动等效 `-D`**：未传 `-D`，但最终列里含名称为 `ordernum` 的元素（`@Ordernum` / `~OrdernumXxx`）→ 同样写 `$isDrag = true`，且与下面 `b_order`/`Admin.php` 链路**同开同关**，无需再补一次设置。
  - **自动补 `@Ordernum`**：`-D` 且列中【没有任何】`ordernum` 元素、其他有效列（排除 ordernum / Id / 名含 delete 的操作列）≥ 2 个 → 交互式询问是否把 `@Ordernum`（base 元素）加为最后一个数据列：末列已是删除类操作列时插在其**前**（`@EditDelete` 之前），否则插到末尾（之后仍走 `@EditDelete` 询问）；非交互默认添加并提示；已有 `ordernum` 列则不询问、不挪位置。
  - **`b_order` 动作**：`-D` 与 `ordernum` 列**两者同时具备**才生效 —— `acl.php` 动作集追加 `b_order`（`add/edit/admin/delete/change/b_delete/b_order`），`zh_cn.php` 写 `{模块} {控制器} b_order title/success/failed` 与 `{模块} module {控制器} b_order auth`（中文名「批量排序{控制器}」）；`-N` 时不涉及 acl/lang。
  - **`Admin.php` 模板**：同上条件复制 `src/example/src/controller/order/Admin.php` → `controller/{表名全小写蛇形}/Admin.php`（继承 `xqkeji\mvc\action\Admin`、`protected $order = ['ordernum' => 'asc']`），占位符 `{MODULE_NAME}`/`{CONTROLLER_NAME}` 自动替换，**目标已存在则跳过不覆盖**；该动作类目录与虚拟控制器并存（`-f` 的实体文件仍按 `-f` 自己的规则生成）。
  - **对已存在表格执行 `-D`**（可只传表名，不需要 `-e`）：不新建表格，幂等补写 `$isDrag` —— 无该属性则在 `$el` 前插入 `protected $isDrag = true;`；`$isDrag = false` 改为 `true`；已是 `true` 跳过。树表执行 `-D` 会提示并跳过（`TreegridTable` 自带拖拽）。
  - `-D` 与 `-T` 互斥：带 `-T` 时忽略 `-D`。
- **`-N`**：只建表格类与元素，跳过控制器创建与 `acl.php`/`menu.php`/`zh_cn.php` 初始化；树表还同时跳过模型类与集合初始化。
- **`-f` 只影响普通表格**：树表始终复制 `controller/{表名}/` 下的动作类（`admin`/`add`/`move` 等），因为拖拽与懒加载动作依赖实体文件。
- **普通表默认动作集** `add/edit/admin/delete/change/b_delete`（与 `xqkeji:controller` 一致），`b_delete` 必带：base 的 `@Foot` 默认渲染「添加 + 删除」，前端 `xq-batch` 把选中行 POST 到 `…/{控制器}/b_delete`，acl 不放行则按钮点了无效。
- **`-a` 与 `--foot` 的区别**：`-a` 维护的是**列**（`$el` 里的列元素），`--foot` 维护的是**底部操作栏按钮**（`$foot`）；两者都只动当前模块自己的文件，绝不写回 base。

## `xqkeji:form` 细则（终端 help 已精简，完整规则以此为准）

- **前提**：先用 `xqkeji:use` 切到目标模块；表单类落 `form/{Class}.php`、元素落 `form/element/{Class}.php`，建完自动切到**表单模式**。表单名自动转大驼峰（`user_login` → `UserLogin`），`$name` 用蛇形。
- **`-e` 的三种写法**：`-e Username,Password`（逗号）、`-e Username -e Password`（可多次）、只给 `-e` 不带值 → 交互循环逐个加元素（每次问名称，留空结束，加入后问是否继续）。值可引号包裹并在逗号后留空格 `-e "User Name, Login Time"`；**不加引号时逗号后不能有空格**（会被 shell 拆成多个参数）。`--no-interaction` 下走交互循环会报错退出；**Tab 表单（`-b`/`-g`）不支持交互循环**。
- **末尾按钮自动追加**（带了 `-e` 才做）：元素先统一解析成 `@/~` 引用，若**最后一个元素名不含 `submit`**（大小写不敏感）→ 交互式询问是否追加末尾按钮（默认追加），非交互直接追加并提示。按钮按表单类型区分：**普通表单 `@SubmitReset`（提交/重置），搜索表单 `-s` 为 `@SearchSubmit`**；末元素已含 submit（如 `@SearchSubmit`）不询问；**Tab 表单不做此检查**（结构不同）。
- **`select_` 前缀元素**：蛇形 `select_dept` 与驼峰 `SelectDept` 等价（内部统一转蛇形后判断前缀），自动创建**继承 `xqkeji\form\element\SelectModel` 的空子类**（类名转大驼峰，类体为空、行为由基类提供、**不询问中文名**），表单中以 `~SelectDept` 引用；base 或当前模块已有同名元素时直接按 `@/~` 引用、不重复创建。
- **Tab 表单 `-b`**：继承 `TabForm`；`-b "基本信息"` 开一个分组，**其后的 `-e` 元素归入该组**，可多次；Tab 英文名自动生成 `{表单名小写下划线}_tab{序号}`（`user_tab1`、`user_tab2`），中文名加不加引号均可。`-g/--global` 使其后的 `-e` 落在 **Tab 之外的全局区**（`-b … -e … -b … -e … -g -e submit_reset`）。
- **搜索表单 `-s`**：`use xqkeji\form\SearchForm` + `extends SearchForm`，自带 `$attrs`（`method=get` + `d-flex` 行内排版）；目录、`$name` 蛇形、`@/~` 引用、`select_` 约定、中文名入 lang、自动切表单模式**均与普通表单相同**。与 `-b/-g` **互斥，同时指定报错退出**（基类只能有一个）。**与同名普通表单会因类文件同名冲突**（`form/{Class}.php` 已存在则报错），建议起名 `{控制器}Search`。元素规格与 `xq-s-`/`@search` 规则见下「搜索表单 `-s` 与 `xq-s-` 元素规格」。
- **`-a`/`-r`**：见下「`-a` 追加 / `-r` 删除元素」专节（`-a` 与创建互斥、只插入不新建表单；`-r` 不能与 `-e/-b/-g/-a/-s` 同用）。

## `xqkeji:element` 细则（终端 help 已精简，完整规则以此为准）

- **落点由当前模式决定**：先 `xqkeji:use -f`（表单模式 → `form/element/`）或 `-t`（表格模式 → `table/element/`）。元素名自动转大驼峰（`user_name` → `UserName`）。
- **动作**：不传 `-c/-e/-r` 时默认执行**创建**；`-e` 修改已存在元素（`-y=Select` 直接改类型，`-y` 不带值弹选择列表）；`-r` 删除会要求确认。
- **`-y` 不带值 = 强制弹出类型选择列表**；`-y=类型名` 直接指定。
- **选项类元素（Select/Check/Radio）**：`-l` 项目列表，格式 `值1|文本1,值2|文本2`，**也支持 `值=文本` 分隔符**；`-D` 默认值；`-m` 指定模型名（项目列表由模型动态加载，**需交互设置字段名**）。Select 自动 `class => 'form-select'`；Check/Radio 自动 `template => '@check'`。
- **`placeholder` 由类型 + 中文名自动派生（仅表单元素）**：`Text`/`TextArea`/`Number`/`Email`/`Password` → `请输入{中文名}`，`Select`/`SelectPicker`/`Date`/`DateTime` → `请选择{中文名}`；其余类型（Check/Radio/Submit/Hidden/Csrf/Div/Html/Label/Button/Status/Tinymce/File…）**不写**该键，`$text` 为空时也不写。规则的唯一实现是 `Element::formPlaceholder()`——`Element::buildFormAttrs()`（`xqkeji:element`）与 `Form::generateElementContent()`（`xqkeji:form` 顺带新建的 Text 元素）共用，改文案只改这一处；没有命令行开关。派生值进单引号字面量前过 `Path::escapePhpString()`。副作用是好事：`xqkeji:element -e` 整文件重写后提示词随新中文名自动刷新，不再像先前那样把手加的 `placeholder` 抹掉。表格元素（`style => min-width:200px`）不受影响。
- **`-f/--filters`（仅表单元素）** 写入 `protected $filters = [...]`：多个用逗号分隔（`trim,upper`），**带参数的过滤器用 `名称=>参数1|参数2`**（`replace=> |-`、`regex=>/^a$/`、`remove=>ab`）。完整可选值（24 项）：`absint`、`alnum`、`alpha`、`bool`、`email`、`float`、`int`、`lower`、`lowerFirst`、`regex`、`remove`、`replace`、`special`、`specialFull`、`string`、`striptags`、`trim`、`upper`、`upperFirst`、`upperWords`、`url`、`html`。只传 `-f` 不带值时交互输入，**直接回车默认 `string`**。
- **`-t/--vt`（仅表单元素）** 写入 `protected $vt = [...]`，规则名**一律带 `$` 前缀**（命令行可省略，生成器自动补）：无选项的规则写成字符串 `'$required'`，带选项的规则写成 `'$规则名' => ['名称' => 值, ...]`（与 `$filters` 同形）。命令行格式：多条用分号、选项段用冒号、多个选项用竖线且写成 `名称=值` —— `required;email` → `[ '$required', '$email' ]`；`min:min=10|included=true` → `[ '$min' => ['min' => 10, 'included' => true] ]`。**值的字面量**：纯数字裸写；`true` / `false` / `null`（大小写不敏感）裸写成布尔/空值；其余按字符串加引号（与 admin 动作的 `$conditions` 一致）。旧的 `[['required']]` 子数组写法已废弃；冒号后必须是 `名称=值`，位置参数写法（如 `min:6`、`min:6|10`）直接报错。选项值里含 `|`（如正则的交替）会被命令行切开，这类规则请在元素类里手写。只传 `-t` 不带值时交互输入，**留空则不写该属性**。
- **长度 / 取值范围用 `$min` 与 `$max`（框架没有 `length` 验证器）**：`'$min' => ['allowEmpty' => false, 'min' => 10, 'mode' => 'length', 'included' => true]`，`$max` 同形（把 `min` 换成 `max`）。选项含义：`min`/`max` 边界值；`mode` 默认 `'length'` 比**字符串长度**，`'number'` 比**数值大小**；`included` 是否包含边界（`true` 为 `>=`/`<=`，`false` 为 `>`/`<`）；`allowEmpty` 空值是否跳过校验。命令行写法：`-t "min:min=10|mode=length|included=true"`。
- `-f`/`-t` 未传时生成的元素类**不含**这两个属性（保持原有行为）；**表格模式（`xqkeji:use -t`）下传 `-f`/`-t` 会提示并忽略**；表格侧 `select_` 前缀与显式 `-y=ListSelectModel` 生成继承 `xqkeji\form\element\ListSelectModel` 的空子类（无 `$name`/`$text`/`$attrs`、不询问中文名），**也不写这两个属性**；表格模式下 `-e` 修改 `select_` 元素同样覆盖重写为空子类。

## `xqkeji:action` 预定义动作全表与 `admin` 的 `$order`/`$conditions`

动作建在**当前控制器**下（先 `xqkeji:use {模块}` + `xqkeji:use {控制器} -c`）。`-t 中文名` 写进 `lang/zh_cn.php` 的 `title`/`success`/`failed`/`auth` 四条键。动作名还会**并入 `config/acl.php`**（先前只写语言文件，动作类生成了但 acl 里没这一格，访问就是「没有找到,请检查acl.php文件」的 404，与 `--help` 的承诺不符）——走 `Controller::mergeControllerActions`：acl 已有该控制器就在原入口/原类型那一格取并集，找不到就按 `admin/auth` 新建；模块的 `config/scope.php` 若显式列出了该控制器，同一次调用里联动补登记（见上一节）。

- **预定义动作（统一小写；命令行大小写不敏感，命中后规范为小写用于语言键与类名推导）**：

  `add` 添加、`admin` 管理、`captchadata` 验证码图片、`captchacheck` 验证码校验、`change` 修改、`delete` 删除、`display` 查看、`edit` 编辑、`emailcode` 邮箱验证码、`export` 导出、`getoption` 获取选项、`login` 登录、`logout` 退出登录、`publish` 发布、`reg` 注册、`reset` 重置、`submenu` 子菜单、`subnode` 子节点、`b_close` 批量禁用、`b_delete` 批量删除、`b_open` 批量启用、`b_order` 批量排序、`change_password` 修改密码、`update_config` 更新配置、`update_statics` 更新静态文件、`twofactor` 二次验证、`twofactorcheck` 二次验证探测、`twofactorunbind` 解绑二次验证

- **预定义动作**继承 `xqkeji\mvc\action\` 下对应基类，生成**空类体**（行为完全由基类提供，**不要重写 `run()`**）；未收录的自定义动作名继承 `xqkeji\mvc\Action`，需自行实现 `run()`，动作名保持原始输入不规范化。
- **类文件路径**始终大驼峰，名含 `_` 或 `-` 时第一段变子目录：`add` → `Add.php`、`b_close` → `b/Close.php`、`change_password` → `change/Password.php`（因为基类名也是大驼峰 `xqkeji\mvc\action\Add`、`xqkeji\mvc\action\b\Close`）。
- **`admin` 动作额外交互**（其他动作没有这两问）：
  - **默认排序 `$order`**：逐个输入排序字段名（如 `ordernum`，留空跳过）与该字段排序方式（`asc`/`desc`，默认 `asc`），可继续加多个字段（同名重复设置会被覆盖）；有设置才写入 `protected $order = ['字段' => 'asc|desc', ...];`，未设置不写该属性；**非交互直接跳过**。
  - **默认查询条件 `$conditions`**：逐个输入三元组——字段名（如 `pos_id`，留空跳过）、操作符（`= / <> / > / >= / < / <= / like / regex`，默认 `=`）、值（**纯数字按数字写入，其余按字符串**），可继续加多条；有设置才写入 `protected $conditions = [['字段', '操作符', 值], ...];`（如 `[['pos_id', '=', 4], ['status', '=', 1]]`），未设置不写；**非交互直接跳过**。

## `xqkeji:controller` 入口与配置矩阵

- **默认动作集及中文名**（不带 `-A`/`-s` 时）：`admin` 管理、`add` 添加、`edit` 编辑、`delete` 删除、`change` 修改、`b_delete` 批量删除。
- **入口（`-e`）决定写哪些配置**：

  | 入口 | ACL | menu.php | zh_cn.php | 说明 |
  | --- | --- | --- | --- | --- |
  | `admin`（默认） | ✔ | ✔ | ✔ | 完整后台控制器：权限 + 菜单 + 语言 |
  | `member` / `teacher` 等自定义入口 | ✔ | ✘ | ✘ | 只更新 ACL，不处理菜单与语言 |
  | `guest` | ✔ | ✘ | ✘ | 直接把控制器和动作写入 ACL，**不区分 auth/login**（`-a` 无效），默认动作 `index` |

- **`-a/--auth` 只有 `auth`（默认，需授权）与 `login`（需登录）两个值**，`guest` 入口忽略它。
- **短参数区分大小写**：`-A` 与 `-s` 都是 `--actions`（可多次 `-A admin -A delete` 或逗号 `-A admin,delete`），**`-a` 是 `--auth`**。
- **`-t 中文名`** 用于菜单标题与语言键（`-t 学期` → 菜单「学期管理」、语言「添加学期」等）。
- **`-f/--file`** 才生成实体文件 `controller/{Class}.php`（继承 `xqkeji\mvc\Controller`）；**默认虚拟控制器**——只要 `acl.php` 里有该控制器与动作定义，框架按约定解析动作即可生效。
- **菜单图标**：`-i` 显式指定 > 中文名关键词 > 名词根 > `crc32` 兜底池；只在**确认新增菜单项后**执行，已存在的 url 命中即 return，手工改过的图标不会被覆盖。详见「菜单图标自动推荐」。

### `config/scope.php` 与 acl 的联动（`src/Scope.php`）

框架侧的要求是「控制器一旦纳入行级数据权限，`acl.php` 里它的每个方法都要在目录里占一格」——授权面板按方法格出行，目录里缺的那格永远设不了档。所以 `Controller::updateAclConfig` 写完 acl 就调 `Scope::syncActions`，`xqkeji:controller`、`xqkeji:action`、`xqkeji:table`（含 `-T`/`-D`/`--foot`）三条路都经过这一个写入点，命令侧不再各写一份。

- **只有「显式列出」才写盘**：`config/scope.php` 存在 → 该入口的值是数组 → 数组里没有整数键 `true` 基线 → 这个控制器已被列成数组，四条都满足才把新动作名追加进它的成员列表（追加整数键成员，等价 `'动作' => true`）。
- **其余形态一律不动文件**：文件不存在；入口值是 `true`/`false`/范围名字符串；入口或控制器数组带基线记号 `true`（新增成员自动生效）；控制器值 `false`（显式不受管）或字符串（锁死单档，不进授权面板）；`guest` 入口（框架编译 scope 时跳过游客）。
- **入口开着但控制器没声明**：打印一行 `⊘ 数据权限：控制器 'x' 未在 scope.php 的 'admin' 里声明` 然后跳过。要不要纳入这个控制器由人决定，生成器不擅自给它开数据权限。
- 动作名照 acl 那一批原样写入，不做大小写转换；改写整份文件，出厂模板里的注释会丢——与 `acl.php` 的既有行为一致。
- **开启数据权限没有命令行开关**：手改 `config/scope.php`（三层写法、整数键基线、自定义范围类见框架 README 的 `scope.php` 一节）。

## `xqkeji:module` / `remove` / `model` / `use` / `doc` 要点

- **`xqkeji:module {name}`**：本地模块（如 `home`）建到当前项目 `app/{模块名}/`；composer 包模块**必须** `-p` 指定包根父目录（包落在 `父目录/<包短名>/`），创建包目录后自动软链接进 vendor，并从包名提取模块名（`xq-app-home` → `home`）。**只写模块名 + `-p` 时按家族约定把包名补成 `xqkeji/xq-app-<模块名>`（`Path::packageName`）并打印推导提示**——从前这条组合会静默丢掉 `-p`，把包建进宿主的 `app/`。模块名只能小写字母、数字、下划线。**只剥 `xq-app-` / `xq-res-` 两种前缀**（`xq-com-` 已下线，不再识别），剥完不是合法模块名的包名（`xq-com-old`、`xq-app-edu-old`）**直接报错、不创建目录**——从前那样会写出 `namespace xqkeji\app\xq-com-old\...` 这类非法 PHP。**无前缀的包短名（`xqkeji/tool`、`xqkeji/xq-tool-bad`）同样拒建**：形态上合法，但插件按 `xq-app-`/`xq-res-` 判定模块，登记不上、也不跑 `extra` 钩子，造出来是死包。`-t 中文名` 写进 `menu.php` 与 `lang/zh_cn.php`。创建后自动设为当前模块。选项可放任意位置，`-t值` / `-t 值` / `-t=值` / `--title=值` 等价（由 `NormalizesShortOptions` 归一）。包模块做好后要让宿主按本地路径安装，用 `xqkeji:path`。
- **`xqkeji:remove {包名}`**：清掉四处痕迹——宿主 `composer.json` 的 `require` 与 path repository、`config/composer.php` 的模块映射、vendor 里的软链接（`composer remove` 只清第一处和 vendor 包本体）。删 path 仓库**按「仓库键即包名，或 url 末段正是包短名」判定**，目录还在时再核对其 `composer.json` 的 `name`（防同短名不同厂商）；`../xq-app-home-admin`、`../backup/xq-app-home-2024` 这类只是名字含包前缀的无关仓库**不再被牵连**（旧实现按 url 子串匹配会一起删）。含 `*` 的通配仓库覆盖多个包，不按单包删除；`repositories` 保持宿主原有的数组/对象形式。`-p` 指定包所在父目录时**先核对那个目录里 `composer.json` 的 `name`**，匹配才删源码目录；不匹配只警告并要求**单独确认，这条安全确认 `--force` 跳不过**。`-f/--force` 只跳过常规确认。
- **`xqkeji:model {name}`**：建在**当前模块**的 `model/` 下（先 `xqkeji:use` 切模块），产物是 `namespace app\{模块}\model` 下继承 `xqkeji\mvc\model\Model` 的**空子类**（字段与方法按框架约定由基类提供）。名只能字母开头 + 字母/数字/下划线，`user_type` / `UserType` 等价（自动转大驼峰）；**同名文件已存在会报错，不覆盖**。
- **`xqkeji:use`**：上下文（当前模块 / 当前控制器 / 当前模式 form|table）持久化在 `runtime/composer/context.php`。不带参数 = **显示**当前上下文；默认 `-m` 切模块（可省略）；`-c` 切控制器（**要先有当前模块**）；`-f` 表单模式、`-t` 表格模式（决定 `xqkeji:element` 落到哪个目录）。控制器名支持 `user_type`（自动转 `UserType`）。`-f/-t/-c` 同时给出时**只执行一件**，优先级顺序为表单模式 → 表格模式 → 控制器。`xqkeji:form` 建完自动切表单模式、`xqkeji:table` 建完自动切表格模式。
- **`xqkeji:doc [-o 目录]`**：反射各命令**活的** `configure()`（name/description/source/arguments/options/help）产出 `commands.json` + `commands.md`，自动过滤 Console 全局选项（`--help/--quiet/--verbose/--version/--ansi/--no-ansi/--no-interaction`）；默认输出目录由本命令文件位置定位到**插件仓库根**的 `docs/`，与在哪个工程运行无关。`-o` 的取值**先按当前工作目录归一为绝对路径**（词法折叠 `.`/`..`，目录可尚不存在），落在插件仓库与当前工程之外时打印一行提示并给出真实写出位置——文件只会是 `commands.json` / `commands.md` 两个固定名字，不会覆盖别的东西。**不要手工编辑 docs/**。

## `-a` 追加 / `-r` 删除元素（form/table）行为要点

- 先读取当前模块已有的 `form/{Class}.php` / `table/{Class}.php`，列出 `$el` 现有元素（编号）。
- 输入编号 = 在该元素**之后**插入；`0` 或回车 = 插到**第一个元素前面**；选中 Tab 分组会进入该 Tab 内部再选位置。
- 新元素走 `xqkeji:element` 的创建流程（终端交互弹类型/项目列表）；`select_` 前缀直接生成 SelectModel 子类；同名已存在则按 `@/~` 复用不重建。
- 用文本偏移方式写回 `$el`（`src/ElInsertTrait.php`），只插一行引用、保留文件其余内容与手工编辑。`-a` 只插入，不新建表单/表格、不涉及控制器/acl/menu/lang。
- 目标是 `SearchForm` 子类时：现有数组项按 `@X name='xq-s-…'` 展示；新元素若为输入类会同样询问【搜索字段/搜索操作】并插入数组项（见下节），无输入控件仍插纯引用。
- **`-r/--remove` 删除元素引用**（`Form::removeElementsFromForm` / `Table::removeElementsFromTable`，底层 `src/ElRemoveTrait.php`）：按编号列出 `$el`（Tab 分组显示为 `[Tab] 名称（n 个元素）`，其内部元素递归编号为 `父.子`，如 `2.1`；搜索表单数组项显示为 `@X name='xq-s-…'`），接受**逗号分隔的多个编号**一次删除多条（`3` 或 `2,5.1`；留空取消，非法编号报错不落盘）。删除是按【整行文本区间】移除引用行（`elDeleteRegions` + `elApplyDeletes`），文件其余属性、注释与手工编辑原样保留；选中 Tab 分组编号即删掉整个分组，此时其内部元素的区间会被自动丢弃以免重复删。
- `-r` 与创建/追加互斥（form 侧不能与 `-e/-b/-g/-a/-s` 同用，table 侧不能与 `-e/-T/-D/--foot/-a` 同用），只动当前模块的这一个表单/表格文件，**不碰 acl.php/menu.php/zh_cn.php**、不反向删除控制器，也不会同步删掉同名配套表单里的引用（需另跑一次 `xqkeji:form {表} -r`）。
- `-r` 的元素类文件清理是**可选、默认不删**：被删引用若为 `~本模块元素`，会在当前模块 `form/*.php` 与 `table/*.php` 全文复查 `~元素名` 是否还有引用（表格的 `$el` 与 `$foot` 都算，靠负向前瞻避免 `~User` 命中 `~UserName`）；仍被引用则打印提示并保留，确认全无引用才询问是否顺带删除 `form/element/{X}.php` / `table/element/{X}.php`。`@base` 元素永不删。

## 搜索表单 `-s` 与 `xq-s-` 元素规格

`xqkeji:form {name} -s` 生成继承 `xqkeji\form\SearchForm` 的搜索表单（GET 提交，生成类自带 `$attrs = ['method'=>'get','class'=>'d-flex …']`），与 `-b/-g` 互斥。搜索表单的输入元素必须声明搜索目标：

- `$el` 条目写成数组项：`[ '@SearchKey', 'name' => 'xq-s-username|fullname,like' ]`；`xq-s-` 前缀固定，`|` 表示多字段“或”搜索，`,op` 为搜索操作。无输入控件（类名链尾含 submit/reset/button/hidden）仍写纯字符串引用。
- **`@search` 模板**：搜索表单的输入元素统一用模板 `@search`（小写）。建 `-s` 表单时**新建**的元素类（含 select_ 子类）类体内写 `protected $template = '@search';`；**复用**的既有元素（`@X`/已有 `~X`，及 `-a` 追加）不改类文件，在 `$el` 数组项内联 `'template' => '@search'`；继承链已声明 `@search`（如 base SearchKey）则两者都省略。
- **操作符用词别名**（符号 `= < >` 等会污染 GET URL）：`eq`(=) `ne`(<>) `gt`(>) `gte`(>=) `lt`(<) `lte`(<=) `in` `nin` `regex` `like`。
- 规格来源优先级：**内联** `-e "元素=字段|字段,op"`（免询问）> **交互两问**（字段默认=元素名蛇形，**select_ 前缀元素去掉 `select_` 再补 `_id`**，如 `select_section` → `section_id`；操作默认：文本类元素 Text/Textarea/SearchKey 为 `like`，其余 `eq`）> **非交互默认值**（打印提示，等价直接回车）。内联规格可省略 `,op`、可带 `xq-s-` 前缀；非法则报错回退交互/默认。
- 搜索表单末尾自动追加的按钮与普通表单不同：`-s` 表单补 **`@SearchSubmit`**（base 的搜索按钮），普通表单补 `@SubmitReset`；末元素已含 `submit` 时不询问。
- 实现：`Form::buildSearchEntry`（判定+询问）、`Form::parseSearchSpec`（内联解析）、`Form::elementClassChain`（沿 `class X extends Y` 上溯判定），`ElInsertTrait::elInsertRef` 支持数组项多行插入。

## 建表格时控制器默认虚拟（`-f` 才落地实体文件）

`xqkeji:table` 建普通表格时，控制器默认走【虚拟控制器】：不生成 `controller/{Class}.php`，只初始化 `acl.php`/`menu.php`/`zh_cn.php`——只要 acl 里有该控制器与动作定义，框架即按约定解析动作、控制器即“存在”。与 `xqkeji:controller` 的“默认虚拟、`-f/--file` 才落地文件”一致。

- 需要实体文件时加 `-f`/`--controller-file` → 生成继承 `xqkeji\mvc\Controller` 的 `controller/{Class}.php`。
- 仅作用于普通表格；**树表例外**：树表仍会复制 `controller/{表名}/` 下的动作类（admin/add/move…），因其拖拽/懒加载动作依赖实体文件。
- `-N`（完全不建控制器、不写 acl/menu/lang）与 `-f` 语义互斥：带 `-N` 时不进入控制器初始化分支。

## 建表格时自动派生同名表单（`-F` 关闭）

`xqkeji:table {name} -e 列...` 建完表格后，**默认**会用同一批列再创建一个同名表单 `form/{Class}.php`（`Table::createTable` → `Table::deriveFormElements` → `Form::createForm`）：

- 从表格列中剔除“仅表格”元素（蛇形匹配）：`id`、`create_time`、`create_date`、`update_time`、`update_date`、`edit_delete`、`delete`、`view_delete`；剩余列按原序作为表单元素，末尾追加 `submit_reset`（base 模块的提交/重置按钮，引用 `@SubmitReset`）。
- 例：`-e id,name,select_dept,select_term,status,ordernum,create_time,edit_delete` → 表单元素 `name, select_dept, select_term, status, ordernum, submit_reset`。
- 表单与表格**同名并共享控制器/中文名**（lang 键 `{模块} module {名蛇形}` 一致），元素中文名在建表时已写入 lang，所以建表单过程一般不再重复询问；`select_` 前缀列照常生成 SelectModel 子类。
- 边界：`-e` 未传列、或列全部是“仅表格”元素 → 无可用表单列，**跳过**建表单；`-F/--no-form` 强制不建；`-N` 只影响控制器不影响自动建表单（要都跳过用 `-N -F`）。自动建表单后模式仍回到 table。

## 表格底部操作栏按钮 `--foot`（每表一份，不改 base 的共享 foot）

框架底栏由 `xqkeji\form\element\ListFoot` **自己渲染**（`<tfoot>` → 全选 → `d-flex` 容器 → `me-auto` 按钮组 → 分页条），子类只声明三个属性：

```php
class FootEmail extends BaseListFoot
{
    protected $name = 'list_foot';                    // base 各 foot 都用这个名，不必每表唯一
    protected $buttons = ['@AddButton', '@BDeleteButton', /* 或内联 $Button 条目 */];
    protected $checkAll = [];                         // 省略=保留全选框；写成 [] 即关掉
    protected $pager = [];                            // 省略=保留分页条；写成 [] 即关掉
}
```

历史上 base 里是 `Foot → Toolbar → AddDelete` 三级共享类，加一个按钮只能改 `AddDelete`（全站表格跟着变，且写在 vendor 里 `composer update` 就丢），所以还有 `FootExport`/`FootOnlyDelete` 这类“按钮组合变体”。现在 `Toolbar`/`AddDelete` 已不存在，`--foot` 直接为这张表生成一份 `Foot{表}` 子类。

- `xqkeji:table {表} --foot=add,b_delete,export`（建表时）/ `xqkeji:table {表} --foot=export`（**已存在**表格）；`--foot` 不带值 = 交互循环录入动作名，`--no-interaction` 下必须给列表。
- 产物：本模块 `table/element/Foot{Class}.php`（只声明 `$buttons`，需要时才带 `$checkAll = [];` / `$pager = [];`）；表格类 `$foot` 改写为 `'~Foot{Class}'`（无 `$foot` 属性时在 `$el` 前补写）。此后这张表加/减按钮只动这一个文件。
- `$buttons` 条目两种写法：动作在 base 已有按钮元素时**直接引用**（`Table::FOOT_BASE_BUTTONS`：`add→@AddButton`、`b_delete→@BDeleteButton`、`export→@ExportButton`）；其余（`b_open`/`b_close`/`b_order`/自定义动作）**内联** `['$Button','name'=>动作,'attrs'=>['value'=>文案,'class'=>'btn btn-X me-1 行为类']]`。`--foot` 的条目两种写法都收：既可写动作名，也可直接写 base 按钮元素名（`AddButton`/`BDeleteButton`/`ExportButton`，大小写不敏感、可带 `@`，等价于对应动作）。base 的 `EditButton`/`ViewButton`/`DeleteButton` 是操作列的 `btn-sm` 小按钮（`~EditDelete` 用），写进 `--foot` 会被拒绝（`Table::FOOT_COLUMN_BUTTONS`）。
- **`name` 就是控制器动作**——`xq-res-admin-page` 的 `xq-batch` 会把选中行 POST 到 `…/{controller}/{name}`（`xq-url` 可覆盖），所以生成器同时把动作并入 `config/acl.php` 并补 `zh_cn.php` 的 title/success/failed/auth（`Controller::mergeControllerActions`：读原动作列表取并集写回，不覆盖已有；`Lang::set` 只在键缺失时赋值）。
- 内置词表 `Table::FOOT_BUTTONS`：`add 添加(primary/xq-add)`、`b_delete 删除(danger/xq-batch)`、`b_open 启用(success/xq-batch)`、`b_close 禁用(secondary/xq-batch)`、`b_order 排序(info/xq-batch)`、`export 导出(warning/xq-export)`。未收录的动作名会问【按钮文案】与【前端行为类】（`FOOT_BEHAVIORS`：`xq-batch/xq-add/xq-edit/xq-view/xq-delete/xq-copy/xq-export/空`），非交互默认 `动作名 + xq-batch`。动作名统一小写、`-` 归一为 `_`（与 `xqkeji:action` 一致）。
- `--no-check-all` / `--no-pager`（须与 `--foot` 同用）关掉全选框 / 分页条：新建的 foot 类直接写上 `$checkAll = [];` / `$pager = [];`；已有 foot 文件则由 `applyFootFlags` 补写、或把已有的非空声明改写为 `[]`（会打印原值），已是 `[]` 则不动。
- 已存在表格的追加是**文本插入**（`insertFootButtons`）：定位 `protected $buttons = [`，按括号深度（跳过引号内容）找到配对 `]` 与末条目，把缺失条目插在其后（缩进沿用已有条目；空数组会展开成多行）；同动作条目（`'@AddButton'` 反查或内联 `'name' => '动作'`）已存在则跳过，文件其余内容与手工编辑（含 tooltip 里的 `<br/>`、方括号）原样保留。
- 只写本模块的文件，**绝不写回 `'@X'`（base）文件**；遇到 1.1.53 之前生成的旧“三级内联”foot 文件（没有 `$buttons`）会按本次 `--foot` 给出的**完整**按钮列表把它整体重写为新结构（`rewriteLegacyFoot`，沿用文件原有的 `$name`；旧 `$el` 里的手工改动如自定义 tooltip 需自行搬回 `$buttons`），只带 `--foot` 不给列表时报错、不动文件。
- 边界：树表（`-T`）的 foot 由 `src/example` 的 tree 模板生成（`FootTree.php`，复制时 `{TABELE_NAME}` 换成表名、`{中文名}` 换成表格中文名，`Tree` 后缀换成表名大驼峰），`--foot` 提示并跳过；模板自带 `protected $pager = [];`（树表不分页，`$checkAll` 保留框架默认全选框），因此这次改动之前生成的树表 foot 文件需手工补这一行（`ensureTreeElements` 对已存在文件幂等跳过，且树表不走 `--no-pager` 分支）；`-N` 只生成 foot 文件、不写 acl/lang；从 `@Foot` 切到 `~Foot{表}` 后，base foot 里其它按钮不再出现在这张表（需要就一并写进 `--foot`）。

## 菜单图标自动推荐（`src/MenuIcon.php`，`-i` 覆盖）

`xqkeji:controller` 写 `menu.php` 时不再一律给 `bi bi-list`，而是按名字推荐 bootstrap-icons 图标（纯离线关键词表，不调任何外部接口）：

- 优先级：**`-i/--icon` 显式指定** > **中文名关键词**（`-t` 传入的标题，取命中的**最长**关键词，故「管理员」不会被「用户」抢先）> **控制器蛇形词根**（`user_login` → `user`，按词根出现顺序，先命中先用）> **`crc32(控制器名) % 兜底池`**（约 24 个中性图标；未命中关键词时也不再千篇一律，且同名恒同图标、可复现）。表与池都不可用才回退 `bi bi-list`。
- 关键词表在 `MenuIcon::ICONS`（`图标 => [中文词…, 英文词根…]`），扁平表由 `keywordMap()` 惰性构建；覆盖用户/部门/权限/订单/商品/库存/财务/统计/日志/消息/文件/图片/课程/成绩/班级/物流/审批… 约 60 个业务域。
- **表内图标名必须真实存在**：宿主 `vendor/xqkeji/xq-res-bootstrap-icons/src/font/bootstrap-icons.css` 共 1996 个 `.bi-*`，加新条目后按文件名逐个核对（如 `list-check`/`people`/`currency-dollar`/`ui-checks`/`box-seam` 存在，`ui-toggles`/`bankcoin`/`note-text` **不存在**）。
- `-i` 三种写法等价并自动补全：`person` / `bi-person` / `bi bi-person` 都归一为 `bi bi-person`（`MenuIcon::normalize`）。
- **`-i` 的取值在归一后还要过字符关**：整串须是「空格分隔的 class 名」（`[A-Za-z][A-Za-z0-9_-]*`），故 `bi bi-person text-danger` 这类附加样式照旧可用，而带引号、尖括号、`=` 的输入（如 `-i 'bi-x" onclick=alert(1)'`）在写 `menu.php` 前就抛「非法的菜单图标名」。图标串会原样进 `menu.php` 再渲染成 `class` 属性，这道关是它的唯一约束点。
- 图标推荐只在**确认要新增菜单项之后**执行并打印 `↻ 菜单图标: …（来源）`：`hasMenuUrl()` 命中已存在的 url 会先 return，所以你手工改过的图标永远不会被覆盖。
- 建表格同样生效：`xqkeji:table` 也有 `-i/--icon`（`TableCommand` → `createTable` 末位可选 `string $menuIcon` → `ensureNormalController`/`ensureTreeController` 末位同名参数 → `Controller::initControllerConfig` 第 7 参 `$icon`）。标题关键词取**建表时询问得到的表格中文名**（table 命令没有 `-t/--title`，别按 `-t` 写脚本）；`-N` 不写菜单，`-i` 自然无意义。

## `xqkeji:path` 的版本别名（默认落在宿主，不动本地包）

path 仓库里**没有 `version` 字段**的本地包，Composer 用 `VersionGuesser` 按当前分支报出 `dev-<分支>`（`.git` 都没有时固定回退 `dev-main`；有 `.git` 但读不到分支=游离 HEAD/worktree 时报的是最近 tag）。这个 `dev-*` 版本不满足其它包对该包的 `^x` 稳定约束（例如所有 `xq-res-*` 与 `xq-app-admin` 都要求 `xqkeji/composer: ^1.0`），而 path 仓库是 canonical、不会回退到 packagist，于是解析直接失败。`src/command/PathCommand.php` 的三种处理：

- **默认（`inlineAliasConstraint`）**：把别名写在**宿主项目自己的** `require` 里 —— `"包名": "dev-<分支> as <系列>.x-dev"`，本地包文件零改动。Composer 2.1+ 会把宿主根的内联别名作为一个等价版本加入解析池（`DependencyResolver/Pool` 由 `rootAliases` 生成 `AliasPackage`），因此其它包传递依赖的 `^x` 也能命中。
- **`--local-alias`（`ensureBranchAlias`，1.1.43 起的旧默认）**：把 `<系列>.x-dev` 写进**本地包** `composer.json` 的 `extra.branch-alias.dev-<分支>`，宿主 `require` 保持 `*`；换任何宿主都自动生效，代价是改动本地包文件（整份 `composer.json` 会按 `JSON_PRETTY_PRINT` 重排）。
- **`--no-alias`**：两边都不写，`require` 用 `*`（只适合本地包自带 `version`、或没人用稳定约束卡它）。与 `--local-alias` 互斥，同时给会报错退出。
- 免别名的两种情形：本地包已有 `version` 字段，或已声明**当前分支**的 `extra.branch-alias`（path 仓库报出的版本已可用）→ `require` 写 `*` 并打印说明。游离 HEAD/worktree 同样跳过别名（猜分支会让根约束解析失败），只提示。
- 分支名取自本地包 `.git/HEAD`；系列号（`major.minor`）优先级：① 该包已安装/已发布的最新稳定版（`registryLatestStable`，无需 git）② 本地 git 最新 tag（`detectLatestTag` 直接读 `.git/refs/tags` 与 `packed-refs`，不调 shell）③ 交互输入。每次运行按最新版本自动推进，宿主 `require` 里的旧别名会被覆盖并打印「由 … 改为 …」。
- **读不到分支时的差别**：内联别名（默认）模式下无 `.git` 直接按 `dev-main`（与 Composer 自己的回退一致），有 `.git` 但处于游离 HEAD / worktree 则**跳过别名**并提示（那时 Composer 报的是最近 tag 的版本，猜分支只会让根约束解析失败）；`--local-alias` 模式下读不到分支会**交互询问分支名（默认 `main`）**，因为别名键要写进本地包文件、必须由本命令确定分支。
- **系列号定不出来时同样跳过别名**（内联模式）：未安装/未发布过、本地无 git tag、且非交互无法询问 → `require` 用 `*`，打印「请手动把该包写成 `dev-<分支> as <系列>.x-dev`」的提示（`resolveAliasSeries` 返回 null）。免别名的另一条：本地包已声明**当前分支**的 `extra.branch-alias`，报出的版本已可用 → 也是 `*`。
- 其它行为不变：path 仓库**保持宿主 `repositories` 原有的容器形式**（`PathCommand::registerPathRepository`）——顺序数组就写数组项（先按 url 去掉同一目录的旧 path 项，斜杠/尾斜杠/大小写归一后比较），键值对象就按包名写键，完全没有 repositories 时才新建 `{包名: {...}}` 对象；**两种形式都把本次条目排在最前**（数组占第 0 项、对象里包名键排第一），原因见下条。Composer 只接受这两种结构，把整数键改名成 `repo-0` 会生成 `{"repo-0": {"packagist.org": false}}`（无 `type` 又不是布尔），宿主 `composer.json` 立刻被 schema 判非法、composer 自身拒绝启动，必须手工改回数组才能救回来。`minimum-stability: dev` + `prefer-stable: true` 兜底（这两项是宿主全局依赖策略，改动会**逐条打印原值**并给出还原用的 `composer config` 命令；`prefer-stable` 从 `false` 被翻转时单独说明原因——stability 为 dev 却不优先稳定版会让全树跟着装 dev 分支），`type: composer-plugin` 自动进 `allow-plugins`；包未安装→`composer require`（显式带上刚写入的约束，含内联别名）、已安装→`composer update`，`--require` 强制走 require，`--no-update` 只改 `composer.json` 并打印等价手动命令。
- **链接/复制的开关只认 `options.symlink`**（1.2.11 起写在仓库项的 `options` 里，不再写顶层）：`PathRepository` 只把 `repoConfig['options']` 里的 `symlink`/`relative` 拷进 `transport-options`（PathRepository.php:188），`PathDownloader::computeAllowedStrategies()` 据此在 STRATEGY_SYMLINK（Windows `mklink /J` 建 junction、类 Unix `symlink()`）与 STRATEGY_MIRROR（复制）之间切换。**顶层的 `symlink` 全仓无人读取** —— 1.2.10 及以前写的是顶层，所以 `--copy` 从来没生效过（默认建链接只是 Composer 本来就这么做），而 help 里“Windows 需开发者模式/管理员”也是错的：Windows 走 junction，普通权限即可。夹具实测：顶层 `symlink:false` → 日志仍 `Junctioning from`；`options.symlink:false` → `Mirroring from` 且 vendor 是真目录副本。`isIdenticalPathRepo` 因此只承认 `options.symlink`，老宿主里那种顶层条目下次运行会被改写成生效的形式（`stalePathRepoReason` 会打印一行说明）。
- **同名同版本的候选，Composer 取先注册的那条**（夹具 `%TEMP%/xq_order_probe` 实测：两个 path 源给同一个 `dev-main bfa1c01`，谁在 `repositories` 数组里靠前谁就拿到 `Junctioning from`）。宿主的 composer 镜像源常在数组前面、且同样提供 `dev-<分支>`（本地包已推送过，连 reference 都一样），path 条目**追加在末尾就永远输掉这个平局**——2026-11-01 crm 的 `composer require "…:dev-main as 1.0.x-dev"` 明明解析到 `dev-main f1d6c68` 却打印 `Extracting archive`（而非 `Junctioning from`）、vendor 是远端副本，就是这个原因。所以 `registerPathRepository` 改为把本次条目排在最前。抢同一个包的旧 path 条目也会被改写：`stalePathRepoReason` 除了“同一 url”，还会读每个 path 目录里的 `composer.json` 的 `name`，与本次包名同名的旧条目（比如包搬过目录、或历史上指向别处）一并换成新 url 并打印一行说明。重复运行时条目内容完全相同则不打印改动。
- **装完必须验证链接，没链上就跑一条“换来源阶梯”**（`relinkIfNeeded` + `relinkStep`，`--copy` 跳过）：为什么改 `composer.json` 不够 —— 安装动作的依据是 `vendor/composer/installed.json` 与 `composer.lock` 里记的那一条，而内联别名让 path 包报出的版本与宿主已装版本**完全相等**，于是各条命令都判定“已是最新”。阶梯按代价从低到高，每跑一步都用 `vendorPointsToLocal` 复查一次，链上立即返回：① `composer update {包}` —— lock 里还是远端 dist（zip）时这一步就建链；lock 已是 path 而 vendor 是普通目录时它只打印 `Nothing to install, update or remove`，**但它会按本次仓库配置重写 `composer.lock` 的 `transport-options`**（这是④能生效的前提）。② `composer reinstall {包}` —— 跳过解析真重装一次，可用 `applicationHasCommand` 探测（老 Composer 没有这条）。它读的是 `installed.json` 里那份 `transport-options`，上一次以 `--copy` 装过的包仍是 `symlink:false`，于是照旧 `Mirroring from`。③ 包根本不在 `installed.json` 里（`isPackageInstalled` 为假）才 `composer require "包:约束"`。④ **删掉 `vendor/{包}` 再 `composer install`**（`relinkByRemovingVendor`）—— 目录不在了 composer 才发现这个包没装，改按 **lock 里那份新的** `transport-options` 重装，实测 `Installing tmp/dep (dev-main 8bea9a5): Junctioning from {本地目录}`，同时把 `installed.json` 那份旧记录刷新。删除走 Composer 自己的 `Filesystem::remove`，并且只删“`realpath` 解析到自身”的普通目录（复制装的那种）；它若已是指向别处的 junction 就绝不碰（删 junction 有连带删源目录的风险），改为报错交回人工。⑤ 还不成才问是否在本地包做一次空提交（`bumpReference`，`git commit --allow-empty`，走 `ProcessExecutor`；非交互只打印这条命令不代做）换掉 `dist.reference` 再 `composer update`。子命令统一走 `runApplicationCommand`（每次 `resetComposer()` 让子命令重读 composer.json）。
- **为什么不再用 `composer remove` 换来源**（1.2.11 及以前是 `remove + require`，已废弃）：该包被别的包传递依赖时，`remove` 会先自己重解析一轮，两种结局都实测过（夹具 `%TEMP%/xq_crm_probe`、`%TEMP%/xq_alias_probe`、`%TEMP%/xq_ladder3`，形状=path 源排队首＋`tmp/holder` 用 `^1.0` 依赖 `tmp/dep`＋vendor 是普通目录）：① 宿主用的是内联别名，别名随 `require` 行一起被删 → 这轮解析以 `Removal failed, reverting ./composer.json` / `Problem 1 … not installable` 失败并**还原 composer.json**，于是紧接着的 `require` 面对的是一份一字未改的文件，只打印 `Nothing to modify in lock file`；② 别名够用（本地包 `extra.branch-alias`，即 `--local-alias`）→ 包卸完又立刻被依赖方装回来，照样 `Removal failed, … is still present`。两种情况 vendor 都纹丝不动，却先刷一屏红字 —— 这正是“到底链上没”反复报错的来源，所以整条 `remove` 从流程里去掉（连带删掉只为它存在的 `ensureAllowPlugins`）。
- **reference 变化是最后一道杠杆**：夹具 `%TEMP%/xq_crm_probe` 实测 —— vendor 是普通目录时 `composer update tmp/dep` 全程 `Nothing to install, update or remove`；在本地包 `git commit --allow-empty -m sync` 之后再 update，输出 `Upgrading tmp/dep (dev-main af46c18 => dev-main 813fde9): Junctioning from ../pkgDep` 并真的建链。全部阶梯都空转时（例如这个本地包根本不是 git 仓库）报错里的处置顺序：① `composer show {包} -a` 看是不是别的源在供同一个 `dev-<分支>`（日志表现为 `Extracting archive`）② 检查环境变量 `COMPOSER_MIRROR_PATH_REPOS=1`（它对所有 path 源强制复制，日志表现为 `Mirroring from`）③ 已装的是本地包，只是宿主这次想要副本：`--copy` 只改 `options.symlink`，而 composer 对已经链接好的 vendor 目录同样判定“无需改动”，所以**链接→副本这一向本命令不会自动转换**（实测：`--copy` 跑完 `options.symlink=false`、lock 的 `transport-options` 也变 false，vendor 仍是 junction），要副本得手动 `composer reinstall {包}` 或删掉 `vendor/{包}` 再 `composer install`。
- 验证方式是 `realpath(vendor/{包名})` 与本地绝对路径比较（Windows 上 Composer 建的是 **junction**，PHP `is_link()` 认不出来，但 `realpath` 会跟到源目录；复制出来的普通目录只解析到自身）。**比较前必须 `clearstatcache(true)`**：同一个进程里已经查过这个路径，PHP 的 realpath 缓存会一直返回旧结果 —— 夹具 `%TEMP%/xq_e2e` 就因此出现过“日志已打印 `Junctioning from`、脚本末尾再看 vendor 确实是本地目录，命令却报“仍未链接”并以退出码 1 结束”。vendor-dir 取自 `getConfig()->get('vendor-dir')`（`vendorPath()`），不是硬编码 `vendor`。仍不一致才报错，并打印“当前实际指向哪里”与上面三条处置。

## 回归测试（`tests/golden.php` + `tests/hooks.php`，无第三方依赖）

```
composer test                  # 两套都跑
php tests/golden.php           # 只比生成产物基线
php tests/golden.php --update  # 确认差异符合预期后刷新基线
php tests/hooks.php            # 只跑包事件钩子链路与静态不变量
```

- 原理：在 `%TEMP%/xq-golden` 沙箱里**真跑生成器**（`Module::createModule`、`Controller::createController`、`Controller::mergeControllerActions`（顺带覆盖 `config/scope.php` 与 acl 的联动：显式列出才补登记、四种基线形态不改写、`guest` 跳过）、`Form::createForm`、`Table::createTable`（普通/树/拖拽）、`Element::createElement`（表单/表格模式）、`Module::removeModule`），把产物每个文件与 `tests/expected/` 下的基线**逐字节**比对；控制台输出归一化后存 `_console.txt` 一起比。宿主真实文件不参与读写，Composer 的类由 `tests/stubs.php` 的最小桩顶上。
- 沙箱绝对路径比对前替换成 `{SB}`、仓库路径替换成 `{ROOT}`，所以基线跨机器可复用；`xq_forms()` 把同一路径的正斜杠、反斜杠与被 `addslashes` 转义的两种形态都替掉——只替正斜杠那一种时，Windows 上 `realpath` 出来的反斜杠路径会原样落进基线（曾因此把 `C:\Users\<谁>\AppData\...` 写进 `_console.txt`，换机器必红）。生成路径本身不含随机值与时间戳（`Container::random` 只在交互式 `postInstall` 用到），因此结果可复现。
- 快照文件数低于 40 直接判失败，防止桩接错导致「什么都没生成也算通过」。
- 改了生成逻辑就会红：先看差异是不是你要的变化，认可后再 `--update`。加固类改动（校验、转义、抛错）不该改变合法输入下的产物，可用它当回归门。
- **`tests/hooks.php` 管的是插件自身的事件链路**（golden 只驱动生成器类，这条链路原先零测试，1.2.29 的 `Plugin_composer_tmp0::pathWithin()` 就是这么发到用户机器上的）：在 `%TEMP%/xq-hooks` 沙箱里跑 `Plugin::execute`（官方类放行、命名空间伪装拒绝、`..` 类名拒绝、`cmd` 形态校验、param 先收根再判作用域）、`App::addModule`/`removeModule`、`AutoLoad::addLoad`/`removeLoad`、`Asset` 的扩展名与删除守卫，逐条断言放行/拒绝文案。
- 该文件还有两条静态检查：`get_class_methods(Path::class)` 列出的工具方法在 `src/` 里不得出现 `self::`/`static::`/`$this->`/`Context::` 形式的调用点（文件自己声明的同名方法除外，如 `Controller::exportArray`）；引用 `Path::` 的文件必须能解析到 `xqkeji\composer\Path`（命名空间即它，或有 `use`）。**新增工具方法只往 `Path` 加**，别再造 trait/`self::` 入口。

## 常见工作流示例

```bash
composer xqkeji:use -- edu                 # 1) 切到 edu 模块
composer xqkeji:form Article -e title,content   # 2) 建表单（自动切表单模式）
composer xqkeji:element cover -c -y=Image       # 3) 单独加一个元素
composer xqkeji:form Article -a                   #    或：向已有表单交互式追加元素
composer xqkeji:form Article -r                   #    或：从已有表单按编号删除元素引用（可 2,5.1 多选）
composer xqkeji:form SearchUser -s -e "SearchKey=username|fullname,like" -e SearchSubmit  # 建搜索表单（内联规格免询问）
composer xqkeji:table Article -e id,title,status,edit_delete  # 4) 建表格（自动建控制器+菜单，并自动派生同名表单）
composer xqkeji:table Article -e id,title,status,edit_delete -F  #    加 -F 则不自动建表单
composer xqkeji:table Article -a                  #    向已有表格追加一列
composer xqkeji:table Article -r                  #    从已有表格按编号删除列引用（~本模块元素无引用时可顺带删元素文件）
composer xqkeji:table Article -e id,title,edit_delete --foot=add,b_delete,export   # 建表同时定制本表底部按钮
composer xqkeji:table Article --foot=export       #    给已有表格加导出按钮（只改 table/element/FootArticle.php）
composer xqkeji:table Article --foot=add,b_delete --no-pager  # 本表底栏不要分页条（生成 ~FootArticle 时写 protected $pager = [];）
```
