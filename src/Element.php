<?php
namespace xqkeji\composer;

use Composer\Composer;
use Composer\Factory;
use Composer\IO\IOInterface;

class Element
{

    private IOInterface $io;
    private Composer $composer;
    private Context $context;

    // 表单元素类型列表
    private const FORM_TYPES = [
        'Auth', 'Button', 'Captcha', 'Check', 'Csrf', 'Date', 'DateTime',
        'Div', 'Email', 'Emailcode', 'File', 'Fileinput', 'Hidden', 'Html',
        'Image', 'Label', 'Number', 'Pagesize', 'Password', 'Radio', 'Reset',
        'Select', 'SelectPicker', 'Status', 'Submit', 'Text', 'TextArea',
        'Tinymce', 'Vary', 'ViewData',
    ];

    // 表格元素类型列表
    private const TABLE_TYPES = [
        'ListItem', 'TableDiv', 'TableHtml', 'Tbody', 'Td', 'Tfoot', 'Th', 'Thead', 'Tr', 'ListSelectModel',
    ];

    // 表单元素可用过滤器（$filters）
    private const FILTER_TYPES = [
        'absint', 'alnum', 'alpha', 'bool', 'email', 'float', 'int', 'lower', 'lowerFirst',
        'regex', 'remove', 'replace', 'special', 'specialFull', 'string', 'striptags',
        'trim', 'upper', 'upperFirst', 'upperWords', 'url', 'html',
    ];

    public function __construct(IOInterface $io, Composer $composer)
    {
        $this->io = $io;
        $this->composer = $composer;
        $this->context = new Context($io, $composer);
    }

