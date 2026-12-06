<?php
/**
 * Портал как код: спецификация компании (коды, без ID) ↔ живой портал Битрикс24 (коробка).
 *
 *   php tools/portal/portal.php check <spec>                      проверить спецификацию, без портала
 *   php tools/portal/portal.php plan  <spec> --transport=docker   расхождения, ничего не меняет
 *   php tools/portal/portal.php apply <spec> --transport=docker --confirm=<отпечаток>
 *   php tools/portal/portal.php pull  [<spec>] --transport=docker [-o <файл>]
 *   php tools/portal/portal.php items <spec> <csv> --process=<КОД> --key=<ПОЛЕ,…> --transport=docker [--update] [--confirm=…]
 *
 * Ключи: --transport=docker|ssh, --env=<.env>, --docker-dir, --root, --ssh-host, --ssh-user, --ssh-port,
 * --sudo-user, --ssh-key, --json, --backup-dir (резервные копии шаблонов и роботов до замены). Подробно — README.md. Коды выхода: 0 — успех, 1 — ошибки, 2 — неверный вызов.
 */

declare(strict_types=1);

foreach (['PortalException', 'Model', 'Spec', 'Diff', 'Items', 'Transport', 'Bizproc', 'Preflight'] as $class) {
    require_once __DIR__ . "/src/{$class}.php";
}
Bizproc::requireBpt();

[$command, $args, $opts] = portal_cli_args(array_slice($argv, 1));
try {
    exit(match ($command) {
        'check' => cmd_check($args, $opts),
        'plan' => cmd_plan($args, $opts),
        'apply' => cmd_apply($args, $opts),
        'pull' => cmd_pull($args, $opts),
        'items' => cmd_items($args, $opts),
        'preflight' => cmd_preflight($args, $opts),
        'install' => cmd_install($args, $opts),
        default => usage(),
    });
} catch (PortalException $e) {
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

function usage(): int
{
    fwrite(STDERR, "Команды: check <spec> | plan <spec> | apply <spec> --confirm=<отпечаток> | pull [<spec>] [-o файл]\n"
        . "         items <spec> <csv> --process=<КОД> --key=<ПОЛЕ,…> [--update] [--confirm=<отпечаток>]\n"
        . "         preflight <spec> (только чтение) | install <spec> [--confirm=yes] (модули из раздела modules)\n"
        . "Портал: --transport=docker (стенд C:/docker/b24-test) или --transport=ssh (доступ из .env). См. tools/portal/README.md\n");
    return 2;
}

/**
 * Установка модулей из раздела modules спецификации, которые лежат в /local/modules и ещё не установлены.
 * Без --confirm=yes — только список; модуль без папки — ошибка (сначала выложить код).
 */
function cmd_install(array $args, array $opts): int
{
    $file = spec_file($args);
    $spec = Spec::normalize(Spec::load($file));
    $transport = transport($opts, $file);
    $confirm = ($opts['confirm'] ?? null) === 'yes';
    $result = $transport->run('install', ['modules' => array_keys($spec['modules']), 'confirm' => $confirm]);
    echo 'Портал: ' . $transport->describe() . PHP_EOL;
    echo 'Установлены: ' . ($result['installed'] ? implode(', ', $result['installed']) : 'нет') . PHP_EOL;
    if ($result['missing']) {
        echo 'Нет папки в /local/modules (сначала выложить код): ' . implode(', ', $result['missing']) . PHP_EOL;
        return 1;
    }
    if (!$result['to_install']) {
        echo 'Ставить нечего.' . PHP_EOL;
        return 0;
    }
    if (!$confirm) {
        echo 'Будут установлены: ' . implode(', ', $result['to_install']) . PHP_EOL
            . 'Установить: install … --confirm=yes' . PHP_EOL;
        return 0;
    }
    echo 'Установлено: ' . ($result['done'] ? implode(', ', $result['done']) : 'ничего') . PHP_EOL;
    if ($result['failed']) {
        echo "Ошибка {$result['failed']['module']}: {$result['failed']['message']}" . PHP_EOL;
        return 1;
    }
    return 0;
}

/**
 * Проверка портала перед первым apply — только чтение: версии, рабочие места в лицензии, валюта, роли штатных
 * групп, что уже есть, cron. «!» — то, что решить до apply (см. Preflight::warnings).
 */
function cmd_preflight(array $args, array $opts): int
{
    $file = spec_file($args);
    $spec = Spec::normalize(Spec::load($file));
    $transport = transport($opts, $file);
    $members = [];
    foreach ($spec['crm_roles'] as $role) {
        foreach ($role['members'] as $member) {
            $members[] = substr($member, strlen('group:'));
        }
    }
    $report = $transport->run('preflight', ['groups' => array_values(array_unique($members))]);
    if (isset($opts['json'])) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return 0;
    }
    echo 'Портал: ' . $transport->describe() . PHP_EOL;
    echo Spec::dump($report);
    $warnings = Preflight::warnings($spec, $report);
    echo $warnings ? 'До apply решить:' . PHP_EOL . implode('', array_map(fn ($w) => "  ! {$w}" . PHP_EOL, $warnings))
        : 'Препятствий для apply не видно.' . PHP_EOL;
    return 0;
}

