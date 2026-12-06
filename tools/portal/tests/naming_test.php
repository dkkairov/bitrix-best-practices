<?php
/** Видимые названия без метки вендора «D16» и без названия компании клиента (naming.forbidden). */

declare(strict_types=1);

function namingSpecYaml(string $title = 'Платежи', string $naming = ''): string
{
    return <<<YAML
{$naming}
groups:
  D16_FIN: {name: Финансовый директор, description: Согласует платежи}
smart_processes:
  D16_PAY:
    title: {$title}
    stages:
      - {code: NEW, name: Новые}
      - {code: SUCCESS, name: Успех, semantics: success}
      - {code: FAIL, name: Провал, semantics: fail}
    fields:
      KIND:
        label: Исполнитель
        type: enumeration
        items:
          - {code: A, value: ТОО «Acme Company»}
          - {code: B, value: ТОО «Другое»}
crm_roles:
  D16_FIN: {name: Финансовый директор, members: [group:D16_FIN], permissions: {D16_PAY: {READ: all}}}
YAML;
}

test('Названия: метка «D16» в видимом названии — ошибка; коды D16_* не проверяются', function () {
    specFromYaml(namingSpecYaml());
    assertThrows(fn () => specFromYaml(namingSpecYaml('Платежи (D16)')),
        'smart_processes.D16_PAY.title: «Платежи (D16)» — в видимом названии метка вендора «D16»', 'метка');
    assertThrows(fn () => specFromYaml(str_replace('name: Новые', 'name: D16 Новые', namingSpecYaml())),
        'smart_processes.D16_PAY.stages[0].name', 'стадия');
    specFromYaml(namingSpecYaml('Платежи AD16X'));   // не отдельное слово
});

test('Названия: компания клиента из naming.forbidden — ошибка; naming.allow — точные исключения (данные, не вывеска)', function () {
    $naming = "naming:\n  forbidden: [Acme]\n";
    assertThrows(fn () => specFromYaml(namingSpecYaml('Платежи', $naming)),
        'smart_processes.D16_PAY.fields.KIND.items[0].value: «ТОО «Acme Company»» — в видимом названии компания «Acme»', 'значение списка');
    assertThrows(fn () => specFromYaml(namingSpecYaml('Платежи ACME', $naming . "  allow: [ТОО «Acme Company»]\n")),
        'smart_processes.D16_PAY.title: «Платежи ACME» — в видимом названии компания «Acme»', 'регистр не важен');
    specFromYaml(namingSpecYaml('Платежи', $naming . "  allow: [ТОО «Acme Company»]\n"));
    assertThrows(fn () => specFromYaml(namingSpecYaml('Платежи', "naming:\n  forbidden: Acme\n")),
        'naming.forbidden: ожидается список названий', 'формат');
});

test('Названия: роли, группы, заголовки роботов и шагов шаблона тоже проверяются', function () {
    $yaml = str_replace('name: Финансовый директор, members', 'name: Финансовый директор D16, members', namingSpecYaml());
    assertThrows(fn () => specFromYaml($yaml), 'crm_roles.D16_FIN.name', 'роль');
    $yaml = str_replace('description: Согласует платежи', 'description: Acme согласует', namingSpecYaml('Платежи', "naming:\n  forbidden: [Acme]\n  allow: [ТОО «Acme Company»]\n"));
    assertThrows(fn () => specFromYaml($yaml), 'groups.D16_FIN.description', 'группа');
    $robots = namingSpecYaml() . "\nbizproc:\n  robots:\n    D16_PAY:\n      NEW:\n        - change_stage: {title: Робот D16, TargetStatus: \"{{stage:SUCCESS}}\"}\n";
    assertThrows(fn () => specFromYaml(str_replace("    stages:\n", "    features: {automation: true}\n    stages:\n", $robots)),
        'bizproc.robots.D16_PAY.NEW[0].title', 'робот');
});
