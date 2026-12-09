<?php
/** Режим поля «Клиент» в карточке (компания, контакт или оба): client_layout у смарт-процесса с features.client. */

declare(strict_types=1);

function clientLayoutSpecYaml(string $layout, string $client = 'true'): string
{
    return <<<YAML
smart_processes:
  P_PAY:
    title: Платежи
    features: {stages: false, client: {$client}}
    client_layout: {$layout}
YAML;
}

test('Клиент: client_layout — одно из четырёх значений, только при features.client', function () {
    $spec = specFromYaml(clientLayoutSpecYaml('company_contact'));
    assertSame('company_contact', $spec['smart_processes']['P_PAY']['client_layout']);
    assertThrows(fn () => specFromYaml(clientLayoutSpecYaml('both')), 'client_layout: ожидается company_contact, contact_company, company, contact', 'значение');
    assertThrows(fn () => specFromYaml(clientLayoutSpecYaml('company', 'false')), 'client_layout: поле «Клиент» выключено (features.client)', 'без клиента');
});

test('План: режим «Клиента» отличается — client_layout.set; совпал или не задан — изменений нет', function () {
    $spec = specFromYaml(clientLayoutSpecYaml('company_contact'));
    $portal = portalFromSpec($spec);
    assertSame([], Diff::compute($spec, $portal)['ops']);
    $portal['smart_processes']['P_PAY']['client_layout'] = 'company';
    $ops = Diff::compute($spec, $portal)['ops'];
    assertSame(['client_layout.set:P_PAY:'], opNames($ops));
    assertSame('company_contact', $ops[0]['layout']);
    assertSame('~ P_PAY: поле «Клиент» в карточке — компания и контакт (было: только компания)', Diff::describe($ops[0]));
    unset($spec['smart_processes']['P_PAY']['client_layout']);
    $spec['smart_processes']['P_PAY']['client_layout'] = null;
    assertSame([], Diff::compute($spec, $portal)['ops'], 'не задан в спецификации — не ведётся');
});
