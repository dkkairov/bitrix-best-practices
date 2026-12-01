<?php
/**
 * Сравнение спецификации с живым порталом: список операций, ошибок и замечаний.
 *
 * Обе стороны — в каноническом виде (Spec::normalize и remote/state.php). Операции адресуют всё
 * кодами: ID разрешает remote/apply.php в момент выполнения, поэтому один план годится и для
 * пустого стенда, и для прода. Чистый PHP без Битрикса — проверяется тестами без портала.
 *
 * Что CLI никогда не делает сам: не удаляет смарт-процессы, поля, группы, роли и валюты, которых
 * нет в спецификации (только замечание), не меняет тип и множественность существующего поля,
 * не удаляет стадию с элементами. Стадии, карточка, состав и права роли — по спецификации целиком.
 */

declare(strict_types=1);

final class Diff
{
    /** Сущности прав CRM, которые можно назвать в спецификации напрямую (не смарт-процессы). */
    public const RAW_PERMISSION_ENTITIES = ['LEAD', 'DEAL', 'CONTACT', 'COMPANY', 'QUOTE', 'SMART_INVOICE', 'CONFIG'];

    /** Цели поля «Привязка к CRM» кроме смарт-процессов. */
    public const RAW_LINK_TARGETS = ['LEAD', 'DEAL', 'CONTACT', 'COMPANY'];

    private array $ops = [];
    private array $errors = [];
    private array $notes = [];

    /** @return array{ops: array, errors: string[], notes: string[]} */
    public static function compute(array $desired, array $actual): array
    {
        $diff = new self();
        $diff->run($desired, $actual);
        return ['ops' => $diff->ops, 'errors' => $diff->errors, 'notes' => $diff->notes];
    }

