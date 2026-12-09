<?php
/**
 * Спецификация портала: чтение (YAML или JSON), проверка и приведение к каноническому виду.
 *
 * Канонический вид — общий для спецификации и для живого состояния портала (remote/state.php
 * отдаёт то же самое), поэтому сравнение — это сравнение двух массивов одной формы. Формат —
 * в README.md. Ни одного ID портала: всё по символьным кодам.
 */

declare(strict_types=1);

final class Spec
{
    private const TOP_KEYS = ['version', 'currencies', 'groups', 'smart_processes', 'sections', 'crm_roles', 'modules', 'bizproc',
        'naming', 'requisites'];

    /** Метка вендора в видимых названиях запрещена всегда (коды D16_* — внутренние, не проверяются). */
    private const VENDOR_MARK = 'D16';

    /** @var string[] */
    private array $errors = [];

    /** @var array{with: list<string>, without: list<string>} пути стадий с типом и без — для правила «всё или ничего» */
    private array $stageKinds = ['with' => [], 'without' => []];

    public static function load(string $file): array
    {
        if (!is_file($file)) {
            throw new PortalException("нет файла спецификации: {$file}");
        }
        $text = (string) file_get_contents($file);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $data = self::parse($text, $ext === 'json' || str_starts_with(ltrim($text), '{') ? 'json' : 'yaml');
        // шаблоны БП с file: — спецификация tools/bpt рядом со спецификацией портала
        return Bizproc::inlineFiles($data, dirname($file));
    }

    public static function parse(string $text, string $format): array
    {
        if ($format === 'json') {
            try {
                $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new PortalException('не удалось разобрать JSON: ' . $e->getMessage());
            }
        } else {
            if (!function_exists('yaml_parse')) {
                throw new PortalException('нет расширения PHP yaml — сохраните спецификацию в JSON или включите расширение');
            }
            $error = null;
            set_error_handler(function (int $no, string $message) use (&$error): bool {
                $error = $message;
                return true;
            });
            try {
                $data = yaml_parse($text);
            } finally {
                restore_error_handler();
            }
            if ($data === false || $error !== null) {
                throw new PortalException('не удалось разобрать YAML' . ($error !== null ? ": {$error}" : ''));
            }
        }
        if ($data === null) {
            $data = [];
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new PortalException('спецификация — это объект с ключами ' . implode(', ', self::TOP_KEYS));
        }
        return $data;
    }

    /** Проверка и канонический вид; при ошибках — исключение со списком всех ошибок. */
    public static function normalize(array $raw): array
    {
        $self = new self();
        $result = $self->normalizeAll($raw);
        if ($self->errors) {
            throw new PortalException('спецификация с ошибками:', $self->errors);
        }
        return $result;
    }

