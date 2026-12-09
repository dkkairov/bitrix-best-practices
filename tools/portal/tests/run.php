<?php
/**
 * Тесты CLI «портал как код» без портала: php tools/portal/tests/run.php [--filter=<часть имени>]
 * Код выхода: 0 — всё прошло, 1 — есть падения.
 */

declare(strict_types=1);

foreach (['PortalException', 'Model', 'Spec', 'Diff', 'Items', 'Transport', 'Bizproc', 'Preflight'] as $class) {
    require_once dirname(__DIR__) . "/src/{$class}.php";
}
Bizproc::requireBpt();

$GLOBALS['portal_tests'] = [];

function test(string $name, callable $fn): void
{
    $GLOBALS['portal_tests'][$name] = $fn;
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(trim($msg . ' ожидалось: ' . shortJson($expected) . ', получено: ' . shortJson($actual)));
    }
}

function assertTrue(bool $condition, string $msg): void
{
    if (!$condition) {
        throw new RuntimeException($msg);
    }
}

function assertThrows(callable $fn, string $needle, string $msg = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $needle)) {
            throw new RuntimeException("{$msg}: в ошибке нет «{$needle}»: {$e->getMessage()}");
        }
        return;
    }
    throw new RuntimeException("{$msg}: ошибка не возникла");
}

function shortJson(mixed $value): string
{
    $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return mb_strlen($json) > 600 ? mb_substr($json, 0, 600) . '…' : $json;
}

/** Канонический вид синтетической спецификации. */
function sampleSpec(): array
{
    return Spec::normalize(Spec::load(__DIR__ . '/fixtures/sample.yaml'));
}

/** Спецификация в YAML-строке поверх нормализации — для коротких тестов на ошибки. */
function specFromYaml(string $yaml): array
{
    return Spec::normalize(Spec::parse($yaml, 'yaml'));
}

/** Портал, на котором спецификация уже применена: так его отдал бы remote/state.php. */
function portalFromSpec(array $spec): array
{
    $state = ['currencies' => $spec['currencies'] ?? ['base' => null, 'list' => []], 'groups' => [], 'smart_processes' => [],
        'sections' => [], 'crm_roles' => [], 'section_roles' => [], 'modules' => [], 'unmanaged' => []];
    // права типа — в роли его места: CRM или рабочего места с тем же кодом роли
    $placement = PortalModel::placement($spec, []);
    foreach ($spec['sections'] ?? [] as $code => $section) {
        $state['sections'][$code] = $section + ['id' => count($state['sections']) + 1];
    }
    foreach ($spec['crm_roles'] as $code => $role) {
        $state['crm_roles'][$code] = array_diff_key($role, ['section_members' => true]);
        foreach ($role['permissions'] as $entity => $perms) {
            if (($section = $placement[$entity] ?? null) !== null) {
                unset($state['crm_roles'][$code]['permissions'][$entity]);
                $state['section_roles'][$section][$code] ??= ['name' => $role['name'],
                    'members' => $role['section_members'][$section] ?? $role['members'], 'permissions' => []];
                $state['section_roles'][$section][$code]['permissions'][$entity] = $perms;
            }
        }
    }
    foreach ($spec['groups'] as $code => $group) {
        $state['groups'][$code] = $group + ['members' => 1];
    }
    foreach ($spec['smart_processes'] as $code => $type) {
        $fields = [];
        foreach ($type['fields'] as $fieldCode => $field) {
            $fields[$fieldCode] = $field + ['settings' => $field['settings'] ?? []];
        }
        $stages = [];
        foreach ($type['stages'] ?? [] as $stage) {
            $stages[] = $stage + ['color' => '#ACE9FB', 'items' => 0];
        }
        $state['smart_processes'][$code] = ['title' => $type['title'], 'features' => $type['features'],
            'stages' => $stages, 'fields' => $fields, 'card' => $type['card'],
            'required_system' => $type['required_system'] ?? [], 'section' => $placement[$code] ?? null,
            'parents' => $type['parents'] ?? [], 'kanban' => $type['kanban'] ?? null, 'kanban_personal' => 0,
            'client_layout' => $type['client_layout'] ?? null];
    }
    foreach ($spec['modules'] as $module => $options) {
        $state['modules'][$module] = ['installed' => true, 'options' => $options];
    }
    return $state;
}

/** Пустой портал: модули d16 установлены, ничего не настроено. */
function emptyPortal(array $modules = ['d16.registry']): array
{
    $state = ['currencies' => ['base' => 'RUB', 'list' => ['EUR', 'RUB', 'USD']], 'groups' => [], 'smart_processes' => [],
        'crm_roles' => [], 'modules' => [], 'unmanaged' => []];
    foreach ($modules as $module) {
        $state['modules'][$module] = ['installed' => true, 'options' => []];
    }
    return $state;
}

function opNames(array $ops): array
{
    return array_map(fn ($op) => $op['op'] . ':' . ($op['process'] ?? $op['module'] ?? '') . ':' . ($op['code'] ?? $op['name'] ?? ''), $ops);
}

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/u', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}
foreach (glob(__DIR__ . '/*_test.php') ?: [] as $file) {
    require_once $file;
}
$filter = is_string($opts['filter'] ?? null) ? mb_strtolower($opts['filter']) : null;
$passed = $failed = $skipped = 0;
foreach ($GLOBALS['portal_tests'] as $name => $fn) {
    if ($filter !== null && !str_contains(mb_strtolower($name), $filter)) {
        $skipped++;
        continue;
    }
    try {
        $fn();
        $passed++;
        fwrite(STDOUT, "OK    {$name}" . PHP_EOL);
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDOUT, "FAIL  {$name}" . PHP_EOL . '      ' . $e->getMessage() . PHP_EOL);
    }
}
fwrite(STDOUT, sprintf("\nПройдено: %d, упало: %d%s\n", $passed, $failed, $skipped ? ", пропущено: {$skipped}" : ''));
exit($failed ? 1 : 0);
