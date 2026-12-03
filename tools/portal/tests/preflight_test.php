<?php
/** Предупреждения перед первым apply: по отчёту remote/preflight.php, без портала. */

declare(strict_types=1);

function preflightReport(array $patch = []): array
{
    return array_replace_recursive([
        'license' => ['custom_sections' => true],
        'currency' => ['base' => 'KZT', 'deals_by_currency' => []],
        'groups' => ['EMPLOYEES_s1' => ['name' => 'Сотрудники', 'members' => 10,
            'crm_roles' => ['D16_EMPLOYEES «Все сотрудники (D16)»', 'ADMIN_WEB_FORM «Администратор» [CRM_WEBFORM]']]],
        'agents' => ['crontab_support' => true],
        'existing' => ['local' => [], 'local_is_git' => false],
    ], $patch);
}

test('Preflight: портал готов — предупреждений нет', function () {
    $spec = specFromYaml("currencies: {base: KZT, list: [KZT]}\n");
    assertSame([], Preflight::warnings($spec, preflightReport()));
});

test('Preflight: роль-администратор у сотрудников, другая базовая валюта, нет мест, нет cron, /local не git', function () {
    $spec = specFromYaml(sectionsYaml());
    $report = preflightReport([
        'license' => ['custom_sections' => false],
        'currency' => ['base' => 'RUB', 'deals_by_currency' => ['RUB' => 40, 'USD' => 2]],
        'agents' => ['crontab_support' => false],
        'existing' => ['local' => ['php_interface'], 'local_is_git' => false],
    ]);
    $report['groups']['EMPLOYEES_s1']['crm_roles'][] = 'ADMIN_AUTOMATED_SOLUTION «Администратор» [AUTOMATED_SOLUTION_LIST]';
    $text = implode("\n", Preflight::warnings($spec, $report));
    foreach (['рабочие места недоступны', 'базовая валюта портала RUB, в спецификации KZT', 'сделок: 42',
        'у группы EMPLOYEES_s1 «Сотрудники» роль-администратор: ADMIN_AUTOMATED_SOLUTION', 'не на cron',
        '/local уже есть и это не git-клон'] as $needle) {
        assertTrue(str_contains($text, $needle), "нет «{$needle}»:\n{$text}");
    }
    assertTrue(!str_contains($text, 'ADMIN_WEB_FORM'), 'роль форм — не администратор CRM');
});