    /** Отпечаток плана: apply выполняет только тот план, который человек видел. */
    public static function fingerprint(array $ops): string
    {
        return substr(hash('sha256', json_encode($ops, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 12);
    }

    private function run(array $desired, array $actual): void
    {
        if (isset($desired['currencies'])) {
            $this->currencies($desired['currencies'], $actual['currencies'] ?? ['base' => null, 'list' => []]);
        }
        foreach ($desired['groups'] as $code => $group) {
            $this->group($code, $group, $actual['groups'][$code] ?? null);
        }
        // Сначала все типы: поле-привязка ссылается на тип, который может идти позже по алфавиту
        $lives = [];
        foreach ($desired['smart_processes'] as $code => $type) {
            $lives[$code] = $this->type($code, $type, $actual['smart_processes'][$code] ?? null);
        }
        $cards = [];
        foreach ($desired['smart_processes'] as $code => $type) {
            $live = $lives[$code];
            if ($type['stages'] !== null) {
                $this->stages($code, $type['stages'], $live['stages'] ?? []);
            }
            $this->fields($code, $type['fields'], $live['fields'], $desired, $actual, $type['remove_fields'] ?? []);
            if ($type['card'] !== null && $type['card'] !== $live['card']) {
                $cards[] = ['op' => 'card.set', 'process' => $code, 'blocks' => $type['card']];
            }
            $have = $live['required_system'] ?? [];
            if ($type['required_system'] !== null && $type['required_system'] !== $have) {
                $cards[] = ['op' => 'required.set', 'process' => $code,
                    'add' => array_values(array_diff($type['required_system'], $have)),
                    'remove' => array_values(array_diff($have, $type['required_system']))];
            }
        }
        array_push($this->ops, ...$cards);
        foreach ($desired['crm_roles'] as $code => $role) {
            $this->role($code, $role, $actual['crm_roles'][$code] ?? null, $desired, $actual);
        }
        foreach ($desired['modules'] as $module => $options) {
            $this->module($module, $options, $actual['modules'][$module] ?? null, $actual);
        }
        foreach ($actual['unmanaged'] ?? [] as $note) {
            $this->notes[] = $note;
        }
    }

    private function currencies(array $want, array $have): void
    {
        foreach (array_diff($want['list'], $have['list']) as $code) {
            $this->ops[] = ['op' => 'currency.add', 'code' => $code];
        }
        if ($want['base'] !== null && $want['base'] !== $have['base']) {
            $this->ops[] = ['op' => 'currency.base', 'code' => $want['base'], 'was' => $have['base']];
        }
        // формат суммы с «#VALUE#» (валюта заведена до исправления или вручную из классификатора) — чиним
        foreach (array_intersect($want['list'], $have['list']) as $code) {
            $fix = $was = [];
            foreach ($have['formats'][$code] ?? [] as $lid => $format) {
                if (PortalModel::currencyFormat($format) !== $format) {
                    $fix[$lid] = PortalModel::currencyFormat($format);
                    $was[$lid] = $format;
                }
            }
            if ($fix) {
                $this->ops[] = ['op' => 'currency.format', 'code' => $code, 'formats' => $fix, 'was' => $was];
            }
        }
        if ($extra = array_values(array_diff($have['list'], $want['list']))) {
            $this->notes[] = 'валюты на портале не из спецификации (не удаляю): ' . implode(', ', $extra);
        }
    }

    private function group(string $code, array $want, ?array $have): void
    {
        if ($have === null) {
            $this->ops[] = ['op' => 'group.create', 'code' => $code] + $want;
            $this->notes[] = "группа {$code} будет пустой: состав заводит человек";
            return;
        }
        if ($have['name'] !== $want['name'] || $have['description'] !== $want['description']) {
            $this->ops[] = ['op' => 'group.update', 'code' => $code] + $want
                + ['was' => ['name' => $have['name'], 'description' => $have['description']]];
        }
        if (($have['members'] ?? 0) === 0) {
            $this->notes[] = "группа {$code} пуста: шаг «любой из группы» остановит процесс";
        }
    }

    /** @return array живое состояние типа; для ещё не созданного — каким его создаст портал */
    private function type(string $code, array $want, ?array $have): array
    {
        if ($have === null) {
            $this->ops[] = ['op' => 'type.create', 'code' => $code, 'title' => $want['title'], 'features' => $want['features']];
            return ['title' => $want['title'], 'features' => $want['features'], 'fields' => [], 'card' => null,
                'required_system' => [],
                'stages' => array_map(fn ($c) => ['code' => $c, 'name' => '', 'semantics' => match ($c) {
                    'SUCCESS' => 'success', 'FAIL' => 'fail', default => 'process'}, 'items' => 0], PortalModel::DEFAULT_STAGES)];
        }
        $changed = [];
        foreach ($want['features'] as $key => $value) {
            if (($have['features'][$key] ?? null) !== $value) {
                $changed[$key] = $value;
            }
        }
        if ($have['title'] !== $want['title'] || $changed) {
            $this->ops[] = ['op' => 'type.update', 'code' => $code, 'title' => $want['title'], 'features' => $changed,
                'was' => ['title' => $have['title']]];
        }
        return $have;
    }

    private function stages(string $type, array $want, array $have): void
    {
        $haveByCode = array_column($have, null, 'code');
        $wantCodes = array_column($want, 'code');
        $created = false;
        foreach ($want as $stage) {
            $live = $haveByCode[$stage['code']] ?? null;
            if ($live === null) {
                $this->ops[] = ['op' => 'stage.create', 'process' => $type] + $stage;
                $created = true;
                continue;
            }
            $differs = $live['name'] !== $stage['name'] || $live['semantics'] !== $stage['semantics']
                || (isset($stage['color']) && ($live['color'] ?? null) !== $stage['color']);
            if ($differs) {
                $this->ops[] = ['op' => 'stage.update', 'process' => $type] + $stage
                    + ['was' => ['name' => $live['name'], 'semantics' => $live['semantics']]];
            }
        }
        foreach ($have as $live) {
            if (in_array($live['code'], $wantCodes, true)) {
                continue;
            }
            if (($live['items'] ?? 0) > 0) {
                $this->errors[] = "{$type}: стадия {$live['code']} «{$live['name']}» не из спецификации, в ней элементов: {$live['items']}"
                    . ' — перенесите их на другую стадию или верните стадию в спецификацию';
                continue;
            }
            $this->ops[] = ['op' => 'stage.delete', 'process' => $type, 'code' => $live['code'], 'name' => $live['name']];
        }
        $liveOrder = array_values(array_intersect(array_column($have, 'code'), $wantCodes));
        $wantOrder = array_values(array_intersect($wantCodes, $liveOrder));
        if ($created || $liveOrder !== $wantOrder) {
            $this->ops[] = ['op' => 'stages.order', 'process' => $type, 'order' => $wantCodes];
        }
    }

    private function fields(string $type, array $want, array $have, array $desired, array $actual, array $remove = []): void
    {
        foreach ($want as $code => $field) {
            foreach ($field['link'] ?? [] as $target) {
                if (!isset($desired['smart_processes'][$target]) && !isset($actual['smart_processes'][$target])
                    && !in_array($target, self::RAW_LINK_TARGETS, true)) {
                    $this->errors[] = "{$type}.{$code}: привязка к {$target} — нет такого смарт-процесса"
                        . ' ни в спецификации, ни на портале';
                }
            }
            $live = $have[$code] ?? null;
            if ($live === null) {
                $this->ops[] = ['op' => 'field.create', 'process' => $type, 'code' => $code] + self::fieldData($field);
                continue;
            }
            if ($live['type'] !== $field['type']) {
                $this->errors[] = "{$type}.{$code}: тип поля на портале {$live['type']}, в спецификации {$field['type']}"
                    . ' — тип существующего поля не меняется; заведите новое поле с другим кодом';
                continue;
            }
            if ($live['multiple'] !== $field['multiple']) {
                $this->errors[] = "{$type}.{$code}: множественность поля не меняется после создания"
                    . ' — заведите новое поле с другим кодом';
                continue;
            }
            $changes = [];
            foreach (['label', 'required', 'link'] as $key) {
                if (array_key_exists($key, $field) && ($live[$key] ?? null) !== $field[$key]) {
                    $changes[] = $key;
                }
            }
            if (isset($field['items'])) {
                // значения портала не из спецификации не удаляются (на них могут ссылаться элементы)
                $codes = array_column($field['items'], 'code');
                $liveItems = array_values(array_filter($live['items'] ?? [], fn ($i) => in_array($i['code'], $codes, true)));
                if ($liveItems !== $field['items']) {
                    $changes[] = 'items';
                }
                if ($extraItems = array_values(array_diff(array_column($live['items'] ?? [], 'code'), $codes))) {
                    $this->notes[] = "{$type}.{$code}: значения списка не из спецификации (не удаляю): " . implode(', ', $extraItems);
                }
            }
            foreach ($field['settings'] ?? [] as $key => $value) {
                if (($live['settings'][$key] ?? null) != $value) {
                    $changes[] = "settings.{$key}";
                }
            }
            if ($changes) {
                $this->ops[] = ['op' => 'field.update', 'process' => $type, 'code' => $code, 'changes' => $changes] + self::fieldData($field)
                    + ['was' => ['label' => $live['label'], 'required' => $live['required']]];
            }
        }
        foreach ($remove as $code) {
            if (isset($have[$code])) {
                $this->ops[] = ['op' => 'field.delete', 'process' => $type, 'code' => $code, 'label' => $have[$code]['label']];
            }
        }
        if ($extra = array_values(array_diff(array_keys(array_diff_key($have, $want)), $remove))) {
            $this->notes[] = "{$type}: поля на портале не из спецификации (не удаляю): " . implode(', ', $extra);
        }
    }

    /** Описание поля в операции: тип поля — field_type, ключ type в операциях не используется. */
    private static function fieldData(array $field): array
    {
        $field['field_type'] = $field['type'];
        unset($field['type']);
        return $field;
    }

    private function role(string $code, array $want, ?array $have, array $desired, array $actual): void
    {
        foreach ($want['members'] as $member) {
            $group = substr($member, strlen('group:'));
            if (!isset($desired['groups'][$group]) && !isset($actual['groups'][$group])) {
                $this->errors[] = "роль {$code}: группы {$group} нет ни в спецификации, ни на портале";
            }
        }
        // Сущность, которая уже встречается в правах ролей портала (EVENT, CCA, CONTACT_C1…), тоже известна
        $portalEntities = [];
        foreach ($actual['crm_roles'] ?? [] as $role) {
            $portalEntities += $role['permissions'];
        }
        foreach (array_keys($want['permissions']) as $entity) {
            if (!isset($desired['smart_processes'][$entity]) && !isset($actual['smart_processes'][$entity])
                && !isset($portalEntities[$entity]) && !in_array($entity, self::RAW_PERMISSION_ENTITIES, true)) {
                $this->errors[] = "роль {$code}: права на {$entity} — нет такого смарт-процесса; напрямую можно назвать "
                    . implode(', ', self::RAW_PERMISSION_ENTITIES);
            }
        }
        if ($have !== null && $have['name'] === $want['name'] && $have['members'] === $want['members']
            && $have['permissions'] === $want['permissions']) {
            return;
        }
        $this->ops[] = ['op' => 'role.set', 'code' => $code, 'create' => $have === null] + $want
            + ['changes' => $have === null ? [] : array_keys(array_filter([
                'name' => $have['name'] !== $want['name'],
                'members' => $have['members'] !== $want['members'],
                'permissions' => $have['permissions'] !== $want['permissions'],
            ]))];
    }

    private function module(string $module, array $options, ?array $have, array $actual): void
    {
        if ($have === null || !$have['installed']) {
            $this->errors[] = "модуль {$module} не установлен на портале — сначала выложите и установите его";
            return;
        }
        // Option ядра (main 26.x) приводит имя к нижнему регистру при записи и чтении: companyName → companyname
        $haveOptions = array_change_key_case($have['options'], CASE_LOWER);
        foreach ($options as $name => $value) {
            try {
                $value = Spec::resolveOption($value, $actual);   // коды спецификации → ID и UF этого портала
            } catch (PortalException $e) {
                $this->notes[] = "{$module}: {$name} — {$e->getMessage()}, сравню после apply (повторите plan)";
                continue;
            }
            $was = $haveOptions[strtolower((string) $name)] ?? null;
            if ($was !== $value) {
                $this->ops[] = ['op' => 'option.set', 'module' => $module, 'name' => $name, 'value' => $value,
                    'was' => $was];
            }
        }
    }

    // --- текст плана ---------------------------------------------------------------------------

    public static function describe(array $op): string
    {
        $was = $op['was'] ?? [];
        return match ($op['op']) {
            'currency.add' => "+ валюта {$op['code']}",
            'currency.base' => "~ базовая валюта: " . ($was ?: '—') . " → {$op['code']} (курсы других валют пересчитаются)",
            'currency.format' => "~ валюта {$op['code']}: формат суммы " . implode(', ', array_map(
                fn ($lid) => "{$lid} «{$was[$lid]}» → «{$op['formats'][$lid]}»", array_keys($op['formats']))),
            'group.create' => "+ группа {$op['code']} «{$op['name']}»",
            'group.update' => "~ группа {$op['code']}: «{$was['name']}» → «{$op['name']}»",
            'type.create' => "+ смарт-процесс {$op['code']} «{$op['title']}»" . self::features($op['features']),
            'type.update' => "~ смарт-процесс {$op['code']}"
                . ($was['title'] !== $op['title'] ? ": «{$was['title']}» → «{$op['title']}»" : '') . self::features($op['features']),
            'stage.create' => "+ {$op['process']}: стадия {$op['code']} «{$op['name']}»" . self::semantics($op['semantics']),
            'stage.update' => "~ {$op['process']}: стадия {$op['code']} " . ($was['name'] !== '' ? "«{$was['name']}» " : '')
                . "→ «{$op['name']}»" . (($was['semantics'] ?? $op['semantics']) !== $op['semantics']
                    ? " ({$was['semantics']} → {$op['semantics']})" : self::semantics($op['semantics'])),
            'stage.delete' => "- {$op['process']}: стадия {$op['code']} "
                . ($op['name'] === '' ? 'по умолчанию' : "«{$op['name']}»") . ' (элементов нет)',
            'stages.order' => "~ {$op['process']}: порядок стадий " . implode(' → ', $op['order']),
            'field.create' => "+ {$op['process']}: поле {$op['code']} «{$op['label']}» ({$op['field_type']})",
            'field.update' => "~ {$op['process']}: поле {$op['code']} «{$op['label']}»: " . implode(', ', $op['changes']),
            'field.delete' => "- {$op['process']}: поле {$op['code']} «{$op['label']}» (apply откажет, если в нём есть данные)",
            'required.set' => "~ {$op['process']}: обязательные системные поля"
                . ($op['add'] ? ' +' . implode(' +', $op['add']) : '') . ($op['remove'] ? ' -' . implode(' -', $op['remove']) : ''),
            'card.set' => "~ {$op['process']}: карточка — блоки " . implode(', ', array_map(
                fn ($b) => "«{$b['title']}» (" . count($b['fields'])
                    . ($b['hidden_when_empty'] ? ', пустые скрыты: ' . implode(', ', $b['hidden_when_empty']) : '') . ')',
                $op['blocks']))
                . '; личные настройки карточки у сотрудников сбрасываются',
            'role.set' => ($op['create'] ? '+' : '~') . " роль CRM {$op['code']} «{$op['name']}»"
                . ($op['create'] ? '' : ': ' . implode(', ', $op['changes'])) . ' — участники: '
                . ($op['members'] ? implode(', ', $op['members']) : 'нет'),
            'option.set' => "~ {$op['module']}: {$op['name']} = " . self::short($op['value'])
                . ($op['was'] !== null ? ' (было ' . self::short($op['was']) . ')' : ''),
            default => json_encode($op, JSON_UNESCAPED_UNICODE),
        };
    }

    private static function features(array $features): string
    {
        if (!$features) {
            return '';
        }
        $parts = [];
        foreach ($features as $key => $on) {
            $parts[] = ($on ? '+' : '-') . $key;
        }
        return ' [' . implode(' ', $parts) . ']';
    }

    private static function semantics(string $semantics): string
    {
        return $semantics === 'process' ? '' : " ({$semantics})";
    }

    private static function short(string $value): string
    {
        return mb_strlen($value) > 60 ? '«' . mb_substr($value, 0, 57) . '…»' : "«{$value}»";
    }
}