    private function normalizeAll(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::TOP_KEYS, true)) {
                $this->error((string) $key, 'неизвестный раздел; допустимы: ' . implode(', ', self::TOP_KEYS));
            }
        }
        if (isset($raw['version']) && $raw['version'] !== 1) {
            $this->error('version', 'поддерживается только 1');
        }
        $out = [];
        if (array_key_exists('currencies', $raw)) {
            $out['currencies'] = $this->currencies($raw['currencies']);
        }
        $out['groups'] = [];
        // код группы — STRING_ID; у групп мастера установки он в смешанном регистре (EMPLOYEES_s1)
        foreach ($this->codeMap($raw['groups'] ?? [], 'groups', PortalModel::GROUP_REF_PATTERN) as $code => $group) {
            $out['groups'][$code] = $this->group($group, "groups.{$code}");
        }
        $out['smart_processes'] = [];
        foreach ($this->codeMap($raw['smart_processes'] ?? [], 'smart_processes') as $code => $type) {
            $out['smart_processes'][$code] = $this->type($type, "smart_processes.{$code}");
        }
        // Типы стадий — всё или ничего: спецификация, где цвета заданы типом, не пропустит новую стадию без типа
        if ($this->stageKinds['with'] && $this->stageKinds['without']) {
            foreach ($this->stageKinds['without'] as $p) {
                $this->error("{$p}.kind", 'в спецификации стадии размечены типом (kind) — нужен и здесь: '
                    . implode(', ', array_keys(PortalModel::STAGE_KINDS)));
            }
        }
        // null — места типов не задаются (как на портале); {} — все типы спецификации в CRM
        $this->checkParents($out['smart_processes']);
        $out['sections'] = array_key_exists('sections', $raw) ? $this->sections($raw['sections'], $out['smart_processes']) : null;
        $out['crm_roles'] = [];
        foreach ($this->codeMap($raw['crm_roles'] ?? [], 'crm_roles') as $code => $role) {
            $out['crm_roles'][$code] = $this->role($role, "crm_roles.{$code}", $out['smart_processes'], $out['sections']);
        }
        $out['modules'] = $this->modules($raw['modules'] ?? [], $out['smart_processes']);
        $out['bizproc'] = Bizproc::normalize($raw['bizproc'] ?? null, $out['smart_processes'],
            fn (string $path, string $message) => $this->error($path, $message));
        $this->checkNames($out, $raw['naming'] ?? null);
        $out['requisites'] = array_key_exists('requisites', $raw) ? $this->requisites($raw['requisites']) : null;
        return $out;
    }

    /** Страна реквизитов CRM (код ISO из двух букв): её штатные шаблоны — БИН, ИИН и т. п. */
    private function requisites(mixed $raw): ?array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            $this->error('requisites', 'ожидается объект {country: KZ, presets: {ШАБЛОН: [поля]}}');
            return null;
        }
        $this->unknownKeys($raw, ['country', 'presets'], 'requisites');
        $country = $raw['country'] ?? null;
        if (!is_string($country) || !preg_match('/^[A-Z]{2}$/', $country)) {
            $this->error('requisites.country', 'код страны — две заглавные латинские буквы (KZ, RU…)');
            return null;
        }
        $out = ['country' => $country];
        // presets — поля штатных шаблонов страны по порядку (форма реквизита покажет только их); ключ — хвост XML_ID
        // шаблона ядра: #CRM_REQUISITE_PRESET_DEF_KZ_LEGALENTITY# → LEGALENTITY
        $presets = $raw['presets'] ?? [];
        if (!is_array($presets) || ($presets && array_is_list($presets))) {
            $this->error('requisites.presets', 'ожидается объект {LEGALENTITY: [RQ_COMPANY_NAME, RQ_BIN], …}');
            $presets = [];
        }
        foreach ($presets as $key => $fields) {
            $p = "requisites.presets.{$key}";
            if (!is_string($key) || !preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                $this->error($p, 'ключ — хвост XML_ID шаблона ядра заглавными: LEGALENTITY, INDIVIDUAL, PERSON');
                continue;
            }
            if (!is_array($fields) || !$fields || !array_is_list($fields)
                || array_filter($fields, fn ($f) => !is_string($f) || !preg_match('/^RQ_[A-Z0-9_]+$/', $f))
                || count(array_unique($fields)) !== count($fields)) {
                $this->error($p, 'ожидается непустой список полей реквизита без повторов: [RQ_COMPANY_NAME, RQ_BIN]');
                continue;
            }
            $out['presets'][$key] = $fields;
        }
        return $out;
    }

    // --- видимые названия ----------------------------------------------------------------------

    /**
     * Видимые названия — без метки вендора «D16» и без названия компании клиента (naming.forbidden): их видят
     * сотрудники клиента. Коды не проверяются. naming.allow — точные строки-исключения (данные, а не вывеска:
     * юрлицо группы в списке «Исполнитель»). Ошибка, а не замечание: исправление — одна строка спецификации,
     * а выложенное название увидят все.
     */
    private function checkNames(array $out, mixed $naming): void
    {
        $forbidden = [self::VENDOR_MARK => 'метка вендора «' . self::VENDOR_MARK . '»'];
        $allow = [];
        if ($naming !== null) {
            if (!is_array($naming) || array_is_list($naming)) {
                $this->error('naming', 'ожидается объект {forbidden: [названия компании], allow: [исключения]}');
                $naming = [];
            }
            $this->unknownKeys($naming, ['forbidden', 'allow'], 'naming');
            foreach (['forbidden', 'allow'] as $key) {
                $list = $naming[$key] ?? [];
                if (!is_array($list) || !array_is_list($list) || array_filter($list, fn ($v) => !is_string($v) || trim($v) === '')) {
                    $this->error("naming.{$key}", 'ожидается список названий (строки)');
                    continue;
                }
                foreach ($list as $name) {
                    $key === 'forbidden' ? $forbidden[trim($name)] = 'компания «' . trim($name) . '»' : $allow[trim($name)] = true;
                }
            }
        }
        foreach (self::visibleNames($out) as $path => $text) {
            if (isset($allow[trim($text)])) {
                continue;
            }
            foreach ($forbidden as $word => $what) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu', $text)) {
                    $this->error($path, "«{$text}» — в видимом названии {$what}");
                    break;
                }
            }
        }
    }

    /** @return array<string, string> путь в спецификации → видимое название */
    private static function visibleNames(array $out): array
    {
        $names = [];
        $put = function (string $path, mixed $text) use (&$names): void {
            if (is_string($text) && $text !== '') {
                $names[$path] = $text;
            }
        };
        foreach ($out['groups'] as $code => $group) {
            $put("groups.{$code}.name", $group['name']);
            $put("groups.{$code}.description", $group['description']);
        }
        foreach ($out['smart_processes'] as $code => $type) {
            $path = "smart_processes.{$code}";
            $put("{$path}.title", $type['title']);
            foreach ($type['stages'] ?? [] as $i => $stage) {
                $put("{$path}.stages[{$i}].name", $stage['name']);
            }
            foreach ($type['fields'] as $field => $def) {
                $put("{$path}.fields.{$field}.label", $def['label']);
                foreach ($def['items'] ?? [] as $i => $item) {
                    $put("{$path}.fields.{$field}.items[{$i}].value", $item['value']);
                }
            }
            foreach ($type['card'] ?? [] as $i => $block) {
                $put("{$path}.card[{$i}].title", $block['title']);
            }
        }
        foreach ($out['sections'] ?? [] as $code => $section) {
            $put("sections.{$code}.title", $section['title']);
        }
        foreach ($out['crm_roles'] as $code => $role) {
            $put("crm_roles.{$code}.name", $role['name']);
        }
        foreach ($out['bizproc']['templates'] ?? [] as $code => $tpl) {
            $put("bizproc.templates.{$code}.name", $tpl['name']);
            $put("bizproc.templates.{$code}.description", $tpl['description']);
            self::stepTitles($tpl['spec']['steps'] ?? [], "bizproc.templates.{$code}.steps", $put);
        }
        foreach ($out['bizproc']['robots'] ?? [] as $process => $stages) {
            foreach ($stages as $stage => $robots) {
                foreach ($robots as $i => $robot) {
                    $put("bizproc.robots.{$process}.{$stage}[{$i}].title", is_array($robot) ? (reset($robot)['title'] ?? null) : null);
                }
            }
        }
        return $names;
    }

    /** Заголовки шагов шаблона (title), вглубь веток и циклов. */
    private static function stepTitles(mixed $node, string $path, callable $put): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if ($key === 'title') {
                $put($path . '.title', $value);
            } elseif (is_array($value)) {
                self::stepTitles($value, "{$path}.{$key}", $put);
            }
        }
    }

    // --- разделы -------------------------------------------------------------------------------

    private function currencies(mixed $raw): array
    {
        if (!is_array($raw)) {
            $this->error('currencies', 'ожидается объект {base, list}');
            return ['base' => null, 'list' => []];
        }
        $this->unknownKeys($raw, ['base', 'list'], 'currencies');
        $list = [];
        foreach ((array) ($raw['list'] ?? []) as $i => $code) {
            if (!is_string($code) || !preg_match('/^[A-Z]{3}$/', $code)) {
                $this->error("currencies.list[{$i}]", 'код валюты — три заглавные латинские буквы (ISO 4217)');
                continue;
            }
            if (in_array($code, $list, true)) {
                $this->error("currencies.list[{$i}]", "валюта {$code} повторяется");
                continue;
            }
            $list[] = $code;
        }
        $base = $raw['base'] ?? null;
        if ($base !== null && (!is_string($base) || !in_array($base, $list, true))) {
            $this->error('currencies.base', 'базовая валюта должна быть в списке list');
            $base = null;
        }
        sort($list);
        return ['base' => $base, 'list' => $list];
    }

    private function group(mixed $raw, string $path): array
    {
        if (!is_array($raw)) {
            $this->error($path, 'ожидается объект {name, description}');
            return ['name' => '', 'description' => ''];
        }
        $this->unknownKeys($raw, ['name', 'description'], $path);
        return ['name' => $this->text($raw['name'] ?? null, "{$path}.name"),
            'description' => is_string($raw['description'] ?? null) ? trim($raw['description']) : ''];
    }

    private function type(mixed $raw, string $path): array
    {
        if (!is_array($raw)) {
            $this->error($path, 'ожидается объект {title, features, stages, fields, card}');
            return ['title' => '', 'features' => [], 'stages' => null, 'fields' => [], 'card' => null, 'required_system' => null,
                'remove_fields' => [], 'parents' => null, 'kanban' => null, 'client_layout' => null];
        }
        $this->unknownKeys($raw, ['title', 'features', 'stages', 'fields', 'card', 'required_system', 'parents', 'kanban',
            'client_layout'], $path);
        $features = [];
        foreach ((array) ($raw['features'] ?? []) as $key => $value) {
            if (!isset(PortalModel::FEATURES[$key])) {
                $this->error("{$path}.features.{$key}", 'неизвестная возможность; допустимы: '
                    . implode(', ', array_keys(PortalModel::FEATURES)));
            } elseif (!is_bool($value)) {
                $this->error("{$path}.features.{$key}", 'ожидается true или false');
            } else {
                $features[$key] = $value;
            }
        }
        ksort($features);
        if (($features['categories'] ?? false) === true) {
            $this->error("{$path}.features.categories", 'воронки пока не поддерживаются — только воронка по умолчанию');
        }
        $stages = null;
        if (array_key_exists('stages', $raw)) {
            if (($features['stages'] ?? true) === false) {
                $this->error("{$path}.stages", 'стадии заданы, а features.stages = false');
            }
            $stages = $this->stages($raw['stages'], "{$path}.stages");
            // Список стадий без включённых стадий бессмыслен: портал создаёт тип с IS_STAGES_ENABLED = N
            $features['stages'] = true;
            ksort($features);
        }
        $fields = [];
        $remove = [];
        foreach ($this->codeMap($raw['fields'] ?? [], "{$path}.fields", PortalModel::FIELD_CODE_PATTERN) as $code => $field) {
            if ($field === PortalModel::FIELD_DELETE) {
                $remove[] = $code;   // «КОД: delete» — удалить поле с портала, если оно пустое
                continue;
            }
            $fields[$code] = $this->field($field, "{$path}.fields.{$code}");
            if (isset($fields[$code]['required_from'])) {
                $stage = array_values(array_filter($stages ?? [], fn ($s) => $s['code'] === $fields[$code]['required_from']))[0] ?? null;
                if ($stage === null) {
                    $this->error("{$path}.fields.{$code}.required_from", 'такой стадии нет в stages процесса');
                } elseif ($stage['semantics'] === 'fail') {
                    $this->error("{$path}.fields.{$code}.required_from", 'стадия провала: обязательность — с рабочей стадии до успеха');
                }
            }
        }
        $card = array_key_exists('card', $raw) ? $this->card($raw['card'], "{$path}.card") : null;
        $required = array_key_exists('required_system', $raw)
            ? $this->requiredSystem($raw['required_system'], "{$path}.required_system") : null;
        $parents = array_key_exists('parents', $raw) ? $this->parents($raw['parents'], "{$path}.parents") : null;
        $kanban = array_key_exists('kanban', $raw) ? $this->kanban($raw['kanban'], "{$path}.kanban") : null;
        $clientLayout = null;
        if (array_key_exists('client_layout', $raw)) {
            if (!in_array($raw['client_layout'], PortalModel::CLIENT_LAYOUTS, true)) {
                $this->error("{$path}.client_layout", 'ожидается ' . implode(', ', PortalModel::CLIENT_LAYOUTS));
            } elseif (($features['client'] ?? false) !== true) {
                $this->error("{$path}.client_layout", 'поле «Клиент» выключено (features.client)');
            } else {
                $clientLayout = $raw['client_layout'];
            }
        }
        return ['title' => $this->text($raw['title'] ?? null, "{$path}.title"), 'features' => $features,
            'stages' => $stages, 'fields' => $fields, 'card' => $card, 'required_system' => $required,
            'remove_fields' => $remove, 'parents' => $parents, 'kanban' => $kanban, 'client_layout' => $clientLayout];
    }

    /** Поля карточки канбана по порядку (общая настройка «для всех»): свой код, PARENT_ID_<КОД> или штатное имя. */
    private function kanban(mixed $raw, string $path): array
    {
        if (!is_array($raw) || !array_is_list($raw) || !$raw) {
            $this->error($path, 'ожидается непустой список полей: [TITLE, OPPORTUNITY, …]');
            return [];
        }
        $out = [];
        foreach ($raw as $i => $field) {
            if (!is_string($field) || !preg_match('/^[A-Z0-9][A-Z0-9_]*$/', $field)) {
                $this->error("{$path}[{$i}]", 'код поля: свой (из fields), PARENT_ID_<КОД> или штатный — TITLE, OPPORTUNITY…');
            } elseif (in_array($field, $out, true)) {
                $this->error($path, "поле {$field} повторяется");
            } else {
                $out[] = $field;
            }
        }
        return $out;
    }

    /**
     * Связи с родителями (настройки типа → «Связи → Привязка к элементам CRM»): код родителя → {children_tab}.
     * children_tab — список элементов этого типа вкладкой в карточке родителя. Поле связи — PARENT_ID_<КОД>.
     */
    private function parents(mixed $raw, string $path): array
    {
        $out = [];
        foreach ($this->codeMap($raw, $path) as $code => $relation) {
            $relation ??= [];
            if (!is_array($relation) || ($relation && array_is_list($relation))) {
                $this->error("{$path}.{$code}", 'ожидается объект {children_tab}');
                continue;
            }
            $this->unknownKeys($relation, ['children_tab'], "{$path}.{$code}");
            $tab = $relation['children_tab'] ?? false;
            if (!is_bool($tab)) {
                $this->error("{$path}.{$code}.children_tab", 'ожидается true или false');
                $tab = false;
            }
            $out[$code] = ['children_tab' => $tab];
        }
        ksort($out);
        return $out;
    }

    /** Родители — типы спецификации; PARENT_ID_<КОД> в карточке и required_system — только объявленного родителя. */
    private function checkParents(array $types): void
    {
        foreach ($types as $code => $type) {
            $path = "smart_processes.{$code}";
            foreach (array_keys($type['parents'] ?? []) as $parent) {
                if (!isset($types[$parent]) || $parent === $code) {
                    $this->error("{$path}.parents.{$parent}", 'нет такого смарт-процесса в спецификации');
                }
            }
            $names = array_merge($type['required_system'] ?? [], $type['kanban'] ?? [],
                ...array_map(fn ($b) => $b['fields'], $type['card'] ?? []));
            foreach (array_unique($names) as $name) {
                if ($problem = self::parentFieldProblem($name, $code, $types)) {
                    $this->error($path, "{$name} — {$problem}");
                }
            }
        }
    }

    /** PARENT_ID_<КОД> у типа: null — не поле связи или связь объявлена; иначе — что не так. */
    private static function parentFieldProblem(string $name, string $code, array $types): ?string
    {
        if (!str_starts_with($name, PortalModel::PARENT_FIELD_PREFIX)) {
            return null;
        }
        $parent = substr($name, strlen(PortalModel::PARENT_FIELD_PREFIX));
        return isset($types[$code]['parents'][$parent]) ? null : "{$parent} не родитель {$code} (parents)";
    }

    /** Системные поля, обязательные на всех стадиях (имя поля карточки: OPPORTUNITY_WITH_CURRENCY, не OPPORTUNITY). */
    private function requiredSystem(mixed $raw, string $path): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            $this->error($path, 'ожидается список системных полей, например [OPPORTUNITY_WITH_CURRENCY]');
            return [];
        }
        $out = [];
        foreach ($raw as $i => $name) {
            if (!is_string($name) || !preg_match(PortalModel::CODE_PATTERN, $name) || str_starts_with($name, 'UF_')) {
                $this->error("{$path}[{$i}]", 'системное поле карточки; обязательность своих полей — required: true у поля');
            } elseif ($name === 'OPPORTUNITY' || $name === 'CURRENCY_ID') {
                $this->error("{$path}[{$i}]", 'сумма и валюта — одно поле карточки OPPORTUNITY_WITH_CURRENCY:'
                    . ' под именем OPPORTUNITY ядро обязательность не проверяет');
            } else {
                $out[] = $name;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    private function stages(mixed $raw, string $path): array
    {
        if (!is_array($raw) || !array_is_list($raw) || !$raw) {
            $this->error($path, 'ожидается непустой список стадий [{code, name, semantics}]');
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $i => $stage) {
            $p = "{$path}[{$i}]";
            if (!is_array($stage)) {
                $this->error($p, 'ожидается объект {code, name, semantics, color}');
                continue;
            }
            $this->unknownKeys($stage, ['code', 'name', 'semantics', 'color', 'kind'], $p);
            $code = $stage['code'] ?? null;
            if (!is_string($code) || !preg_match(PortalModel::CODE_PATTERN, $code)) {
                $this->error("{$p}.code", 'код стадии — латиница в верхнем регистре, цифры и _ (в кавычках, если это ON, NO, Y…)');
                continue;
            }
            if (isset($seen[$code])) {
                $this->error("{$p}.code", "стадия {$code} повторяется");
                continue;
            }
            $seen[$code] = true;
            $kind = $stage['kind'] ?? null;
            if ($kind !== null && !isset(PortalModel::STAGE_KINDS[$kind])) {
                $this->error("{$p}.kind", 'допустимо: ' . implode(', ', array_keys(PortalModel::STAGE_KINDS)));
                $kind = null;
            }
            // тип success/fail задаёт семантику сам; явная семантика должна с ним совпадать
            $kindSemantics = match ($kind) {'success' => 'success', 'fail' => 'fail', null => null, default => 'process'};
            $semantics = $stage['semantics'] ?? $kindSemantics ?? 'process';
            if (!in_array($semantics, PortalModel::SEMANTICS, true)) {
                $this->error("{$p}.semantics", 'допустимо: ' . implode(', ', PortalModel::SEMANTICS));
                $semantics = 'process';
            } elseif ($kindSemantics !== null && $semantics !== $kindSemantics) {
                $this->error("{$p}.kind", "тип {$kind} — у стадии с семантикой {$kindSemantics}, а здесь {$semantics}");
            }
            $item = ['code' => $code, 'name' => $this->text($stage['name'] ?? null, "{$p}.name"), 'semantics' => $semantics];
            if (array_key_exists('kind', $stage)) {
                $this->stageKinds['with'][] = $p;
                if (isset($stage['color'])) {
                    $this->error("{$p}.color", 'цвет задаёт тип стадии (kind) — color не пишется');
                }
                if ($kind !== null) {
                    $item['color'] = PortalModel::STAGE_KINDS[$kind];
                }
            } else {
                $this->stageKinds['without'][] = $p;
            }
            if (isset($stage['color']) && !array_key_exists('kind', $stage)) {
                if (!is_string($stage['color']) || !preg_match('/^#[0-9A-Fa-f]{6}$/', $stage['color'])) {
                    $this->error("{$p}.color", 'цвет — в виде #RRGGBB');
                } else {
                    $item['color'] = strtoupper($stage['color']);
                }
            }
            $out[] = $item;
        }
        $this->checkStageOrder($out, $path);
        return $out;
    }

    /** Порядок, который требует CRM: рабочие стадии → одна успешная → провальные. */
    private function checkStageOrder(array $stages, string $path): void
    {
        if (!$stages) {
            return;
        }
        $fixed = ['NEW' => 'process', 'SUCCESS' => 'success', 'FAIL' => 'fail'];
        $codes = array_column($stages, 'semantics', 'code');
        foreach ($fixed as $code => $semantics) {
            if (!isset($codes[$code])) {
                $this->error($path, "нет системной стадии {$code} — она есть всегда, её можно только переименовать");
            } elseif ($codes[$code] !== $semantics) {
                $this->error($path, "у системной стадии {$code} семантика всегда {$semantics}");
            }
        }
        if ($stages[0]['code'] !== 'NEW') {
            $this->error($path, 'первая стадия — NEW: с неё начинается каждый элемент');
        }
        $success = array_keys(array_filter($codes, fn ($s) => $s === 'success'));
        if (count($success) > 1) {
            $this->error($path, 'успешная стадия одна — SUCCESS; лишние: ' . implode(', ', array_diff($success, ['SUCCESS'])));
        }
        $rank = ['process' => 0, 'success' => 1, 'fail' => 2];
        $prev = 0;
        foreach ($stages as $stage) {
            if ($rank[$stage['semantics']] < $prev) {
                $this->error($path, "порядок: рабочие стадии, затем SUCCESS, затем провальные — {$stage['code']} не на месте");
                break;
            }
            $prev = $rank[$stage['semantics']];
        }
    }

    private function field(mixed $raw, string $path): array
    {
        if (!is_array($raw)) {
            $this->error($path, 'ожидается объект {label, type, required, multiple, link, items, settings} или delete');
            return ['label' => '', 'type' => 'string', 'required' => false, 'multiple' => false];
        }
        $this->unknownKeys($raw, ['label', 'type', 'required', 'multiple', 'link', 'items', 'settings', 'required_from', 'visible_to'], $path);
        $type = $raw['type'] ?? null;
        if (!in_array($type, PortalModel::FIELD_TYPES, true)) {
            $this->error("{$path}.type", 'допустимые типы: ' . implode(', ', PortalModel::FIELD_TYPES));
            $type = 'string';
        }
        $out = ['label' => $this->text($raw['label'] ?? null, "{$path}.label"), 'type' => $type,
            'required' => $this->flag($raw['required'] ?? false, "{$path}.required"),
            'multiple' => $this->flag($raw['multiple'] ?? false, "{$path}.multiple")];
        if ($type === 'crm') {
            $link = $raw['link'] ?? null;
            if (!is_array($link) || !$link || !array_is_list($link)) {
                $this->error("{$path}.link", 'для поля crm — список: коды смарт-процессов или CONTACT, COMPANY, DEAL, LEAD');
                $link = [];
            }
            foreach ($link as $i => $target) {
                if (!is_string($target) || !preg_match(PortalModel::CODE_PATTERN, $target)) {
                    $this->error("{$path}.link[{$i}]", 'ожидается код');
                }
            }
            $link = array_values(array_unique(array_filter($link, 'is_string')));
            sort($link);
            $out['link'] = $link;
        } elseif (array_key_exists('link', $raw)) {
            $this->error("{$path}.link", 'link — только у поля типа crm');
        }
        if ($type === 'enumeration') {
            $out['items'] = $this->enumItems($raw['items'] ?? null, "{$path}.items");
        } elseif (array_key_exists('items', $raw)) {
            $this->error("{$path}.items", 'items — только у поля типа enumeration');
        }
        if (array_key_exists('required_from', $raw)) {
            // обязательно со стадии и дальше по воронке (стадию проверяет type(): стадии процесса известны там)
            if (!is_string($raw['required_from']) || !preg_match(PortalModel::CODE_PATTERN, $raw['required_from'])) {
                $this->error("{$path}.required_from", 'ожидается код стадии процесса');
            } elseif ($out['required']) {
                $this->error("{$path}.required_from", 'вместе с required: true не задаётся — поле и так обязательно везде');
            } else {
                $out['required_from'] = $raw['required_from'];
            }
        }
        if (array_key_exists('visible_to', $raw)) {
            // видимость поля (VisibilityManager): видят только эти группы и администраторы
            $groups = $raw['visible_to'];
            if (!is_array($groups) || !array_is_list($groups)) {
                $this->error("{$path}.visible_to", 'ожидается список групп: [group:D16_FIN_DIRECTOR, …]');
                $groups = [];
            }
            foreach ($groups as $i => $member) {
                if (!is_string($member) || !str_starts_with($member, 'group:')
                    || !preg_match(PortalModel::GROUP_REF_PATTERN, substr($member, strlen('group:')))) {
                    $this->error("{$path}.visible_to[{$i}]", 'ожидается группа по символьному коду: group:<STRING_ID>');
                }
            }
            $groups = array_values(array_unique(array_filter($groups, 'is_string')));
            sort($groups);
            $out['visible_to'] = $groups;
        }
        if (array_key_exists('settings', $raw)) {
            if (!is_array($raw['settings']) || ($raw['settings'] && array_is_list($raw['settings']))) {
                $this->error("{$path}.settings", 'ожидается объект: ключи SETTINGS поля');
            } else {
                $settings = $raw['settings'];
                ksort($settings);
                $out['settings'] = $settings;
            }
        }
        return $out;
    }

    /** Значения списка по порядку: код (XML_ID) — опора для импорта и сравнения, value — подпись. */
    private function enumItems(mixed $raw, string $path): array
    {
        if (!is_array($raw) || !$raw || !array_is_list($raw)) {
            $this->error($path, 'для списка — непустой items: [{code: EXPENSE, value: Расход}, …]');
            return [];
        }
        $out = [];
        foreach ($raw as $i => $item) {
            if (!is_array($item)) {
                $this->error("{$path}[{$i}]", 'ожидается {code, value}');
                continue;
            }
            $this->unknownKeys($item, ['code', 'value'], "{$path}[{$i}]");
            $code = $item['code'] ?? null;
            if (!is_string($code) || !preg_match(PortalModel::CODE_PATTERN, $code)) {
                $this->error("{$path}[{$i}].code", 'код — латиница в верхнем регистре, цифры и _');
                continue;
            }
            if (in_array($code, array_column($out, 'code'), true)) {
                $this->error("{$path}[{$i}].code", "код {$code} повторяется");
                continue;
            }
            $out[] = ['code' => $code, 'value' => $this->text($item['value'] ?? null, "{$path}[{$i}].value")];
        }
        return $out;
    }

    private function card(mixed $raw, string $path): array
    {
        if (!is_array($raw) || !array_is_list($raw) || !$raw) {
            $this->error($path, 'ожидается непустой список блоков [{block, title, fields}]');
            return [];
        }
        $out = [];
        $seenBlocks = $seenFields = [];
        foreach ($raw as $i => $block) {
            $p = "{$path}[{$i}]";
            if (!is_array($block)) {
                $this->error($p, 'ожидается объект {block, title, fields}');
                continue;
            }
            $this->unknownKeys($block, ['block', 'title', 'fields', 'hidden_when_empty', 'titles'], $p);
            $name = $block['block'] ?? null;
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                $this->error("{$p}.block", 'имя блока — латиница в нижнем регистре: main, initiator…');
                continue;
            }
            if (isset($seenBlocks[$name])) {
                $this->error("{$p}.block", "блок {$name} повторяется");
            }
            $seenBlocks[$name] = true;
            $fields = [];
            foreach ((array) ($block['fields'] ?? []) as $j => $field) {
                if (!is_string($field) || !preg_match('/^[A-Z0-9][A-Z0-9_]*$/', $field)) {
                    $this->error("{$p}.fields[{$j}]", 'код поля: свой (из fields) или штатный — TITLE, ASSIGNED_BY_ID…');
                    continue;
                }
                if (isset($seenFields[$field])) {
                    $this->error("{$p}.fields[{$j}]", "поле {$field} уже есть в блоке {$seenFields[$field]}");
                    continue;
                }
                $seenFields[$field] = $name;
                $fields[] = $field;
            }
            // Поле карточки по умолчанию «показывать всегда»; hidden_when_empty — скрывать пустое в просмотре
            $hidden = [];
            foreach ((array) ($block['hidden_when_empty'] ?? []) as $j => $field) {
                if (!is_string($field) || !in_array($field, $fields, true)) {
                    $this->error("{$p}.hidden_when_empty[{$j}]", 'ожидается поле из fields этого блока');
                    continue;
                }
                $hidden[$field] = true;
            }
            // titles — своё название поля в этой карточке (штатное «Клиент» → «Контрагент»); в списке, канбане и
            // фильтре остаётся название поля
            $titles = [];
            $rawTitles = $block['titles'] ?? [];
            if (!is_array($rawTitles) || ($rawTitles && array_is_list($rawTitles))) {
                $this->error("{$p}.titles", 'ожидается объект {ПОЛЕ: название}');
                $rawTitles = [];
            }
            foreach ($rawTitles as $field => $title) {
                if (!in_array($field, $fields, true)) {
                    $this->error("{$p}.titles.{$field}", 'ожидается поле из fields этого блока');
                    continue;
                }
                $titles[$field] = $this->text($title, "{$p}.titles.{$field}");
            }
            $out[] = ['block' => $name, 'title' => $this->text($block['title'] ?? null, "{$p}.title"), 'fields' => $fields,
                'hidden_when_empty' => array_values(array_filter($fields, fn ($f) => isset($hidden[$f]))),
                'titles' => array_filter(array_replace(array_fill_keys($fields, ''), $titles), fn ($t) => $t !== '')];
        }
        return $out;
    }

    /** Цифровые рабочие места: код раздела (адрес /page/<код>/) → {title, types}; тип — не больше чем в одном. */
    private function sections(mixed $raw, array $types): array
    {
        $out = [];
        $seen = [];
        foreach ($this->codeMap($raw, 'sections', PortalModel::SECTION_CODE_PATTERN) as $code => $section) {
            $path = "sections.{$code}";
            if (!is_array($section) || array_is_list($section)) {
                $this->error($path, 'ожидается объект {title, types}');
                continue;
            }
            $this->unknownKeys($section, ['title', 'types'], $path);
            $list = [];
            foreach ((array) ($section['types'] ?? []) as $i => $type) {
                if (!is_string($type) || !isset($types[$type])) {
                    $this->error("{$path}.types[{$i}]", 'нет такого смарт-процесса в спецификации: '
                        . json_encode($type, JSON_UNESCAPED_UNICODE));
                    continue;
                }
                if (isset($seen[$type])) {
                    $this->error("{$path}.types[{$i}]", "{$type} уже в рабочем месте {$seen[$type]} — тип живёт в одном месте");
                    continue;
                }
                $seen[$type] = $code;
                $list[] = $type;
            }
            // порядок types — порядок вкладок места (SORT страниц): первая открывается по умолчанию
            $out[$code] = ['title' => $this->text($section['title'] ?? null, "{$path}.title"), 'types' => $list];
        }
        return $out;
    }

    private function role(mixed $raw, string $path, array $types, ?array $sections = null): array
    {
        if (!is_array($raw)) {
            $this->error($path, 'ожидается объект {name, members, permissions}');
            return ['name' => '', 'members' => [], 'permissions' => []];
        }
        $this->unknownKeys($raw, ['name', 'members', 'section_members', 'permissions'], $path);
        $members = $this->members($raw['members'] ?? [], "{$path}.members");
        // свой состав роли в рабочем месте (по умолчанию — members): место → группы
        $sectionMembers = [];
        foreach ($this->codeMap($raw['section_members'] ?? [], "{$path}.section_members", PortalModel::SECTION_CODE_PATTERN)
            as $section => $list) {
            if (!isset($sections[$section])) {
                $this->error("{$path}.section_members.{$section}", 'рабочего места нет в разделе sections');
                continue;
            }
            $sectionMembers[$section] = $this->members($list, "{$path}.section_members.{$section}");
        }
        ksort($sectionMembers);
        $permissions = [];
        foreach ($this->codeMap($raw['permissions'] ?? [], "{$path}.permissions") as $entity => $perms) {
            $stages = isset($types[$entity]) ? array_column((array) $types[$entity]['stages'], 'code') : null;
            if (!is_array($perms) || array_is_list($perms)) {
                $this->error("{$path}.permissions.{$entity}", 'ожидается объект {READ: all, WRITE: {default, stages}…}');
                continue;
            }
            foreach ($perms as $perm => $value) {
                $p = "{$path}.permissions.{$entity}.{$perm}";
                if ($perm !== PortalModel::TRANSITION && !in_array($perm, PortalModel::ATTR_PERMS, true)) {
                    $this->error($p, 'право: ' . implode(', ', PortalModel::ATTR_PERMS) . ', ' . PortalModel::TRANSITION);
                    continue;
                }
                $permissions[$entity][$perm] = $this->permission($perm, $value, $p, $stages);
            }
        }
        return ['name' => $this->text($raw['name'] ?? null, "{$path}.name"), 'members' => $members]
            + ($sectionMembers ? ['section_members' => $sectionMembers] : [])
            + ['permissions' => self::canonicalPermissions($permissions)];
    }

    /** Участники роли — группы по символьному коду, по алфавиту без повторов. */
    private function members(mixed $raw, string $path): array
    {
        $members = [];
        foreach ((array) $raw as $i => $member) {
            if (!is_string($member) || !str_starts_with($member, 'group:')
                || !preg_match(PortalModel::GROUP_REF_PATTERN, substr($member, strlen('group:')))) {
                $this->error("{$path}[{$i}]", 'участник — группа по символьному коду, например group:D16_TREASURER или group:EMPLOYEES_s1; здесь '
                    . json_encode($member, JSON_UNESCAPED_UNICODE));
                continue;
            }
            $members[] = $member;
        }
        $members = array_values(array_unique($members));
        sort($members);
        return $members;
    }

    /** Значение права: «all» или {default: all, stages: {PAID: none}}; у TRANSITION — any/blocked/inherit или список стадий. */
    private function permission(string $perm, mixed $value, string $path, ?array $stages): array
    {
        $isMap = is_array($value) && !array_is_list($value);
        if ($isMap) {
            $this->unknownKeys($value, ['default', 'stages'], $path);
        }
        $default = $isMap ? ($value['default'] ?? null) : $value;
        $out = ['default' => $default === null ? null : $this->permValue($perm, $default, "{$path}.default", $stages),
            'stages' => []];
        foreach (($isMap ? (array) ($value['stages'] ?? []) : []) as $stage => $stageValue) {
            if (!is_string($stage) || !preg_match(PortalModel::CODE_PATTERN, $stage)) {
                $this->error("{$path}.stages", "код стадии «{$stage}» — в кавычки, если YAML прочитал его как true/false");
                continue;
            }
            if ($stages !== null && !in_array($stage, $stages, true)) {
                $this->error("{$path}.stages.{$stage}", 'такой стадии нет в спецификации смарт-процесса');
                continue;
            }
            $out['stages'][$stage] = $this->permValue($perm, $stageValue, "{$path}.stages.{$stage}", $stages);
        }
        return $out;
    }

    private function permValue(string $perm, mixed $value, string $path, ?array $stages): string|array
    {
        if ($perm !== PortalModel::TRANSITION) {
            $levels = PortalModel::PERM_LEVELS[$perm] ?? PortalModel::LEVELS;
            if (!in_array($value, $levels, true)) {
                $this->error($path, 'уровень: ' . implode(', ', $levels));
                return 'none';
            }
            return $value;
        }
        if (is_string($value) && isset(PortalModel::TRANSITION_WORDS[$value])) {
            return $value;
        }
        if (is_array($value) && array_is_list($value) && $value) {
            foreach ($value as $target) {
                if (!is_string($target) || ($stages !== null && !in_array($target, $stages, true))) {
                    $this->error($path, 'переход разрешён в стадию, которой нет в спецификации: ' . json_encode($target, JSON_UNESCAPED_UNICODE));
                }
            }
            $list = array_values(array_unique(array_filter($value, 'is_string')));
            sort($list);
            return $list;
        }
        $this->error($path, 'переход: any, blocked, inherit или список стадий [PAID]');
        return 'blocked';
    }

    /**
     * Канонический вид прав — один для спецификации и для портала: уровень «none» по умолчанию
     * равен отсутствию строки; переопределение на стадии, равное умолчанию, и «inherit» — лишние.
     */
    public static function canonicalPermissions(array $permissions): array
    {
        $out = [];
        foreach ($permissions as $entity => $perms) {
            foreach ($perms as $perm => $value) {
                $default = $value['default'] ?? null;
                // Умолчание ядра не хранится: у уровней — none, у TRANSITION — blocked (Transition::getDefaultSettings;
                // без строки переходов нет — StagePermissions), и ядро само выкидывает строку «-» = BLOCKED
                if ($default === ($perm === PortalModel::TRANSITION ? 'blocked' : 'none')) {
                    $default = null;
                }
                $effective = $default ?? ($perm === PortalModel::TRANSITION ? 'blocked' : 'none');
                $stages = [];
                foreach ($value['stages'] ?? [] as $stage => $stageValue) {
                    if ($stageValue !== $effective && $stageValue !== 'inherit') {
                        $stages[$stage] = $stageValue;
                    }
                }
                ksort($stages);
                if ($default === null && !$stages) {
                    continue;
                }
                $out[$entity][$perm] = ['default' => $default, 'stages' => $stages];
            }
            if (isset($out[$entity])) {
                ksort($out[$entity]);
            }
        }
        ksort($out);
        return $out;
    }

    private function modules(mixed $raw, array $types): array
    {
        if (!is_array($raw) || ($raw && array_is_list($raw))) {
            $this->error('modules', 'ожидается объект {d16.модуль: {опция: значение}}');
            return [];
        }
        $out = [];
        foreach ($raw as $module => $options) {
            if (!is_string($module) || !preg_match('/^d16\.[a-z0-9_.]+$/', $module)) {
                $this->error("modules.{$module}", 'CLI настраивает только модули d16.*');
                continue;
            }
            if (!is_array($options) || ($options && array_is_list($options))) {
                $this->error("modules.{$module}", 'ожидается объект {опция: значение}');
                continue;
            }
            $out[$module] = [];
            foreach ($options as $name => $value) {
                if (!is_string($name) || $name === '') {
                    $this->error("modules.{$module}", 'имя опции — строка');
                    continue;
                }
                $out[$module][$name] = self::optionValue($value);
                foreach (self::optionPlaceholders($out[$module][$name]) as [$kind, $ref]) {
                    if ($problem = self::placeholderProblem($kind, $ref, $types)) {
                        $this->error("modules.{$module}.{$name}", "{{{$kind}:{$ref}}} — {$problem}");
                    }
                }
            }
            ksort($out[$module]);
        }
        ksort($out);
        return $out;
    }

    /** Опции модуля хранятся строками: true → Y, список и объект → JSON. */
    public static function optionValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'Y' : 'N',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $value === null => '',
            default => (string) $value,
        };
    }

    /**
     * Плейсхолдеры в опции модуля — коды спецификации вместо ID портала: {{smart:КОД}} → ID типа (entityTypeId),
     * {{field:КОД/ПОЛЕ}} → UF_CRM_<ID>_ПОЛЕ, {{stage:КОД/СТАДИЯ}} → STATUS_ID стадии воронки по умолчанию
     * (DT<ID>_<воронка>:СТАДИЯ). Разрешает Diff по живому порталу (self::resolveOption).
     *
     * @return list<array{0: string, 1: string}> вид и ссылка
     */
    public static function optionPlaceholders(string $value): array
    {
        preg_match_all('/\{\{([a-z]+):([^{}]*)\}\}/', $value, $m, PREG_SET_ORDER);
        return array_map(fn ($match) => [$match[1], $match[2]], $m);
    }

    private static function placeholderProblem(string $kind, string $ref, array $types): ?string
    {
        if ($kind === 'smart') {
            return isset($types[$ref]) ? null : 'нет такого смарт-процесса в спецификации';
        }
        if ($kind !== 'field' && $kind !== 'stage') {
            return 'в опциях модулей есть только {{smart:КОД}}, {{field:КОД/ПОЛЕ}} и {{stage:КОД/СТАДИЯ}}';
        }
        [$type, $code] = array_pad(explode('/', $ref, 2), 2, null);
        if ($code === null) {
            return $kind === 'field' ? 'поле — с кодом смарт-процесса: {{field:КОД/ПОЛЕ}}'
                : 'стадия — с кодом смарт-процесса: {{stage:КОД/СТАДИЯ}}';
        }
        if (!isset($types[$type])) {
            return 'нет такого смарт-процесса в спецификации';
        }
        if ($kind === 'field' && str_starts_with($code, PortalModel::PARENT_FIELD_PREFIX)) {
            return self::parentFieldProblem($code, $type, $types);
        }
        if ($kind === 'stage') {
            return in_array($code, array_column((array) $types[$type]['stages'], 'code'), true) ? null
                : "у {$type} нет стадии {$code} в спецификации";
        }
        return isset($types[$type]['fields'][$code]) ? null : "у {$type} нет поля {$code} в спецификации";
    }

    /**
     * Опция модуля с плейсхолдерами → значение для этого портала. "{{smart:КОД}}" целиком в JSON-строке
     * становится числом (модули ждут entityTypeId целым), внутри строки — цифрами.
     *
     * @throws PortalException типа, поля или стадии ещё нет на портале (создаст apply)
     */
    public static function resolveOption(string $value, array $live): string
    {
        return (string) preg_replace_callback('/("?)\{\{(smart|field|stage):([^{}]*)\}\}("?)/', function (array $m) use ($live): string {
            [, $open, $kind, $ref, $close] = $m;
            [$code, $field] = array_pad(explode('/', $ref, 2), 2, null);
            $ids = $live['smart_processes'][$code]['ids'] ?? null;
            if ($ids === null) {
                throw new PortalException("смарт-процесса {$code} ещё нет на портале");
            }
            if ($kind === 'smart') {
                $id = (string) $ids['entity_type_id'];
                return $open === '"' && $close === '"' ? $id : $open . $id . $close;
            }
            if ($kind === 'stage') {
                if (!in_array($field, array_column($live['smart_processes'][$code]['stages'] ?? [], 'code'), true)) {
                    throw new PortalException("стадии {$code}/{$field} ещё нет на портале");
                }
                return $open . $ids['stage_prefix'] . $field . $close;
            }
            if (str_starts_with((string) $field, PortalModel::PARENT_FIELD_PREFIX)) {
                $parent = substr((string) $field, strlen(PortalModel::PARENT_FIELD_PREFIX));
                $parentIds = $live['smart_processes'][$parent]['ids'] ?? null;
                if ($parentIds === null || !isset($live['smart_processes'][$code]['parents'][$parent])) {
                    throw new PortalException("связи {$code} → {$parent} ещё нет на портале");
                }
                return $open . PortalModel::PARENT_FIELD_PREFIX . $parentIds['entity_type_id'] . $close;
            }
            if (!isset($live['smart_processes'][$code]['fields'][$field])) {
                throw new PortalException("поля {$code}/{$field} ещё нет на портале");
            }
            return $open . PortalModel::ufName((int) $ids['type_id'], (string) $field) . $close;
        }, $value);
    }

    // --- обратно: канонический вид → текст спецификации (для pull) -------------------------------

    /** Канонический вид → структура для записи в файл (короткие формы прав, без пустых разделов). */
    public static function toDocument(array $canonical): array
    {
        $doc = ['version' => 1];
        if (isset($canonical['currencies'])) {
            $doc['currencies'] = $canonical['currencies'];
        }
        foreach (['groups', 'smart_processes'] as $section) {
            if (!empty($canonical[$section])) {
                $doc[$section] = $canonical[$section];
            }
        }
        foreach ($doc['smart_processes'] ?? [] as $code => $type) {
            foreach (['stages', 'card', 'required_system', 'parents', 'kanban', 'client_layout'] as $key) {
                if (($type[$key] ?? null) === null) {
                    unset($doc['smart_processes'][$code][$key]);
                }
            }
            if (!$type['features']) {
                unset($doc['smart_processes'][$code]['features']);
            }
            foreach ($type['card'] ?? [] as $i => $block) {
                if (!$block['hidden_when_empty']) {
                    unset($doc['smart_processes'][$code]['card'][$i]['hidden_when_empty']);
                }
                if (!($block['titles'] ?? [])) {
                    unset($doc['smart_processes'][$code]['card'][$i]['titles']);
                }
            }
            foreach ($type['remove_fields'] ?? [] as $field) {
                $doc['smart_processes'][$code]['fields'][$field] = PortalModel::FIELD_DELETE;
            }
            unset($doc['smart_processes'][$code]['remove_fields']);
            if (empty($doc['smart_processes'][$code]['fields'])) {
                unset($doc['smart_processes'][$code]['fields']);
            }
        }
        if (($canonical['sections'] ?? null) !== null) {
            $doc['sections'] = $canonical['sections'];
        }
        foreach ($canonical['crm_roles'] ?? [] as $code => $role) {
            $permissions = [];
            foreach ($role['permissions'] as $entity => $perms) {
                foreach ($perms as $perm => $value) {
                    $permissions[$entity][$perm] = $value['stages']
                        ? array_filter(['default' => $value['default'] ?? ($perm === PortalModel::TRANSITION ? null : 'none'),
                            'stages' => $value['stages']], fn ($v) => $v !== null)
                        : $value['default'];
                }
            }
            $doc['crm_roles'][$code] = ['name' => $role['name'], 'members' => $role['members']]
                + (empty($role['section_members']) ? [] : ['section_members' => $role['section_members']])
                + ['permissions' => $permissions];
        }
        if (!empty($canonical['modules'])) {
            $doc['modules'] = $canonical['modules'];
        }
        if ($bizproc = Bizproc::toDocument($canonical['bizproc'] ?? [])) {
            $doc['bizproc'] = $bizproc;
        }
        return $doc;
    }

    /**
     * pull: живое состояние → документ спецификации. Служебное (элементы в стадиях, состав групп,
     * SETTINGS полей) отбрасывается; $only — спецификация, если снимок нужен только по её кодам.
     */
    public static function fromLive(array $state, ?array $only = null): array
    {
        if ($only !== null) {
            foreach (['groups', 'smart_processes', 'crm_roles', 'modules'] as $section) {
                $state[$section] = array_intersect_key($state[$section], $only[$section]);
            }
            if (!isset($only['currencies'])) {
                unset($state['currencies']);
            }
            $state['sections'] = ($only['sections'] ?? null) === null ? null
                : array_intersect_key($state['sections'] ?? [], $only['sections']);
            foreach ($state['section_roles'] ?? [] as $section => $roles) {
                $state['section_roles'][$section] = array_intersect_key($roles, $only['crm_roles']);
            }
        }
        // места типов: только типы снимка; роли рабочих мест — права той же роли спецификации
        foreach ($state['sections'] ?? [] as $section => $info) {
            $state['sections'][$section] = ['title' => $info['title'],
                'types' => array_values(array_intersect($info['types'], array_keys($state['smart_processes'])))];
        }
        foreach ($state['section_roles'] ?? [] as $section => $roles) {
            foreach ($roles as $code => $role) {
                $state['crm_roles'][$code] ??= ['name' => $role['name'], 'members' => $role['members'], 'permissions' => []];
                $state['crm_roles'][$code]['permissions'] += $role['permissions'];
                ksort($state['crm_roles'][$code]['permissions']);
                if ($role['members'] !== $state['crm_roles'][$code]['members']) {
                    $state['crm_roles'][$code]['section_members'][$section] = $role['members'];
                }
            }
        }
        ksort($state['crm_roles']);
        unset($state['section_roles']);
        unset($state['currencies']['formats']);   // форматы сумм — служебное: plan чинит «#VALUE#»
        // шаблоны и роботы выгружает Bizproc::pull (нужен разбор tools/bpt), служебные ID — не в документ
        unset($state['bizproc']);
        foreach ($state['groups'] as $code => $group) {
            unset($state['groups'][$code]['members'], $state['groups'][$code]['id']);
        }
        foreach ($state['smart_processes'] as $code => $type) {
            unset($state['smart_processes'][$code]['ids'], $state['smart_processes'][$code]['section']);
            foreach ($type['stages'] ?? [] as $i => $stage) {
                unset($state['smart_processes'][$code]['stages'][$i]['items']);
            }
            if (($type['features']['stages'] ?? true) === false || !$type['stages']) {
                $state['smart_processes'][$code]['stages'] = null;
            }
            foreach (array_keys($type['fields']) as $field) {
                unset($state['smart_processes'][$code]['fields'][$field]['settings']);
            }
            if (empty($type['parents'])) {
                $state['smart_processes'][$code]['parents'] = null;
            }
            unset($state['smart_processes'][$code]['kanban_personal']);
        }
        foreach ($state['modules'] as $module => $info) {
            $state['modules'][$module] = $info['options'];
        }
        return self::toDocument($state);
    }

    /**
     * Снимок без того, что спецификация не выражает: тип с воронками или чужими стадиями, роль с участником
     * не по коду. Такую роль нельзя класть в спецификацию — apply перезапишет состав и отвяжет участника.
     *
     * @return array{document: array, skipped: array<string, string>} skipped: «раздел.код» → первая ошибка
     */
    public static function expressible(array $document): array
    {
        $skipped = [];
        while (true) {
            try {
                self::normalize($document);
                break;
            } catch (PortalException $e) {
                $removed = false;
                foreach ($e->details as $error) {
                    if (preg_match('/^(groups|smart_processes|crm_roles)\.([A-Za-z0-9_]+)[.:\[]/', $error, $m)
                        && isset($document[$m[1]][$m[2]])) {
                        unset($document[$m[1]][$m[2]]);
                        $skipped["{$m[1]}.{$m[2]}"] = substr($error, strlen("{$m[1]}.{$m[2]}"));
                        $removed = true;
                    }
                }
                if (!$removed) {
                    throw $e;
                }
            }
        }
        ksort($skipped);
        return ['document' => $document, 'skipped' => $skipped];
    }

    public static function dump(array $document): string
    {
        if (!function_exists('yaml_emit')) {
            return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        }
        return (string) yaml_emit($document, YAML_UTF8_ENCODING);
    }

    // --- помощники -----------------------------------------------------------------------------

    /** Объект «код → описание»; ключ, который YAML прочитал как булево или число, — ошибка. */
    private function codeMap(mixed $raw, string $path, string $pattern = PortalModel::CODE_PATTERN): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw) || array_is_list($raw)) {
            $this->error($path, 'ожидается объект «код: описание»');
            return [];
        }
        $out = [];
        foreach ($raw as $code => $value) {
            if (!is_string($code) || !preg_match($pattern, $code)) {
                $this->error("{$path}.{$code}", 'код — латиница в верхнем регистре, цифры и _;'
                    . ' YAML читает ON, OFF, YES, NO, Y, N как булевы — такие коды берите в кавычки');
                continue;
            }
            $out[$code] = $value;
        }
        ksort($out);
        return $out;
    }

    private function text(mixed $value, string $path): string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->error($path, 'ожидается непустая строка');
            return '';
        }
        return trim($value);
    }

    private function flag(mixed $value, string $path): bool
    {
        if (!is_bool($value)) {
            $this->error($path, 'ожидается true или false');
            return false;
        }
        return $value;
    }

    private function unknownKeys(array $raw, array $allowed, string $path): void
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->error("{$path}.{$key}", 'неизвестный ключ; допустимы: ' . implode(', ', $allowed));
            }
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = "{$path}: {$message}";
    }
}
