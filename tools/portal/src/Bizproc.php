<?php
/**
 * Шаблоны бизнес-процессов и роботы стадий в спецификации портала (раздел bizproc).
 *
 * Шаблон и роботы пишутся в формате спецификации tools/bpt (SPEC.md) с плейсхолдерами по кодам
 * спецификации — {{field:PM}}, {{field:D16_PROJECTS/PM}}, {{stage:APPROVAL}}, {{group:D16_FIN_DIRECTOR}},
 * {{smart:D16_PROJECTS}}, {{template:D16_PAYMENT_APPROVAL}}. Снимок для сборщика bpt строится из живого
 * состояния портала (ID — оттуда), поэтому в спецификации ID нет. Шаблон узнаётся по SYSTEM_CODE (код в
 * спецификации), впервые — по имени; обновляется по тому же ID с резервной выгрузкой (remote/apply.php).
 *
 * Чистый PHP без Битрикса: сборка, сравнение и разбор проверяются тестами без портала.
 */

declare(strict_types=1);

final class Bizproc
{
    /** Автозапуск шаблона → AUTO_EXECUTE (CBPDocumentEventType: 1 — создание, 2 — изменение). */
    public const AUTOSTART = ['none' => 0, 'create' => 1, 'update' => 2, 'create_update' => 3];

    /** Шаблон, которого ещё нет на портале: ID подставит remote/apply.php по SYSTEM_CODE. */
    public const MARKER = '@@PORTAL-TEMPLATE:%s@@';
    public const MARKER_PATTERN = '/@@PORTAL-TEMPLATE:([A-Z][A-Z0-9_]*)@@/';

    /** Ключи робота поверх шага bpt. */
    public const ROBOT_KEYS = ['delay', 'after_previous', 'condition'];

    /** Виды условия робота: как when у ветки tools/bpt (условия ядра для роботов — поля документа и результаты роботов). */
    public const ROBOT_CONDITIONS = ['fieldcondition', 'mixedcondition'];

    /** Единицы задержки робота → valueType ядра (DelayInterval: i — минуты). */
    public const DELAY_UNITS = ['m' => 'i', 'h' => 'h', 'd' => 'd'];

    /** Системные поля документа смарт-процесса (часть, нужная шаблонам) — для снимка в check без портала. */
    private const SYSTEM_FIELDS = ['ID' => 'int', 'TITLE' => 'string', 'STAGE_ID' => 'select', 'ASSIGNED_BY_ID' => 'user',
        'ASSIGNED_BY_PRINTABLE' => 'string', 'CREATED_BY' => 'user', 'OPPORTUNITY' => 'double', 'CURRENCY_ID' => 'select',
        'OBSERVER_IDS' => 'user'];

    private const TEMPLATE_KEYS =['process', 'name', 'description', 'autostart', 'active', 'file', 'spec'];

    /** Тип поля спецификации → тип поля БП (для снимка в check без портала). */
    private const BP_TYPES = ['string' => 'string', 'integer' => 'int', 'double' => 'double', 'boolean' => 'bool',
        'date' => 'date', 'datetime' => 'datetime', 'file' => 'file', 'employee' => 'user', 'url' => 'string',
        'money' => 'UF:money', 'crm' => 'UF:crm', 'enumeration' => 'select'];