function cmd_check(array $args, array $opts): int
{
    $spec = Spec::normalize(Spec::load(spec_file($args)));
    // шаблоны и роботы собирает tools/bpt по условным ID: ошибки свойств и плейсхолдеров — без портала
    $bp = Bizproc::checkOffline($spec);
    foreach ($bp['warnings'] as $warning) {
        echo "  ! {$warning}" . PHP_EOL;
    }
    if ($bp['errors']) {
        throw new PortalException('шаблоны и роботы с ошибками:', $bp['errors']);
    }
    printf("Спецификация в порядке: смарт-процессов %d, групп %d, ролей %d, модулей %d%s%s, шаблонов БП %d, стадий с роботами %d\n",
        count($spec['smart_processes']), count($spec['groups']), count($spec['crm_roles']), count($spec['modules']),
        isset($spec['currencies']) ? ', валют ' . count($spec['currencies']['list']) : '',
        $spec['sections'] !== null ? ', рабочих мест ' . count($spec['sections']) : '',
        count($spec['bizproc']['templates']), array_sum(array_map('count', $spec['bizproc']['robots'])));
    return 0;
}

function cmd_plan(array $args, array $opts): int
{
    $file = spec_file($args);
    $spec = Spec::normalize(Spec::load($file));
    $transport = transport($opts, $file);
    $plan = plan($transport, $spec);
    if (isset($opts['json'])) {
        echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return $plan['errors'] ? 1 : 0;
    }
    echo 'Портал: ' . $transport->describe() . PHP_EOL;
    print_plan($plan);
    if (!$plan['errors'] && $plan['ops']) {
        echo PHP_EOL . "Применить этот план: apply … --confirm={$plan['fingerprint']}" . PHP_EOL;
    }
    return $plan['errors'] ? 1 : 0;
}