    /**
     * 创建元素（公开方法）
     * @param string $elementName 元素名称
     * @param string|null $specifiedType 指定类型（null=默认类型，''=交互选择，string=指定类型）
     * @param string|null $items 项目列表（null=无，''=交互输入，string=值1|文本1,值2|文本2）
     * @param string|null $defaultValue 默认值（null=无，''=交互输入，string=默认值）
     * @param string|null $modelName 模型名（null=无，''=交互输入，string=模型名）
     * @param string|null $filters 过滤器（null=不设置，''=交互输入，string=trim,upper,replace=> |-,  形式）
     * @param string|null $vt 验证规则（null=不设置，''=交互输入，string=required;min:min=6 形式）
     */
    public function createElement(string $elementName, ?string $specifiedType = null, ?string $items = null, ?string $defaultValue = null, ?string $modelName = null, ?string $filters = null, ?string $vt = null): void
    {
        // 验证元素名称
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $elementName)) {
            $this->io->write('<error>元素名称格式无效，只能包含字母、数字和下划线，且以字母开头</error>');
            return;
        }

        // 获取当前模块
        $currentModule = $this->context->getCurrentModule();
        if ($currentModule === null) {
            $this->io->write('<error>未设置当前模块，请先使用 composer xqkeji:use -- module_name</error>');
            return;
        }

        // 获取当前模式
        $currentMode = $this->context->getCurrentMode();
        if ($currentMode === null) {
            $this->io->write('<error>未设置当前模式，请先使用 composer xqkeji:use -f（表单）或 -t（表格）</error>');
            return;
        }

        // 获取有效的模块路径
        $modulePath = $this->context->getValidModulePath();
        if ($modulePath === null) {
            $this->io->write("<error>模块 '{$currentModule}' 无效或不存在</error>");
            return;
        }

        $className = Path::toCamelCase($elementName);
        $configName = Path::toSnakeCase($elementName);

        // 确定目录和类型列表
        if ($currentMode === 'form') {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'form' . DIRECTORY_SEPARATOR . 'element';
            $types = self::FORM_TYPES;
            $defaultType = 'Text';
            $modeLabel = '表单';
        } else {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'table' . DIRECTORY_SEPARATOR . 'element';
            $types = self::TABLE_TYPES;
            $defaultType = 'ListItem';
            $modeLabel = '表格';
        }

        // 创建 element 目录
        if (!is_dir($elementPath)) {
            mkdir($elementPath, 0755, true);
        }

        // 检查元素是否已存在
        $filePath = $elementPath . DIRECTORY_SEPARATOR . $className . '.php';
        if (is_file($filePath)) {
            $this->io->write("<error>{$modeLabel}元素已存在: $filePath</error>");
            return;
        }

        // 表格模式 select_ 前缀约定：免选类型，直接生成继承 ListSelectModel 的空子类（无 name 等属性、不询问中文名）
        if ($currentMode !== 'form' && strpos($configName, 'select_') === 0) {
            $this->writeListSelectElement($elementPath, $currentModule, $className, false);
            return;
        }

        // 确定元素类型
        $elementType = $this->resolveType($specifiedType, $types, $defaultType);
        if ($elementType === null) {
            return;
        }

        // 表格模式显式选择 ListSelectModel：同样空类体，不询问中文名
        if ($currentMode !== 'form' && $elementType === 'ListSelectModel') {
            $this->writeListSelectElement($elementPath, $currentModule, $className, false);
            return;
        }

        // 交互式询问中文名称
        $elementText = $this->askElementText($configName, $className);

        // 解析模型名（Select/Check/Radio/SelectPicker）
        $modelInfo = $this->resolveModel($modelName, $elementType);

        // 如果指定了模型，则不使用 items 属性（由 beforeRender 方法动态加载）
        if ($modelInfo !== null) {
            $parsedItems = null;
        } else {
            // 解析项目列表（Select/Check/Radio）
            $parsedItems = $this->resolveItems($items, $elementType);
        }

        // 解析默认值
        $parsedDefault = $this->resolveDefaultValue($defaultValue);

        // 解析过滤器（$filters）与验证规则（$vt）：仅表单模式支持
        if ($currentMode === 'form') {
            $parsedFilters = $this->resolveFilters($filters);
            $parsedVt = $this->resolveVt($vt);
        } else {
            $parsedFilters = null;
            $parsedVt = null;
            if ($filters !== null || $vt !== null) {
                $this->io->write('<comment>⚠ 过滤器（-f）与验证规则（-v）仅表单元素支持，表格元素已忽略</comment>');
            }
        }

        // 生成并写入
        $useBaseClass = 'xqkeji' . '\\' . 'form' . '\\' . 'element' . '\\' . $elementType;
        $namespace = $this->getElementNamespace($currentModule, $currentMode);
        $content = $this->generateElementContent($namespace, $className, $configName, $elementText, $elementType, $useBaseClass, $currentMode, $parsedItems, $parsedDefault, $modelInfo, $parsedFilters, $parsedVt);
        Path::writeFile($filePath, $content);

        $this->io->write("<info>✓ {$modeLabel}元素已创建: $filePath</info>");
        $this->io->write("  类型: {$elementType}");
    }

    /**
     * 修改元素（公开方法）
     * @param string $elementName 元素名称
     * @param string|null $specifiedType 指定类型（null=默认类型，''=交互选择，string=指定类型）
     * @param string|null $items 项目列表
     * @param string|null $defaultValue 默认值
     * @param string|null $modelName 模型名
     * @param string|null $filters 过滤器（null=不设置，''=交互输入）
     * @param string|null $vt 验证规则（null=不设置，''=交互输入）
     */
    public function editElement(string $elementName, ?string $specifiedType = null, ?string $items = null, ?string $defaultValue = null, ?string $modelName = null, ?string $filters = null, ?string $vt = null): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $elementName)) {
            $this->io->write('<error>元素名称格式无效，只能包含字母、数字和下划线，且以字母开头</error>');
            return;
        }

        $currentModule = $this->context->getCurrentModule();
        if ($currentModule === null) {
            $this->io->write('<error>未设置当前模块，请先使用 composer xqkeji:use -- module_name</error>');
            return;
        }

        $currentMode = $this->context->getCurrentMode();
        if ($currentMode === null) {
            $this->io->write('<error>未设置当前模式，请先使用 composer xqkeji:use -f（表单）或 -t（表格）</error>');
            return;
        }

        $modulePath = $this->context->getValidModulePath();
        if ($modulePath === null) {
            $this->io->write("<error>模块 '{$currentModule}' 无效或不存在</error>");
            return;
        }

        $className = Path::toCamelCase($elementName);
        $configName = Path::toSnakeCase($elementName);

        if ($currentMode === 'form') {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'form' . DIRECTORY_SEPARATOR . 'element';
            $types = self::FORM_TYPES;
            $defaultType = 'Text';
            $modeLabel = '表单';
        } else {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'table' . DIRECTORY_SEPARATOR . 'element';
            $types = self::TABLE_TYPES;
            $defaultType = 'ListItem';
            $modeLabel = '表格';
        }

        $filePath = $elementPath . DIRECTORY_SEPARATOR . $className . '.php';
        if (!is_file($filePath)) {
            $this->io->write("<error>{$modeLabel}元素不存在: $filePath</error>");
            return;
        }

        // 表格模式 select_ 前缀约定：免选类型，直接改写为继承 ListSelectModel 的空子类
        if ($currentMode !== 'form' && strpos($configName, 'select_') === 0) {
            $this->writeListSelectElement($elementPath, $currentModule, $className, true);
            return;
        }

        // 确定元素类型
        $elementType = $this->resolveType($specifiedType, $types, $defaultType);
        if ($elementType === null) {
            return;
        }

        // 表格模式显式选择 ListSelectModel：同样空类体，不询问中文名
        if ($currentMode !== 'form' && $elementType === 'ListSelectModel') {
            $this->writeListSelectElement($elementPath, $currentModule, $className, true);
            return;
        }

        // 交互式询问中文名称
        $elementText = $this->askElementText($configName, $className);

        // 解析模型名
        $modelInfo = $this->resolveModel($modelName, $elementType);

        // 如果指定了模型，则不使用 items 属性
        if ($modelInfo !== null) {
            $parsedItems = null;
        } else {
            $parsedItems = $this->resolveItems($items, $elementType);
        }

        // 解析默认值
        $parsedDefault = $this->resolveDefaultValue($defaultValue);

        // 解析过滤器（$filters）与验证规则（$vt）：仅表单模式支持
        if ($currentMode === 'form') {
            $parsedFilters = $this->resolveFilters($filters);
            $parsedVt = $this->resolveVt($vt);
        } else {
            $parsedFilters = null;
            $parsedVt = null;
            if ($filters !== null || $vt !== null) {
                $this->io->write('<comment>⚠ 过滤器（-f）与验证规则（-v）仅表单元素支持，表格元素已忽略</comment>');
            }
        }

        $useBaseClass = 'xqkeji' . '\\' . 'form' . '\\' . 'element' . '\\' . $elementType;
        $namespace = $this->getElementNamespace($currentModule, $currentMode);
        $content = $this->generateElementContent($namespace, $className, $configName, $elementText, $elementType, $useBaseClass, $currentMode, $parsedItems, $parsedDefault, $modelInfo, $parsedFilters, $parsedVt);
        Path::writeFile($filePath, $content);

        $this->io->write("<info>✓ {$modeLabel}元素已修改: $filePath</info>");
        $this->io->write("  类型: {$elementType}");
    }

    /**
     * 删除元素（公开方法）
     */
    public function removeElement(string $elementName): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $elementName)) {
            $this->io->write('<error>元素名称格式无效，只能包含字母、数字和下划线，且以字母开头</error>');
            return;
        }

        $currentModule = $this->context->getCurrentModule();
        if ($currentModule === null) {
            $this->io->write('<error>未设置当前模块，请先使用 composer xqkeji:use -- module_name</error>');
            return;
        }

        $currentMode = $this->context->getCurrentMode();
        if ($currentMode === null) {
            $this->io->write('<error>未设置当前模式，请先使用 composer xqkeji:use -f（表单）或 -t（表格）</error>');
            return;
        }

        $modulePath = $this->context->getValidModulePath();
        if ($modulePath === null) {
            $this->io->write("<error>模块 '{$currentModule}' 无效或不存在</error>");
            return;
        }

        $className = Path::toCamelCase($elementName);

        if ($currentMode === 'form') {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'form' . DIRECTORY_SEPARATOR . 'element';
            $modeLabel = '表单';
        } else {
            $elementPath = $modulePath . DIRECTORY_SEPARATOR . 'table' . DIRECTORY_SEPARATOR . 'element';
            $modeLabel = '表格';
        }

        $filePath = $elementPath . DIRECTORY_SEPARATOR . $className . '.php';
        if (!is_file($filePath)) {
            $this->io->write("<error>{$modeLabel}元素不存在: $filePath</error>");
            return;
        }

        // 确认删除
        if ($this->io->isInteractive()) {
            $confirm = $this->io->askConfirmation(
                "<question>确定要删除{$modeLabel}元素 '{$className}' 吗？此操作不可恢复 [y/N]</question> ",
                false
            );
            if (!$confirm) {
                $this->io->write('<comment>已取消删除</comment>');
                return;
            }
        }

        unlink($filePath);
        $this->io->write("<info>✓ {$modeLabel}元素已删除: $filePath</info>");
    }

    /**
     * 生成表格 select_ 元素（ListSelectModel 约定）：写入继承 xqkeji\form\element\ListSelectModel 的空子类，
     * 类体不含 name/text/attrs 等属性、不写中文名称（与表单侧 select_ → SelectModel 空子类约定对称；
     * 列表选项加载行为由框架基类按约定提供）。$overwrite=false 时已存在则提示跳过。
     */
    private function writeListSelectElement(string $elementPath, string $currentModule, string $className, bool $overwrite): void
    {
        $filePath = $elementPath . DIRECTORY_SEPARATOR . $className . '.php';
        if (!$overwrite && is_file($filePath)) {
            $this->io->write("<comment>⚠ 表格元素已存在: $filePath</comment>");
            return;
        }

        $namespace = $this->getElementNamespace($currentModule, 'table');
        $useListSelectModel = 'xqkeji' . '\\' . 'form' . '\\' . 'element' . '\\' . 'ListSelectModel';
        $content = "<?php\nnamespace {$namespace};\n\nuse {$useListSelectModel};\n\nclass {$className} extends ListSelectModel\n{\n}\n";
        Path::writeFile($filePath, $content);

        $this->io->write("<info>✓ 已创建表格元素（ListSelectModel 子类，select_ 约定）: $filePath</info>");
    }

    /**
     * 解析元素类型
     * @param string|null $specifiedType 指定类型（null=默认，''=交互选择，string=指定类型）
     * @param array $types 可用类型列表
     * @param string $defaultType 默认类型
     */
    private function resolveType(?string $specifiedType, array $types, string $defaultType): ?string
    {
        // 空字符串：强制交互选择
        if ($specifiedType === '') {
            if (!$this->io->isInteractive()) {
                $this->io->write('<error>交互模式不可用，请使用 -t=类型名 指定类型</error>');
                return null;
            }

            $this->io->write('<info>请选择元素类型：</info>');
            foreach ($types as $i => $type) {
                $num = $i + 1;
                $defaultMark = ($type === $defaultType) ? ' (默认)' : '';
                $this->io->write("  [{$num}] {$type}{$defaultMark}");
            }

            $choice = $this->io->ask(
                "<question>请输入类型编号（留空使用默认 '{$defaultType}'）:</question> ",
                ''
            );

            if (empty($choice)) {
                return $defaultType;
            }

            $index = (int)$choice - 1;
            if (isset($types[$index])) {
                return $types[$index];
            }

            $this->io->write("<error>无效的选择，使用默认类型: {$defaultType}</error>");
            return $defaultType;
        }

        // 指定了类型：先转为大驼峰，再验证是否在列表中
        if ($specifiedType !== null) {
            $normalizedType = Path::toCamelCase($specifiedType);
            if (!in_array($normalizedType, $types)) {
                $this->io->write("<error>无效的类型 '{$specifiedType}'，可选类型：" . implode(', ', $types) . "</error>");
                return null;
            }
            return $normalizedType;
        }

        // 默认类型
        return $defaultType;
    }

    /**
     * 交互式询问中文名称
     */
    private function askElementText(string $configName, string $className): string
    {
        $elementText = '';
        if ($this->io->isInteractive()) {
            $elementText = $this->io->ask(
                "<question>请输入元素 '{$configName}' 的中文名称（留空使用默认值 '{$className}'）:</question> ",
                $className
            );
        }
        return empty($elementText) ? $className : $elementText;
    }

    /**
     * 获取元素命名空间
     */
    private function getElementNamespace(string $moduleName, string $mode): string
    {
        if ($mode === 'form') {
            return "xqkeji\\app\\" . Path::moduleNamespace($moduleName) . "\\form\\element";
        }
        return "xqkeji\\app\\" . Path::moduleNamespace($moduleName) . "\\table\\element";
    }

    /**
     * 生成元素类内容
     */
    private function generateElementContent(string $namespace, string $className, string $configName, string $elementText, string $baseClass, string $useBaseClass, string $mode, ?array $items = null, ?string $defaultValue = null, ?array $modelInfo = null, ?array $filters = null, ?array $vt = null): string
    {
        // 元素中文名会进入生成类的单引号字面量，须按 PHP 字符串转义
        $escapedText = Path::escapePhpString($elementText);

        if ($mode === 'form') {
            // 根据类型确定 attrs（placeholder 按中文名自动派生）
            $attrs = $this->buildFormAttrs($baseClass, $elementText);

            // 构建 items 属性（无模型时）
            $itemsStr = '';
            if ($items !== null && $modelInfo === null && in_array($baseClass, ['Select', 'Check', 'Radio', 'SelectPicker'])) {
                $itemsStr = $this->buildItemsProperty($items);
            }

            // 构建 defaultValue 属性
            $defaultStr = '';
            if ($defaultValue !== null) {
                $escapedDefault = Path::escapePhpString($defaultValue);
                $defaultStr = "\n    protected \$defaultValue = '{$escapedDefault}';";
            }

            // 构建验证规则（$vt）与过滤器（$filters）属性
            $vtStr = $this->buildVtProperty($vt);
            $filtersStr = $this->buildFiltersProperty($filters);

            // 构建 template 属性
            $templateStr = '';
            if (in_array($baseClass, ['Check', 'Radio'])) {
                $templateStr = "\n    protected \$template = '@check';";
            } else {
                $templateStr = "\n    protected \$template = '@row';";
            }

            // 构建 beforeRender 方法（有模型时）
            $beforeRenderStr = '';
            if ($modelInfo !== null) {
                $beforeRenderStr = $this->buildBeforeRenderMethod($modelInfo);
            }

            return "<?php\nnamespace {$namespace};\n\nuse {$useBaseClass};\n\nclass {$className} extends {$baseClass}\n{\n    protected \$name = '{$configName}';\n    protected \$text = '{$escapedText}';\n    protected \$attrs = {$attrs};{$itemsStr}{$defaultStr}{$vtStr}{$filtersStr}{$templateStr}{$beforeRenderStr}\n}\n";
        } else {
            $useModel = 'xqkeji' . '\\' . 'mvc' . '\\' . 'builder' . '\\' . 'Model';
            return "<?php\nnamespace {$namespace};\n\nuse {$useBaseClass};\nuse {$useModel};\n\nclass {$className} extends {$baseClass}\n{\n    protected \$name = '{$configName}';\n    protected \$text = '{$escapedText}';\n    protected \$attrs = [\n        'style' => 'min-width:200px;',\n    ];\n}\n";
        }
    }

    /**
     * 构建 beforeRender 方法（从模型动态加载项目列表）
     */
    private function buildBeforeRenderMethod(array $modelInfo): string
    {
        $modelName = $modelInfo['name'];
        $keyField = $modelInfo['keyField'];
        $valueField = $modelInfo['valueField'];

        // 下标字段为 id 或 _id 时使用 getKey()，否则使用 getAttr
        if ($keyField === 'id' || $keyField === '_id') {
            $keyExpr = '(string)$item->getKey()';
        } else {
            $keyExpr = "\$item->getAttr('{$keyField}')";
        }

        return "\n    public function beforeRender()\n    {\n        \$model=\\xqkeji\\mvc\\builder\\Model::getModel('{$modelName}');\n        \$type=\$model->where('status',1)->order('ordernum')->select();\n        \$items=\$type->all();\n        \$rows=[];\n        if(!empty(\$items))\n        {\n            foreach(\$items as \$item)\n            {\n                \$key={$keyExpr};\n                \$val=\$item->getAttr('{$valueField}');\n                \$rows[\$key]=\$val;\n            }\n        }\n        \$this->setItems(\$rows);\n    }";
    }

    /**
     * 自动派生 placeholder 的类型与前缀。未列出的类型（按钮、隐藏域、复选/单选组等）不写该属性。
     */
    private const PLACEHOLDER_PREFIX = [
        'Text' => '请输入', 'TextArea' => '请输入', 'Number' => '请输入', 'Email' => '请输入', 'Password' => '请输入',
        'Select' => '请选择', 'SelectPicker' => '请选择', 'Date' => '请选择', 'DateTime' => '请选择',
    ];

    /**
     * 表单元素的 placeholder 文案：按类型 + 中文名派生，不适用该属性的类型返回 null。
     * xqkeji:element 与 xqkeji:form 自动建元素两条路径共用此规则，改文案只改这一处。
     */
    public static function formPlaceholder(string $baseClass, string $elementText): ?string
    {
        $prefix = self::PLACEHOLDER_PREFIX[$baseClass] ?? null;
        if ($prefix === null || $elementText === '') {
            return null;
        }
        return $prefix . $elementText;
    }

    /**
     * 根据类型构建表单 attrs
     */
    private function buildFormAttrs(string $baseClass, string $elementText): string
    {
        if ($baseClass === 'Select' || $baseClass === 'SelectPicker') {
            $attrs = "[\n        'class' => 'form-select',";
        } else {
            $attrs = "[\n        'required' => 'true',\n        'class' => 'form-control',";
        }
        $placeholder = self::formPlaceholder($baseClass, $elementText);
        if ($placeholder !== null) {
            $attrs .= "\n        'placeholder' => '" . Path::escapePhpString($placeholder) . "',";
        }
        return $attrs . "\n    ]";
    }

    /**
     * 构建 items 属性字符串
     */
    private function buildItemsProperty(array $items): string
    {
        $lines = [];
        foreach ($items as $value => $text) {
            $escapedValue = Path::escapePhpString((string)$value);
            $escapedText = Path::escapePhpString((string)$text);
            $lines[] = "        '{$escapedValue}' => '{$escapedText}'";
        }
        $itemsContent = implode(",\n", $lines);
        return "\n    protected \$items = [\n{$itemsContent},\n    ];";
    }

    /**
     * 解析项目列表
     * @param string|null $items null=无，''=交互输入，string=值1|文本1,值2|文本2
     * @param string $elementType 元素类型
     * @return array|null 解析后的 [值 => 文本] 数组，或 null
     */
    private function resolveItems(?string $items, string $elementType): ?array
    {
        // 只有 Select/Check/Radio/SelectPicker 类型支持 items
        if (!in_array($elementType, ['Select', 'Check', 'Radio', 'SelectPicker'])) {
            return null;
        }

        // 空字符串：交互输入
        if ($items === '') {
            if (!$this->io->isInteractive()) {
                $this->io->write('<comment>交互模式不可用，跳过项目列表设置</comment>');
                return null;
            }

            $this->io->write('<info>请输入项目列表（格式：值|文本 或 值=文本，每行一个，空行结束）：</info>');
            $result = [];
            while (true) {
                $line = $this->io->ask('<question>  项目（值|文本 或 值=文本）:</question> ', '');
                if (trim($line) === '') {
                    break;
                }
                // 支持 | 或 = 作为分隔符
                if (strpos($line, '|') !== false) {
                    $parts = explode('|', $line, 2);
                } elseif (strpos($line, '=') !== false) {
                    $parts = explode('=', $line, 2);
                } else {
                    $this->io->write("<comment>  格式无效，请使用 值|文本 或 值=文本 格式</comment>");
                    continue;
                }
                if (count($parts) === 2) {
                    $result[trim($parts[0])] = trim($parts[1]);
                } else {
                    $this->io->write("<comment>  格式无效，请使用 值|文本 或 值=文本 格式</comment>");
                }
            }

            if (empty($result)) {
                $this->io->write('<comment>未输入项目，跳过</comment>');
                return null;
            }
            return $result;
        }

        // 指定了值：解析 "值1|文本1,值2|文本2" 或 "值1=文本1,值2=文本2"
        if ($items !== null) {
            $result = [];
            $pairs = explode(',', $items);
            foreach ($pairs as $pair) {
                $pair = trim($pair);
                // 支持 | 或 = 作为分隔符
                if (strpos($pair, '|') !== false) {
                    $parts = explode('|', $pair, 2);
                } elseif (strpos($pair, '=') !== false) {
                    $parts = explode('=', $pair, 2);
                } else {
                    continue;
                }
                if (count($parts) === 2) {
                    $result[trim($parts[0])] = trim($parts[1]);
                }
            }
            if (empty($result)) {
                $this->io->write("<error>项目列表格式无效，请使用：值1|文本1,值2|文本2 或 值1=文本1,值2=文本2</error>");
                return null;
            }
            return $result;
        }

        return null;
    }

    /**
     * 解析默认值
     * @param string|null $defaultValue null=无，''=交互输入，string=默认值
     * @return string|null
     */
    private function resolveDefaultValue(?string $defaultValue): ?string
    {
        // 空字符串：交互输入
        if ($defaultValue === '') {
            if (!$this->io->isInteractive()) {
                return null;
            }
            return $this->io->ask(
                "<question>请输入默认值（留空不设置）:</question> ",
                ''
            ) ?: null;
        }

        return $defaultValue;
    }

    /**
     * 解析过滤器（$filters）
     * @param string|null $filters null=不设置，''=交互输入，string=形如 trim,upper,replace=> |-  的列表
     * @return array|null 每项 ['name' => 过滤器名, 'params' => [参数...]]；不设置时返回 null
     */
    private function resolveFilters(?string $filters): ?array
    {
        if ($filters === null) {
            return null;
        }

        if ($filters === '') {
            if (!$this->io->isInteractive()) {
                return null;
            }
            $this->io->write('<info>可用过滤器：' . implode(', ', self::FILTER_TYPES) . '</info>');
            $line = $this->io->ask(
                "<question>请输入过滤器（多个用逗号分隔，带参数写成 名称=>参数1|参数2；留空使用默认 'string'）:</question> ",
                'string'
            );
            $filters = trim((string)$line);
            if ($filters === '') {
                $filters = 'string';
            }
        }

        $result = $this->parseFilters($filters);
        return $result === false ? null : $result;
    }

    /**
     * 解析过滤器列表字符串；格式非法返回 false（调用方据此不写属性）
     * @return array|false
     */
    private function parseFilters(string $raw)
    {
        $result = [];
        foreach (explode(',', $raw) as $token) {
            // 只去左侧空白：参数值本身可能是空格（如 replace=> |-）
            $token = ltrim($token);
            if ($token === '') {
                continue;
            }

            $params = [];
            if (strpos($token, '=>') !== false) {
                list($name, $paramStr) = explode('=>', $token, 2);
                $name = trim($name);
                if ($paramStr === '') {
                    $this->io->write("<error>过滤器 '{$name}' 声明了参数但没有取值，格式：名称=>参数1|参数2</error>");
                    return false;
                }
                foreach (explode('|', $paramStr) as $p) {
                    $params[] = $p;
                }
            } else {
                $name = $token;
            }

            if (!in_array($name, self::FILTER_TYPES, true)) {
                $this->io->write("<error>无效的过滤器 '{$name}'，可选类型：" . implode(', ', self::FILTER_TYPES) . '</error>');
                return false;
            }
            $result[] = ['name' => $name, 'params' => $params];
        }

        if (empty($result)) {
            $this->io->write('<error>过滤器格式无效，请使用：string 或 trim,upper 或 replace=> |-,</error>');
            return false;
        }
        return $result;
    }

    /**
     * 解析验证规则（$vt）
     * @param string|null $vt null=不设置，''=交互输入，string=形如 required;between:min=5|max=10 的规则列表
     * @return array|null 每条规则为 ['name' => 带 $ 前缀的规则名, 'options' => 选项键值（可为空）]
     */
    private function resolveVt(?string $vt): ?array
    {
        if ($vt === null) {
            return null;
        }

        if ($vt === '') {
            if (!$this->io->isInteractive()) {
                return null;
            }
            $line = $this->io->ask(
                "<question>请输入验证规则（多条用分号分隔，规则选项用冒号分隔、多个选项用竖线分隔且写成 名称=值，值可为数字/true/false/字符串，如 required 或 min:min=6|included=true；留空不设置验证）:</question> ",
                ''
            );
            $vt = trim((string)$line);
            if ($vt === '') {
                return null;
            }
        }

        $result = [];
        foreach (explode(';', $vt) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (strpos($token, ':') !== false) {
                list($rule, $param) = explode(':', $token, 2);
                $rule = trim($rule);
                $param = trim($param);
            } else {
                $rule = $token;
                $param = null;
            }
            // 规则名统一带 $ 前缀，输入时前缀可省略
            if (!preg_match('/^\$?[A-Za-z_][A-Za-z0-9_]*$/', $rule)) {
                $this->io->write("<error>无效的验证规则 '{$rule}'，规则名只能是字母、数字、下划线（\$ 前缀可省略）</error>");
                return null;
            }
            $item = ['name' => '$' . ltrim($rule, '$'), 'options' => []];
            if ($param !== null && $param !== '') {
                foreach (explode('|', $param) as $p) {
                    $p = trim($p);
                    if ($p === '') {
                        continue;
                    }
                    if (strpos($p, '=') === false) {
                        $this->io->write("<error>验证规则 '\${$rule}' 的选项 '{$p}' 格式无效，需写成 名称=值，多个选项用竖线分隔，如 between:min=5|max=10</error>");
                        return null;
                    }
                    list($key, $value) = explode('=', $p, 2);
                    $key = trim($key);
                    $value = trim($value);
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                        $this->io->write("<error>验证选项名 '{$key}' 无效，只能是字母、数字、下划线</error>");
                        return null;
                    }
                    $item['options'][$key] = $value;
                }
            }
            $result[] = $item;
        }

        if (empty($result)) {
            $this->io->write('<error>验证规则格式无效，请使用：required 或 required;between:min=5|max=10</error>');
            return null;
        }
        return $result;
    }

    /**
     * 构建 $filters 属性字符串
     */
    private function buildFiltersProperty(?array $filters): string
    {
        if ($filters === null || empty($filters)) {
            return '';
        }

        $parts = [];
        foreach ($filters as $item) {
            $escaped = Path::escapePhpString($item['name']);
            if (empty($item['params'])) {
                $parts[] = "'{$escaped}'";
                continue;
            }
            $paramParts = [];
            foreach ($item['params'] as $p) {
                $paramParts[] = "'" . Path::escapePhpString($p) . "'";
            }
            $parts[] = "'{$escaped}' => [" . implode(', ', $paramParts) . ']';
        }

        return "\n    protected \$filters = [" . implode(', ', $parts) . '];';
    }

    /**
     * 构建 $vt 属性字符串：无选项写成 '$required'，有选项写成 '$between' => ['min' => 5, 'max' => 10]
     */
    private function buildVtProperty(?array $vt): string
    {
        if ($vt === null || empty($vt)) {
            return '';
        }

        $parts = [];
        foreach ($vt as $rule) {
            $name = "'" . Path::escapePhpString($rule['name']) . "'";
            if (empty($rule['options'])) {
                $parts[] = $name;
                continue;
            }
            $optionParts = [];
            foreach ($rule['options'] as $key => $value) {
                $escapedKey = Path::escapePhpString((string)$key);
                $escapedValue = $this->vtValueLiteral($value);
                $optionParts[] = "'{$escapedKey}' => {$escapedValue}";
            }
            $parts[] = $name . ' => [' . implode(', ', $optionParts) . ']';
        }

        return "\n    protected \$vt = [" . implode(', ', $parts) . '];';
    }

    /**
     * $vt 选项值的字面量：纯数字与 true/false/null 裸写，其余按字符串加引号
     */
    private function vtValueLiteral($value): string
    {
        $text = (string)$value;
        if (preg_match('/^-?\d+(\.\d+)?$/', $text)) {
            return $text;
        }
        $lower = strtolower($text);
        if ($lower === 'true' || $lower === 'false' || $lower === 'null') {
            return $lower;
        }
        return "'" . Path::escapePhpString($text) . "'";
    }

    /**
     * 解析模型名（Select/Check/Radio/SelectPicker）
     * @param string|null $modelName null=无模型，''=交互输入，string=模型名
     * @param string $elementType 元素类型
     * @return array|null ['name' => 模型名, 'keyField' => 键字段, 'valueField' => 值字段] 或 null
     */
    private function resolveModel(?string $modelName, string $elementType): ?array
    {
        // 只有 Select/Check/Radio/SelectPicker 类型支持模型
        if (!in_array($elementType, ['Select', 'Check', 'Radio', 'SelectPicker'])) {
            if ($modelName !== null) {
                $this->io->write("<comment>模型参数仅支持 Select/Check/Radio/SelectPicker 类型，已忽略</comment>");
            }
            return null;
        }

        // 空字符串：交互输入
        if ($modelName === '') {
            if (!$this->io->isInteractive()) {
                $this->io->write('<comment>交互模式不可用，跳过模型设置</comment>');
                return null;
            }

            $modelName = $this->io->ask(
                "<question>请输入模型名称（留空不设置）:</question> ",
                ''
            );

            if (empty($modelName)) {
                return null;
            }
        }

        // 未指定模型
        if ($modelName === null) {
            return null;
        }

        // 转换为大驼峰
        $modelName = Path::toCamelCase($modelName);
        // 模型名与字段名会原样写进生成的 beforeRender 方法体，须为标识符
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $modelName)) {
            $this->io->write('<error>模型名称格式无效（只能包含字母、数字和下划线，且以字母开头），已跳过模型设置</error>');
            return null;
        }

        // 交互询问字段名
        $keyField = $this->askFieldName('请输入列表项下标字段名（默认 \'id\'）', 'id');

        $valueField = $this->askFieldName('请输入列表项值字段名（默认 \'name\'）', 'name');

        return [
            'name' => $modelName,
            'keyField' => $keyField,
            'valueField' => $valueField,
        ];
    }

    /**
     * 询问一个会写进生成代码的字段名：留空取默认值，格式非法则要求重新输入。
     */
    private function askFieldName(string $question, string $default): string
    {
        while (true) {
            $value = trim((string)$this->io->ask("<question>{$question}:</question> ", $default));
            if ($value === '') {
                return $default;
            }
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $value)) {
                return $value;
            }
            $this->io->write('<error>字段名无效（只能包含字母、数字和下划线，且以字母开头），请重新输入</error>');
        }
    }

    /**
     * 将下划线命名转换为大驼峰命名
     */

    /**
     * 将驼峰命名转换为小写下划线命名
     */
}