    public static function requireBpt(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/bpt/src/*.php') ?: [] as $file) {
            require_once $file;
        }
        if (!class_exists('Compiler')) {
            throw new PortalException('не найден сборщик tools/bpt (нужен рядом с tools/portal)');
        }
    }

    // --- спецификация --------------------------------------------------------------------------

    /** Шаблон с file: — спецификация bpt подставляется в spec (путь — от файла спецификации портала). */
    public static function inlineFiles(array $raw, string $dir): array
    {
        foreach ((array) ($raw['bizproc']['templates'] ?? []) as $code => $tpl) {
            if (!is_array($tpl) || !isset($tpl['file'])) {
                continue;
            }
            $path = (string) $tpl['file'];
            $full = preg_match('~^([A-Za-z]:)?[/\\\\]~', $path) ? $path : $dir . '/' . $path;
            if (!is_file($full)) {
                throw new PortalException("bizproc.templates.{$code}.file: нет файла {$full}");
            }
            $text = (string) file_get_contents($full);
            $spec = Spec::parse($text, str_ends_with(strtolower($full), '.json') ? 'json' : 'yaml');
            // фрагменты (use/imports) раскрываются при чтении: дальше шаблон — обычные шаги
            try {
                $spec = Fragments::expand($spec, dirname($full));
            } catch (BptException $e) {
                throw new PortalException("bizproc.templates.{$code}.file: " . $e->getMessage());
            }
            $raw['bizproc']['templates'][$code]['spec'] = $spec;
        }
        return $raw;
    }

    /**
     * Канонический вид раздела: templates — код → {process, name, description, autostart, active, file, spec};
     * robots — процесс → стадия → шаги. Ошибки — через $error(путь, текст).
     */
    public static function normalize(mixed $raw, array $types, callable $error): array
    {
        $out = ['templates' => [], 'robots' => []];
        if ($raw === null) {
            return $out;
        }
        if (!is_array($raw) || ($raw && array_is_list($raw))) {
            $error('bizproc', 'ожидается объект {templates, robots}');
            return $out;
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['templates', 'robots'], true)) {
                $error("bizproc.{$key}", 'неизвестный ключ; допустимы: templates, robots');
            }
        }
        foreach ((array) ($raw['templates'] ?? []) as $code => $tpl) {
            $path = "bizproc.templates.{$code}";
            if (!is_string($code) || !preg_match(PortalModel::CODE_PATTERN, $code)) {
                $error($path, 'код шаблона (SYSTEM_CODE) — латиница в верхнем регистре, цифры и _');
                continue;
            }
            if (!is_array($tpl)) {
                $error($path, 'ожидается объект {process, name, file | spec, autostart, active, description}');
                continue;
            }
            foreach (array_keys($tpl) as $key) {
                if (!in_array($key, self::TEMPLATE_KEYS, true)) {
                    $error("{$path}.{$key}", 'неизвестный ключ; допустимы: ' . implode(', ', self::TEMPLATE_KEYS));
                }
            }
            $process = $tpl['process'] ?? null;
            if (!is_string($process) || !isset($types[$process])) {
                $error("{$path}.process", 'смарт-процесс из этой спецификации (код)');
            } elseif (($types[$process]['features']['bizproc'] ?? null) === false) {
                $error("{$path}.process", "у {$process} выключены бизнес-процессы (features.bizproc)");
            }
            $name = is_string($tpl['name'] ?? null) ? trim($tpl['name']) : '';
            if ($name === '') {
                $error("{$path}.name", 'ожидается непустая строка — имя шаблона на портале');
            }
            $autostart = $tpl['autostart'] ?? 'none';
            if (!is_string($autostart) || !isset(self::AUTOSTART[$autostart])) {
                $error("{$path}.autostart", 'допустимо: ' . implode(', ', array_keys(self::AUTOSTART)));
                $autostart = 'none';
            }
            $active = $tpl['active'] ?? true;
            if (!is_bool($active)) {
                $error("{$path}.active", 'ожидается true или false');
                $active = true;
            }
            $spec = $tpl['spec'] ?? null;
            if (!is_array($spec) || !is_array($spec['steps'] ?? null)) {
                $error($path, 'нужен file (спецификация tools/bpt) или spec с шагами steps');
                $spec = ['steps' => []];
            }
            $spec['name'] = $name;
            $out['templates'][$code] = ['process' => (string) $process, 'name' => $name,
                'description' => is_string($tpl['description'] ?? null) ? trim($tpl['description']) : '',
                'autostart' => $autostart, 'active' => $active,
                'file' => is_string($tpl['file'] ?? null) ? $tpl['file'] : null, 'spec' => $spec];
        }
        ksort($out['templates']);
        foreach ((array) ($raw['robots'] ?? []) as $process => $stages) {
            $path = "bizproc.robots.{$process}";
            if (!is_string($process) || !isset($types[$process])) {
                $error($path, 'смарт-процесс из этой спецификации (код)');
                continue;
            }
            if (($types[$process]['features']['automation'] ?? null) === false) {
                $error($path, "у {$process} выключены роботы (features.automation)");
            }
            if (!is_array($stages) || ($stages && array_is_list($stages))) {
                $error($path, 'ожидается объект «код стадии: список роботов»');
                continue;
            }
            $known = array_column($types[$process]['stages'] ?? [], 'code');
            foreach ($stages as $stage => $robots) {
                $p = "{$path}.{$stage}";
                if (!in_array((string) $stage, $known, true)) {
                    $error($p, "стадии {$stage} нет в stages {$process}");
                    continue;
                }
                if ($robots === null) {
                    $robots = [];
                }
                if (!is_array($robots) || !array_is_list($robots)) {
                    $error($p, 'ожидается список роботов (шаги tools/bpt); [] — убрать всех роботов стадии');
                    continue;
                }
                foreach ($robots as $i => $robot) {
                    self::robotKeys($robot, "{$p}[{$i}]", $error);
                }
                $out['robots'][$process][(string) $stage] = $robots;
            }
            ksort($out['robots'][$process]);
        }
        ksort($out['robots']);
        foreach ($out['robots'] as $process => $stages) {
            if (!$stages) {
                unset($out['robots'][$process]);
            }
        }
        return $out;
    }

    private static function robotKeys(mixed $robot, string $path, callable $error): void
    {
        if (!is_array($robot) || count($robot) !== 1 || !is_array(reset($robot))) {
            $error($path, 'робот — объект с одним действием, как шаг tools/bpt: «- change_stage: {…}»');
            return;
        }
        $body = reset($robot);
        foreach (['on_yes', 'on_no', 'steps', 'branches', 'when', 'else'] as $key) {
            if (array_key_exists($key, $body)) {
                $error($path, "у робота не бывает «{$key}»: роботы стадии — плоский список");
            }
        }
        if (isset($body['delay'])) {
            $delay = $body['delay'];
            if (!is_array($delay) || !is_int($delay['value'] ?? null) || $delay['value'] < 1
                || !isset(self::DELAY_UNITS[$delay['unit'] ?? '']) || array_diff(array_keys($delay), ['value', 'unit'])) {
                $error("{$path}.delay", 'ожидается {value: число ≥ 1, unit: m | h | d} — «через N минут/часов/дней»');
            }
        }
        if (isset($body['after_previous']) && !is_bool($body['after_previous'])) {
            $error("{$path}.after_previous", 'ожидается true или false');
        }
        if (array_key_exists('condition', $body)) {
            $when = $body['condition'];
            $kind = is_array($when) && count($when) === 1 ? (string) array_key_first($when) : '';
            if (!in_array($kind, self::ROBOT_CONDITIONS, true) || !is_array($when[$kind]) || !$when[$kind]
                || !array_is_list($when[$kind])) {
                $error("{$path}.condition", 'ожидается {fieldcondition: [[поле, оператор, значение, связка], …]} или'
                    . ' {mixedcondition: [{object, field, operator, value, joiner}, …]} — как when у ветки tools/bpt');
            }
        }
    }

    /** Что прочитать на портале для раздела (вход remote/state.php). */
    public static function request(array $spec, bool $all = false): ?array
    {
        $bp = $spec['bizproc'] ?? ['templates' => [], 'robots' => []];
        if (!$all && !$bp['templates'] && !$bp['robots']) {
            return null;
        }
        $templates = [];
        foreach ($bp['templates'] as $code => $tpl) {
            $templates[$code] = ['process' => $tpl['process'], 'name' => $tpl['name']];
        }
        $robots = [];
        foreach ($bp['robots'] as $process => $stages) {
            $robots[$process] = array_keys($stages);
        }
        return ['templates' => $templates, 'robots' => $robots, 'all' => $all];
    }

    // --- снимок для сборщика bpt ---------------------------------------------------------------

    /**
     * Снимок для документа $process. $live — состояние портала (remote/state.php); null — снимок по
     * спецификации с условными ID (check без портала). Ключи — коды спецификации.
     */
    public static function snapshot(array $spec, ?array $live, string $process): Snapshot
    {
        $types = [];
        $i = 0;
        foreach ($spec['smart_processes'] as $code => $type) {
            $i++;
            if ($live !== null) {
                $have = $live['smart_processes'][$code] ?? null;
                if ($have === null || !isset($have['ids'])) {
                    continue;
                }
                $fields = [];
                foreach (array_keys($have['fields']) as $field) {
                    // код поля из цифр (поле, заведённое на портале вручную) PHP делает ключом-числом
                    $fields[$field] = PortalModel::ufName((int) $have['ids']['type_id'], (string) $field);
                }
                $types[$code] = ['etid' => (int) $have['ids']['entity_type_id'], 'prefix' => (string) $have['ids']['stage_prefix'],
                    'stages' => array_column($have['stages'], 'code'), 'fields' => $fields,
                    'document_fields' => $live['bizproc']['document_fields'][$code] ?? []];
                continue;
            }
            $etid = 1000 + $i;
            $fields = [];
            $documentFields = [];
            foreach (self::SYSTEM_FIELDS as $field => $bpType) {
                $documentFields[$field] = ['Name' => $field, 'Type' => $bpType, 'Multiple' => false];
            }
            foreach ($type['fields'] as $field => $def) {
                $uf = PortalModel::ufName($i, $field);
                $fields[$field] = $uf;
                $documentFields[$uf] = ['Name' => $def['label'], 'Type' => self::BP_TYPES[$def['type']] ?? 'string',
                    'Multiple' => $def['multiple'] ?? false];
                if ($def['type'] === 'crm') {   // у привязки ядро даёт ещё текстовое «… (текст)»
                    $documentFields[$uf . '_PRINTABLE'] = ['Name' => $def['label'] . ' (текст)', 'Type' => 'string', 'Multiple' => false];
                }
            }
            $types[$code] = ['etid' => $etid, 'prefix' => "DT{$etid}_0:",
                'stages' => array_column($type['stages'] ?? [], 'code'), 'fields' => $fields, 'document_fields' => $documentFields];
        }
        // поле связи с родителем: {{field:PARENT_ID_<КОД>}} → PARENT_ID_<entityTypeId родителя>
        foreach ($types as $code => $type) {
            $parents = $live !== null ? ($live['smart_processes'][$code]['parents'] ?? [])
                : ($spec['smart_processes'][$code]['parents'] ?? []);
            foreach (array_keys($parents ?? []) as $parent) {
                if (!isset($types[$parent])) {
                    continue;
                }
                $name = PortalModel::PARENT_FIELD_PREFIX . $types[$parent]['etid'];
                $types[$code]['fields'][PortalModel::PARENT_FIELD_PREFIX . $parent] = $name;
                $types[$code]['document_fields'][$name] ??= ['Name' => $spec['smart_processes'][$parent]['title'] ?? $parent,
                    'Type' => self::BP_TYPES['crm'], 'Multiple' => false];   // ядро: UF:crm без «(текст)»
            }
        }
        if (!isset($types[$process])) {
            throw new PortalException("смарт-процесса {$process} ещё нет на портале");
        }
        $own = $types[$process];
        $data = ['document' => 'DYNAMIC_' . $own['etid'], 'fields' => $own['fields'], 'stages' => [], 'users' => [],
            'groups' => [], 'smart' => [], 'templates' => [], 'document_fields' => $own['document_fields'], 'related' => []];
        foreach ($types as $code => $type) {
            $data['smart'][$code] = (string) $type['etid'];
            foreach ($type['stages'] as $stage) {
                $data['stages'][$code === $process ? $stage : "{$code}/{$stage}"] = $type['prefix'] . $stage;
            }
            if ($code !== $process) {
                $data['related'][$code] = ['fields' => $type['fields'], 'document_fields' => $type['document_fields']];
            }
        }
        $g = 0;
        foreach ($live === null ? array_keys($spec['groups']) : [] as $code) {
            $data['groups'][$code] = 'group_g' . (900 + (++$g));
        }
        foreach ($live['groups'] ?? [] as $code => $group) {
            if (isset($group['id'])) {
                $data['groups'][$code] = 'group_g' . $group['id'];
            }
        }
        foreach (array_keys($spec['bizproc']['templates'] ?? []) as $code) {
            $data['templates'][$code] = sprintf(self::MARKER, $code);
        }
        foreach ($live['bizproc']['template_ids'] ?? [] as $code => $id) {
            $data['templates'][$code] = (string) $id;
        }
        return Snapshot::fromArray($data, $live === null ? 'спецификация (условные ID, check)' : 'портал');
    }

    // --- сборка ----------------------------------------------------------------------------------

    /** @return array{bpt: array, errors: string[], warnings: string[]} */
    public static function compileTemplate(array $tpl, Snapshot $snapshot): array
    {
        return (new Compiler(Catalog::load(), $snapshot, true))->compile($tpl['spec']);
    }

    /**
     * Роботы стадии: шаги bpt → массивы робота для Automation\Engine\Template::save.
     *
     * @return array{robots: array[], errors: string[], warnings: string[]}
     */
    public static function compileRobots(array $steps, Snapshot $snapshot): array
    {
        $extra = [];
        $clean = [];
        foreach ($steps as $i => $step) {
            $alias = (string) array_key_first($step);
            $body = $step[$alias];
            $extra[$i] = array_intersect_key($body, array_flip(self::ROBOT_KEYS));
            $clean[] = [$alias => array_diff_key($body, array_flip(self::ROBOT_KEYS))];
        }
        $result = (new Compiler(Catalog::load(), $snapshot, true))->compile(['bizproc' => 1, 'name' => 'robots', 'steps' => $clean]);
        $nodes = $result['bpt']['TEMPLATE'][0]['Children'] ?? [];
        $names = [];   // id шага → имя робота: в mixedcondition объект «@id» — результат робота выше
        foreach ($clean as $i => $step) {
            $id = $step[array_key_first($step)]['id'] ?? null;
            if (is_string($id) && isset($nodes[$i])) {
                $names[$id] = (string) $nodes[$i]['Name'];
            }
        }
        $robots = [];
        foreach ($nodes as $i => $node) {
            $robot = ['Name' => $node['Name'], 'Type' => $node['Type'], 'Activated' => $node['Activated'] ?? 'Y',
                'Properties' => $node['Properties']];
            if (isset($extra[$i]['delay'])) {
                $robot['Delay'] = ['type' => 'after', 'value' => $extra[$i]['delay']['value'],
                    'valueType' => self::DELAY_UNITS[$extra[$i]['delay']['unit']], 'basis' => '{=System:Now}',
                    'workTime' => false, 'waitWorkDay' => false, 'inTime' => null];
            }
            if (!empty($extra[$i]['after_previous'])) {
                $robot['ExecuteAfterPrevious'] = 1;
            }
            if (isset($extra[$i]['condition'])) {
                $rows = self::compileCondition($extra[$i]['condition'], $snapshot, $names, "робот {$i}", $result['errors']);
                $robot['Condition'] = ['type' => 'mixed', 'items' => self::conditionItems($rows)];
            }
            $robots[] = $robot;
        }
        // «ожидание без таймаута» и пр. у роботов не про них: пауза задаётся задержкой робота
        $warnings = array_values(array_filter($result['warnings'], fn ($w) => !str_contains($w, 'ожидание без таймаута')));
        return ['robots' => $robots, 'errors' => $result['errors'], 'warnings' => $warnings];
    }

    /**
     * Условие робота (when ветки tools/bpt) → строки mixedcondition ядра {object, field, operator, value, joiner}.
     * Собирается тем же сборщиком, что ветка «если»: плейсхолдеры, операторы и «или» в первой строке проверяются
     * одинаково. joiner строки — связка с предыдущей (0 «и», 1 «или»), как в шаблоне.
     */
    private static function compileCondition(array $when, Snapshot $snapshot, array $names, string $label, array &$errors): array
    {
        $result = (new Compiler(Catalog::load(), $snapshot, true))->compile(['bizproc' => 1, 'name' => 'condition',
            'steps' => [['if' => ['title' => 'Условие робота',
                'branches' => [['when' => $when, 'steps' => []], ['else' => true, 'steps' => []]]]]]]);
        foreach ($result['errors'] as $e) {
            $errors[] = "{$label}: условие: {$e}";
        }
        $rows = self::conditionRows($result['bpt']['TEMPLATE'][0]['Children'][0]['Children'][0]['Properties'] ?? []);
        foreach ($rows as $k => $row) {
            if (str_starts_with($row['object'], '@')) {
                $id = substr($row['object'], 1);
                if (!isset($names[$id])) {
                    $errors[] = "{$label}: условие: объект «@{$id}» — нет робота с таким id выше";
                    continue;
                }
                $rows[$k]['object'] = $names[$id];
            }
        }
        return $rows;
    }

    /** fieldcondition / mixedcondition ветки (свойства IfElseBranch) → строки mixedcondition. */
    public static function conditionRows(array $props): array
    {
        $rows = [];
        foreach ($props['mixedcondition'] ?? [] as $row) {
            $rows[] = ['object' => (string) ($row['object'] ?? 'Document'), 'field' => (string) ($row['field'] ?? ''),
                'operator' => (string) ($row['operator'] ?? '='), 'value' => $row['value'] ?? '', 'joiner' => (int) ($row['joiner'] ?? 0)];
        }
        foreach ($props['fieldcondition'] ?? [] as $row) {
            $rows[] = ['object' => 'Document', 'field' => (string) ($row[0] ?? ''), 'operator' => (string) ($row[1] ?? '='),
                'value' => $row[2] ?? '', 'joiner' => (int) ($row[3] ?? 0)];
        }
        return $rows;
    }

    /** Строки mixedcondition → items робота (Automation\Engine\ConditionGroup): связка — со следующей строкой. */
    public static function conditionItems(array $rows): array
    {
        $items = [];
        foreach (array_values($rows) as $k => $row) {
            $next = $rows[$k + 1] ?? null;
            $items[] = [['object' => $row['object'], 'field' => $row['field'], 'operator' => $row['operator'], 'value' => $row['value']],
                $next !== null && (int) $next['joiner'] === 1 ? 'OR' : 'AND'];
        }
        return $items;
    }

    /** Условие робота для сравнения: items робота или строки с портала → строки mixedcondition; пусто — null. */
    public static function canonCondition(mixed $condition): ?array
    {
        if (!is_array($condition) || !$condition) {
            return null;
        }
        if (isset($condition['items'])) {
            $rows = [];
            $joiner = 0;
            foreach ($condition['items'] as [$item, $next]) {
                $rows[] = ['object' => (string) ($item['object'] ?? 'Document'), 'field' => (string) $item['field'],
                    'operator' => (string) $item['operator'], 'value' => $item['value'] ?? '', 'joiner' => $joiner];
                $joiner = $next === 'OR' ? 1 : 0;
            }
            return $rows ?: null;
        }
        return array_values($condition);
    }

    /** Проверка без портала: всё собирается по условным ID. @return array{errors: string[], warnings: string[]} */
    public static function checkOffline(array $spec): array
    {
        $errors = $warnings = [];
        foreach (self::units($spec) as $unit) {
            $snapshot = self::snapshot($spec, null, $unit['process']);
            $result = $unit['kind'] === 'template'
                ? self::compileTemplate($unit['tpl'], $snapshot) : self::compileRobots($unit['steps'], $snapshot);
            foreach ($result['errors'] as $e) {
                $errors[] = "{$unit['label']}: {$e}";
            }
            foreach ($result['warnings'] as $w) {
                $warnings[] = "{$unit['label']}: {$w}";
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** Шаблоны, затем роботы: в apply шаблон создаётся раньше робота, который его запускает. */
    private static function units(array $spec): array
    {
        $units = [];
        foreach ($spec['bizproc']['templates'] ?? [] as $code => $tpl) {
            $units[] = ['kind' => 'template', 'code' => $code, 'process' => $tpl['process'], 'tpl' => $tpl,
                'label' => "шаблон {$code}"];
        }
        foreach ($spec['bizproc']['robots'] ?? [] as $process => $stages) {
            foreach ($stages as $stage => $steps) {
                $units[] = ['kind' => 'robots', 'process' => $process, 'stage' => $stage, 'steps' => $steps,
                    'label' => "роботы {$process}/{$stage}"];
            }
        }
        return $units;
    }

    // --- сравнение -----------------------------------------------------------------------------

    /**
     * Операции template.set и robots.set. $defer — в основном плане есть изменения (поля, стадии, группы):
     * то, что не собирается по живому порталу, — замечание «повторите plan после apply», а не ошибка.
     *
     * @return array{ops: array, errors: string[], notes: string[], warnings: string[]}
     */
    public static function diff(array $spec, array $live, bool $defer): array
    {
        $ops = $errors = $notes = $warnings = [];
        foreach ($live['bizproc']['errors'] ?? [] as $error) {
            $errors[] = $error;
        }
        foreach (self::units($spec) as $unit) {
            try {
                $snapshot = self::snapshot($spec, $live, $unit['process']);
            } catch (PortalException $e) {
                $notes[] = "{$unit['label']}: {$e->getMessage()} — сравню после apply (повторите plan)";
                continue;
            }
            $result = $unit['kind'] === 'template'
                ? self::compileTemplate($unit['tpl'], $snapshot) : self::compileRobots($unit['steps'], $snapshot);
            foreach ($result['warnings'] as $w) {
                $warnings[] = "{$unit['label']}: {$w}";
            }
            if ($result['errors']) {
                if ($defer) {
                    $notes[] = "{$unit['label']}: соберу после остальных изменений (повторите plan после apply): {$result['errors'][0]}";
                } else {
                    foreach ($result['errors'] as $e) {
                        $errors[] = "{$unit['label']}: {$e}";
                    }
                }
                continue;
            }
            if ($unit['kind'] === 'template') {
                $op = self::templateOp($unit['code'], $unit['tpl'], $result['bpt'], $live['bizproc']['templates'][$unit['code']] ?? null);
            } else {
                $have = $live['bizproc']['robots'][$unit['process']][$unit['stage']] ?? [];
                $op = self::canonRobots($have) === self::canonRobots($result['robots']) ? null
                    : ['op' => 'robots.set', 'process' => $unit['process'], 'stage' => $unit['stage'],
                        'robots' => $result['robots'], 'was' => count($have)];
            }
            if ($op !== null) {
                $ops[] = $op;
            }
        }
        return ['ops' => $ops, 'errors' => $errors, 'notes' => $notes, 'warnings' => $warnings];
    }

    private static function templateOp(string $code, array $tpl, array $bpt, ?array $have): ?array
    {
        $want = ['name' => $tpl['name'], 'description' => $tpl['description'],
            'auto_execute' => self::AUTOSTART[$tpl['autostart']], 'active' => $tpl['active'],
            'content' => self::canon(self::content($bpt))];
        $changes = [];
        if ($have === null) {
            $changes = ['create'];
        } else {
            if ($have['found_by'] === 'name') {
                $changes[] = 'system_code';
            }
            foreach (['name', 'description', 'auto_execute', 'active'] as $key) {
                if ($have[$key] !== $want[$key]) {
                    $changes[] = $key;
                }
            }
            if (self::canon(self::content($have)) !== $want['content']) {
                $changes[] = 'content';
            }
        }
        if (!$changes) {
            return null;
        }
        return ['op' => 'template.set', 'code' => $code, 'process' => $tpl['process'], 'name' => $tpl['name'],
            'description' => $tpl['description'], 'auto_execute' => $want['auto_execute'], 'active' => $tpl['active'],
            'changes' => $changes, 'bpt' => base64_encode(gzcompress(serialize($bpt), 9)),
            'was' => $have === null ? null : ['id' => $have['id'], 'name' => $have['name']]];
    }

    /** Содержимое шаблона: дерево и описания полей (DOCUMENT_FIELDS не сравниваются — импорт их не пишет). */
    private static function content(array $tpl): array
    {
        $get = fn (string $upper, string $lower) => $tpl[$upper] ?? $tpl[$lower] ?? [];
        $tree = $get('TEMPLATE', 'template');
        // пустой комментарий корня дизайнер не пишет, сборщик пишет '' — для дизайнера это одно и то же
        if (($tree[0]['Properties']['EditorComment'] ?? null) === '') {
            unset($tree[0]['Properties']['EditorComment']);
        }
        return ['TEMPLATE' => $tree, 'PARAMETERS' => $get('PARAMETERS', 'parameters') ?: [],
            'VARIABLES' => $get('VARIABLES', 'variables') ?: [], 'CONSTANTS' => $get('CONSTANTS', 'constants') ?: []];
    }

    /** Роботы для сравнения: то, что задаёт спецификация (без служебных DelayName и подписи задержки). */
    public static function canonRobots(array $robots): string
    {
        $out = [];
        foreach ($robots as $robot) {
            $delay = $robot['Delay'] ?? null;
            $out[] = ['Name' => (string) $robot['Name'], 'Type' => (string) $robot['Type'],
                'Activated' => (string) ($robot['Activated'] ?? 'Y'), 'Properties' => $robot['Properties'] ?? [],
                'Delay' => is_array($delay) ? [(string) $delay['type'], (string) $delay['value'], (string) $delay['valueType'],
                    (bool) ($delay['workTime'] ?? false)] : null,
                'AfterPrevious' => (int) ($robot['ExecuteAfterPrevious'] ?? 0) === 1,
                // значение условия — списком: у поля «сотрудник» ядро хранит массив (["group_g16"]) и из одной строки
                'Condition' => array_map(fn (array $row) => ['value' => array_values((array) $row['value'])] + $row,
                    self::canonCondition($robot['Condition'] ?? null) ?? [])];
        }
        return self::canon($out);
    }

    /** Сравнимый вид: объекты без порядка ключей, скаляры строками (ядро хранит «50» и 50 одинаково). */
    public static function canon(mixed $value): string
    {
        return json_encode(self::canonTree($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function canonTree(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[(string) $k] = self::canonTree($v);
            }
            if (!array_is_list($value)) {
                ksort($out, SORT_STRING);
            } else {
                $out = array_values($out);
            }
            return $out;
        }
        if (is_bool($value)) {
            return $value ? 'Y' : 'N';
        }
        return $value === null ? null : (string) $value;
    }

    // --- выгрузка (pull) -----------------------------------------------------------------------

    /**
     * Живые шаблоны и роботы → раздел bizproc документа спецификации. $spec — спецификация, по которой
     * строится снимок (коды процессов, групп); $only — выгружать только названное в ней.
     */
    public static function pull(array $spec, array $live, bool $only): array
    {
        $out = ['templates' => [], 'robots' => []];
        $catalog = Catalog::load();
        foreach ($live['bizproc']['templates'] ?? [] as $code => $have) {
            if ($have === null || !isset($spec['smart_processes'][$have['process']])) {
                continue;
            }
            $snapshot = self::snapshot($spec, $live, $have['process']);
            $decompiled = self::relatedPlaceholders(
                (new Decompiler($catalog, $snapshot, true))->decompile(self::content($have))['spec'], $snapshot);
            unset($decompiled['name']);
            $tpl = ['process' => $have['process'], 'name' => $have['name']];
            if ($have['description'] !== '') {
                $tpl['description'] = $have['description'];
            }
            $autostart = array_search($have['auto_execute'], self::AUTOSTART, true);
            if ($autostart !== 'none') {
                $tpl['autostart'] = $autostart === false ? 'none' : $autostart;
            }
            if (!$have['active']) {
                $tpl['active'] = false;
            }
            $out['templates'][$code] = $tpl + ['spec' => $decompiled];
        }
        foreach ($live['bizproc']['robots'] ?? [] as $process => $stages) {
            if (!isset($spec['smart_processes'][$process])) {
                continue;
            }
            $snapshot = self::snapshot($spec, $live, $process);
            foreach ($stages as $stage => $robots) {
                if (!$robots && !$only) {
                    continue;
                }
                $nodes = [];
                foreach ($robots as $robot) {
                    $node = ['Type' => $robot['Type'], 'Name' => $robot['Name'], 'Activated' => $robot['Activated'] ?? 'Y',
                        'Node' => null, 'Properties' => $robot['Properties'] ?? [], 'Children' => []];
                    $rows = self::canonCondition($robot['Condition'] ?? null);
                    if ($rows !== null) {   // условие — веткой «если»: разборщик заменит ID на плейсхолдеры, как в шаблонах
                        $node = ['Type' => 'IfElseActivity', 'Name' => 'C' . $robot['Name'], 'Activated' => 'Y', 'Node' => null,
                            'Properties' => ['Title' => 'Условие'], 'Children' => [
                                ['Type' => 'IfElseBranchActivity', 'Name' => 'B' . $robot['Name'], 'Activated' => 'Y', 'Node' => null,
                                    'Properties' => ['Title' => 'Условие', 'mixedcondition' => $rows], 'Children' => [$node]],
                                ['Type' => 'IfElseBranchActivity', 'Name' => 'E' . $robot['Name'], 'Activated' => 'Y', 'Node' => null,
                                    'Properties' => ['Title' => 'Условие', 'truecondition' => '1'], 'Children' => []]]];
                    }
                    $nodes[] = $node;
                }
                $bpt = ['TEMPLATE' => [['Type' => 'SequentialWorkflowActivity', 'Name' => 'Template', 'Activated' => 'Y',
                    'Properties' => ['Title' => 'Bizproc Automation template'], 'Children' => $nodes]],
                    'PARAMETERS' => [], 'VARIABLES' => [], 'CONSTANTS' => []];
                $steps = self::relatedPlaceholders(
                    (new Decompiler($catalog, $snapshot, true))->decompile($bpt)['spec'], $snapshot)['steps'];
                foreach ($robots as $i => $robot) {
                    if (isset($steps[$i]['if'])) {
                        [$steps[$i], $when] = self::unwrapCondition($steps[$i]['if']);
                    }
                    $alias = (string) array_key_first($steps[$i]);
                    if (isset($when)) {
                        $steps[$i][$alias]['condition'] = $when;
                        unset($when);
                    }
                    $delay = $robot['Delay'] ?? null;
                    if (is_array($delay) && ($delay['type'] ?? '') === 'after' && (int) ($delay['value'] ?? 0) > 0) {
                        $unit = array_search((string) $delay['valueType'], self::DELAY_UNITS, true);
                        $steps[$i][$alias]['delay'] = ['value' => (int) $delay['value'], 'unit' => $unit === false ? 'd' : $unit];
                    }
                    if ((int) ($robot['ExecuteAfterPrevious'] ?? 0) === 1) {
                        $steps[$i][$alias]['after_previous'] = true;
                    }
                }
                $out['robots'][$process][$stage] = $steps;
            }
        }
        return $out;
    }

    /**
     * Ветка «если» с роботом (pull) → [шаг робота, условие]. Условие только по полям документа — fieldcondition
     * (короче и как в шаблонах), с результатами роботов — mixedcondition.
     */
    private static function unwrapCondition(array $if): array
    {
        $branch = $if['branches'][0];
        $step = $branch['steps'][0];
        $rows = $branch['when']['mixedcondition'] ?? [];
        if ($rows && !array_filter($rows, fn ($row) => ($row['object'] ?? 'Document') !== 'Document')) {
            return [$step, ['fieldcondition' => array_map(fn ($row) => [$row['field'], $row['operator'], $row['value'],
                (string) $row['joiner']], $rows)]];
        }
        return [$step, ['mixedcondition' => $rows]];
    }

    /**
     * Разбор tools/bpt знает только поля своего документа: поля связанных смарт-процессов (UF_CRM_6_PM)
     * → {{field:D16_PROJECTS/PM}}. Типы результатов «Получить информацию об элементе CRM» (DynamicEntityFields)
     * убираются — сборщик заполняет их по снимку так же, как при первой выкладке.
     */
    private static function relatedPlaceholders(array $spec, Snapshot $snapshot): array
    {
        $map = [];
        foreach ($snapshot->toArray()['related'] ?? [] as $process => $section) {
            foreach ($section['fields'] as $code => $uf) {
                $map[(string) $uf] = "{{field:{$process}/{$code}}}";
            }
        }
        uksort($map, fn ($a, $b) => strlen($b) <=> strlen($a));
        $walk = function (mixed $value) use (&$walk, $map): mixed {
            if (is_string($value)) {
                foreach ($map as $uf => $placeholder) {
                    $value = (string) preg_replace('/(?<![A-Z0-9_])' . preg_quote($uf, '/') . '(?![A-Z0-9_])/', $placeholder, $value);
                }
                return $value;
            }
            if (!is_array($value)) {
                return $value;
            }
            if (isset($value['get_smart_item']) && is_array($value['get_smart_item'])) {
                unset($value['get_smart_item']['DynamicEntityFields']);
            }
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? $walk($key) : $key] = $walk($item);
            }
            return $out;
        };
        return $walk($spec);
    }

    /** Канонический раздел → документ (pull, toDocument): пустое не выводится, file важнее spec. */
    public static function toDocument(array $bizproc): array
    {
        $doc = [];
        foreach ($bizproc['templates'] ?? [] as $code => $tpl) {
            $item = ['process' => $tpl['process'], 'name' => $tpl['name']];
            if (($tpl['description'] ?? '') !== '') {
                $item['description'] = $tpl['description'];
            }
            if (($tpl['autostart'] ?? 'none') !== 'none') {
                $item['autostart'] = $tpl['autostart'];
            }
            if (($tpl['active'] ?? true) === false) {
                $item['active'] = false;
            }
            if (($tpl['file'] ?? null) !== null) {
                $item['file'] = $tpl['file'];
            } else {
                $spec = $tpl['spec'];
                unset($spec['name']);
                $item['spec'] = $spec;
            }
            $doc['templates'][$code] = $item;
        }
        if (!empty($bizproc['robots'])) {
            $doc['robots'] = $bizproc['robots'];
        }
        return $doc;
    }

    public static function describe(array $op): string
    {
        return match ($op['op']) {
            'template.set' => ($op['was'] === null ? '+' : '~') . " шаблон БП {$op['code']} «{$op['name']}» ({$op['process']})"
                . ($op['was'] === null ? '' : ": " . implode(', ', $op['changes']) . " — #{$op['was']['id']}"
                    . (in_array('system_code', $op['changes'], true) ? " найден по имени «{$op['was']['name']}», получит код" : '')
                    . ', текущий выгружается в резервную копию'),
            'robots.set' => "~ роботы {$op['process']}/{$op['stage']}: " . count($op['robots']) . ' (было ' . $op['was'] . ')'
                . ($op['robots'] ? ' — ' . implode(', ', array_map(fn ($r) => '«' . ($r['Properties']['Title'] ?? $r['Type']) . '»'
                    . (isset($r['Delay']) ? " через {$r['Delay']['value']}{$r['Delay']['valueType']}" : '')
                    . (isset($r['Condition']) ? ' при условии' : ''), $op['robots'])) : '')
                . ($op['was'] ? ', текущие — в резервную копию' : ''),
            default => json_encode($op, JSON_UNESCAPED_UNICODE),
        };
    }
}