function cmd_apply(array $args, array $opts): int
{
    $file = spec_file($args);
    $spec = Spec::normalize(Spec::load($file));
    $transport = transport($opts, $file);
    echo 'Портал: ' . $transport->describe() . PHP_EOL;
    $plan = plan($transport, $spec);
    if ($plan['errors']) {
        print_plan($plan);
        echo PHP_EOL . 'apply не выполняется: в плане ошибки.' . PHP_EOL;
        return 1;
    }
    if (!$plan['ops']) {
        print_plan($plan);
        return 0;
    }
    $confirm = $opts['confirm'] ?? null;
    if (!is_string($confirm) || $confirm === '') {
        print_plan($plan);
        echo PHP_EOL . "Ничего не изменено. Покажите план человеку; после его «да»: apply … --confirm={$plan['fingerprint']}" . PHP_EOL;
        return 2;
    }
    if ($confirm !== $plan['fingerprint']) {
        print_plan($plan);
        echo PHP_EOL . "Ничего не изменено: план изменился (подтверждён {$confirm}, сейчас {$plan['fingerprint']})."
            . ' Покажите человеку новый план.' . PHP_EOL;
        return 1;
    }
    $result = $transport->run('apply', ['ops' => $plan['ops']]);
    save_backups($result['backups'] ?? [], $opts, $file);
    echo PHP_EOL . 'Выполнено:' . PHP_EOL;
    foreach ($result['done'] as $i) {
        echo '  ✓ ' . describe_op($plan['ops'][$i]) . PHP_EOL;
    }
    $failed = $result['failed'] ?? null;
    if ($failed) {
        echo '  ✗ ' . describe_op($plan['ops'][$failed['index']]) . PHP_EOL . '    ' . $failed['message'] . PHP_EOL;
    }
    $after = plan($transport, $spec);
    echo PHP_EOL;
    if (!$after['ops'] && !$after['errors']) {
        echo 'Проверка: портал совпадает со спецификацией, повторный apply — «изменений нет».' . PHP_EOL;
        return $failed ? 1 : 0;
    }
    echo 'Проверка: остались расхождения —' . PHP_EOL;
    print_plan($after);
    return 1;
}

function cmd_pull(array $args, array $opts): int
{
    $file = $args[0] ?? null;
    $only = $file !== null ? Spec::normalize(Spec::load($file)) : null;
    $transport = transport($opts, $file);
    $state = live_state($transport, $only === null ? null : array_keys($only['modules']),
        $only === null ? ['templates' => [], 'robots' => [], 'all' => true] : Bizproc::request($only));
    $pulled = Spec::expressible(Spec::fromLive($state, $only));
    // шаблоны и роботы: разбор tools/bpt, плейсхолдеры — по кодам спецификации (заданной или выгруженной)
    $bizproc = Bizproc::toDocument(Bizproc::pull($only ?? Spec::normalize($pulled['document']), $state, $only !== null));
    if ($bizproc) {
        $pulled['document']['bizproc'] = $bizproc;
        $pulled = ['document' => Spec::expressible($pulled['document'])['document'], 'skipped' => $pulled['skipped']];
    }
    $text = "# Снимок портала: {$transport->describe()}, " . date('Y-m-d H:i') . PHP_EOL
        . '# Сверьте перед тем, как класть в спецификацию: здесь всё, что есть на портале и выражается кодами.' . PHP_EOL
        . Spec::dump($pulled['document']);
    foreach ($state['unmanaged'] ?? [] as $note) {
        fwrite(STDERR, "! {$note}" . PHP_EOL);
    }
    foreach ($pulled['skipped'] as $what => $why) {
        fwrite(STDERR, "! не выгружено {$what} — " . ltrim($why, '.') . PHP_EOL);
    }
    $out = $opts['o'] ?? null;
    if (is_string($out)) {
        file_put_contents($out, $text);
        fwrite(STDERR, "Записано: {$out}" . PHP_EOL);
    } else {
        echo $text;
    }
    return 0;
}

/** Элементы справочника из CSV: план по ключу; с --confirm=<отпечаток> — запись и проверка повторным чтением. */
function cmd_items(array $args, array $opts): int
{
    $file = spec_file($args);
    $csv = $args[1] ?? throw new PortalException('нужен CSV: items <spec> <csv> --process=<КОД> --key=<ПОЛЕ,…>');
    $process = (string) ($opts['process'] ?? throw new PortalException('нужен --process=<код смарт-процесса>'));
    $key = array_values(array_filter(explode(',', (string) ($opts['key'] ?? ''))));
    if (!$key) {
        throw new PortalException('нужен --key=<поле,…>: по нему повторный импорт узнаёт уже созданные элементы');
    }
    $spec = Spec::normalize(Spec::load($file));
    $type = $spec['smart_processes'][$process] ?? throw new PortalException("в спецификации нет смарт-процесса {$process}");
    $want = Items::normalize(Items::readCsv($csv), $type, $key, $process);
    $fields = array_keys($want[0] ?? ['TITLE' => '']);
    $transport = transport($opts, $file);
    echo 'Портал: ' . $transport->describe() . PHP_EOL;
    // поле-привязка: связанный тип — из спецификации (импорт понимает привязку к одному типу)
    $links = [];
    foreach ($fields as $code) {
        if (($type['fields'][$code]['type'] ?? '') === 'crm') {
            $links[$code] = $type['fields'][$code]['link'][0];
        }
    }
    $input = ['process' => $process, 'fields' => $fields, 'links' => $links];
    $read = fn () => $transport->run('items', $input + ['mode' => 'read']);
    $live = $read();
    $plan = Items::plan($want, $live['items'], $key, isset($opts['update']), $live['links'] ?? []);
    $fingerprint = Diff::fingerprint($plan['ops']);
    $creates = count(array_filter($plan['ops'], fn ($o) => $o['op'] === 'create'));
    printf("%s: в файле %d, уже есть без отличий %d; создать %d, обновить %d (отпечаток %s)\n", $process, count($want),
        $plan['same'], $creates, count($plan['ops']) - $creates, $fingerprint);
    foreach (array_slice($plan['ops'], 0, 5) as $op) {
        echo '  ' . ($op['op'] === 'create' ? '+ ' : "~ #{$op['id']} ") . json_encode($op['values'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
    if (count($plan['ops']) > 5) {
        echo '  … ещё ' . (count($plan['ops']) - 5) . PHP_EOL;
    }
    foreach ($plan['notes'] as $note) {
        echo "  ! {$note}" . PHP_EOL;
    }
    foreach ($plan['errors'] as $error) {
        echo "  ✗ {$error}" . PHP_EOL;
    }
    if ($plan['errors']) {
        return 1;
    }
    if (!$plan['ops']) {
        echo 'Изменений нет.' . PHP_EOL;
        return 0;
    }
    $confirm = $opts['confirm'] ?? null;
    if ($confirm !== $fingerprint) {
        echo PHP_EOL . (is_string($confirm) ? "Ничего не изменено: план другой (подтверждён {$confirm}). " : 'Ничего не изменено. ')
            . "После «да» человека: items … --confirm={$fingerprint}" . PHP_EOL;
        return is_string($confirm) ? 1 : 2;
    }
    $result = $transport->run('items', $input + ['mode' => 'write', 'ops' => $plan['ops'],
        'skip_required' => isset($opts['skip-required'])]);
    echo "Записано: {$result['done']}" . PHP_EOL;
    if (isset($result['failed'])) {
        echo "  ✗ строка плана {$result['failed']['index']}: {$result['failed']['message']}" . PHP_EOL;
        return 1;
    }
    $live = $read();
    $after = Items::plan($want, $live['items'], $key, isset($opts['update']), $live['links'] ?? []);
    if ($after['ops'] || $after['errors']) {
        echo 'Проверка: остались расхождения — создать/обновить ' . count($after['ops']) . PHP_EOL;
        return 1;
    }
    echo 'Проверка: повторный импорт — «изменений нет».' . PHP_EOL;
    return 0;
}

// --- общее ---------------------------------------------------------------------------------------

/** @return array{fingerprint: string, ops: array, errors: string[], notes: string[]} */
function plan(Transport $transport, array $spec): array
{
    $request = Bizproc::request($spec);
    $live = live_state($transport, array_keys($spec['modules']), $request);
    $diff = Diff::compute($spec, $live);
    if ($request !== null) {
        // шаблоны и роботы — после остальных операций: им нужны поля, стадии и группы портала
        $bp = Bizproc::diff($spec, $live, (bool) $diff['ops']);
        array_push($diff['ops'], ...$bp['ops']);
        array_push($diff['errors'], ...$bp['errors']);
        array_push($diff['notes'], ...$bp['notes'], ...$bp['warnings']);
    }
    return ['fingerprint' => Diff::fingerprint($diff['ops'])] + $diff;
}

function describe_op(array $op): string
{
    return in_array($op['op'], ['template.set', 'robots.set'], true) ? Bizproc::describe($op) : Diff::describe($op);
}

/** Резервные копии с портала (шаблон до замены, роботы стадии) — в --backup-dir или <папка спецификации>/.portal-backup. */
function save_backups(array $backups, array $opts, string $specFile): void
{
    if (!$backups) {
        return;
    }
    $root = is_string($opts['backup-dir'] ?? null) ? $opts['backup-dir'] : dirname($specFile) . '/.portal-backup';
    $dir = rtrim($root, '/\\') . '/' . date('Ymd-His');
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new PortalException("не удалось создать папку резервных копий {$dir}");
    }
    foreach ($backups as $backup) {
        $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $backup['name']);
        file_put_contents("{$dir}/{$name}", base64_decode((string) $backup['content']));
        echo "Резервная копия: {$dir}/{$name}" . PHP_EOL;
    }
}

/** Состояние портала в каноническом виде (права — тем же правилом, что спецификация). */
function live_state(Transport $transport, ?array $modules, ?array $bizproc = null): array
{
    $state = $transport->run('state', ['modules' => $modules, 'bizproc' => $bizproc]);
    foreach ($state['crm_roles'] as $code => $role) {
        $state['crm_roles'][$code]['permissions'] = Spec::canonicalPermissions($role['permissions']);
    }
    foreach ($state['section_roles'] ?? [] as $section => $roles) {
        foreach ($roles as $code => $role) {
            $state['section_roles'][$section][$code]['permissions'] = Spec::canonicalPermissions($role['permissions']);
        }
    }
    return $state;
}

function print_plan(array $plan): void
{
    if ($plan['ops']) {
        printf("План: изменений %d (отпечаток %s)\n", count($plan['ops']), $plan['fingerprint']);
        foreach ($plan['ops'] as $op) {
            echo '  ' . describe_op($op) . PHP_EOL;
        }
    } else {
        echo 'Изменений нет: портал совпадает со спецификацией.' . PHP_EOL;
    }
    if ($plan['notes']) {
        echo 'Замечания:' . PHP_EOL;
        foreach ($plan['notes'] as $note) {
            echo "  ! {$note}" . PHP_EOL;
        }
    }
    if ($plan['errors']) {
        echo 'Ошибки (apply невозможен):' . PHP_EOL;
        foreach ($plan['errors'] as $error) {
            echo "  ✗ {$error}" . PHP_EOL;
        }
    }
}

function transport(array $opts, ?string $specFile): Transport
{
    $env = $opts['env'] ?? null;
    if (!is_string($env) && $specFile !== null) {
        foreach ([dirname($specFile) . '/.env', dirname($specFile, 2) . '/.env'] as $candidate) {
            if (is_file($candidate)) {
                $env = $candidate;
                break;
            }
        }
    }
    if (is_string($opts['env'] ?? null) && !is_file($opts['env'])) {
        throw new PortalException("нет файла {$opts['env']}");
    }
    return Transport::fromOptions($opts, Transport::readEnv(is_string($env) ? $env : null));
}

function spec_file(array $args): string
{
    return $args[0] ?? throw new PortalException('укажите файл спецификации');
}

/** @return array{0: string, 1: string[], 2: array<string, string|true>} */
function portal_cli_args(array $argv): array
{
    $command = (string) array_shift($argv);
    $args = $opts = [];
    for ($i = 0; $i < count($argv); $i++) {
        if ($argv[$i] === '-o') {
            $opts['o'] = $argv[++$i] ?? '';
        } elseif (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argv[$i], $m)) {
            $opts[$m[1]] = $m[2] ?? true;
        } else {
            $args[] = $argv[$i];
        }
    }
    return [$command, $args, $opts];
}
