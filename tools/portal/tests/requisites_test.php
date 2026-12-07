<?php
/** Страна реквизитов CRM: штатные шаблоны страны, страна по умолчанию, чужие неиспользуемые шаблоны выключены. */

declare(strict_types=1);

function requisitesPortal(array $spec): array
{
    $portal = portalFromSpec($spec);
    $portal['requisites'] = [
        'country' => 'RU',
        'fixed' => ['KZ' => ['#KZ_LEGAL#', '#KZ_IP#'], 'RU' => ['#RU_ORG#']],
        'presets' => [
            ['xml_id' => '#RU_ORG#', 'name' => 'Организация', 'country' => 'RU', 'active' => true, 'used' => 0],
            ['xml_id' => '', 'name' => 'Свой', 'country' => 'RU', 'active' => true, 'used' => 2],
        ],
    ];
    return $portal;
}

test('Реквизиты: requisites.country — код страны из двух букв', function () {
    assertSame(['country' => 'KZ'], specFromYaml("requisites: {country: KZ}\n")['requisites']);
    assertSame(null, specFromYaml("version: 1\n")['requisites'], 'не задано — не ведётся');
    assertThrows(fn () => specFromYaml("requisites: {country: Kazakhstan}\n"), 'requisites.country: код страны', 'формат');
});

test('План: страна реквизитов — добавить штатные шаблоны, выключить чужие без реквизитов; после — изменений нет', function () {
    $spec = specFromYaml("requisites: {country: KZ}\n");
    $portal = requisitesPortal($spec);
    $diff = Diff::compute($spec, $portal);
    assertSame(['requisites.set::KZ'], opNames($diff['ops']));
    assertSame(['#KZ_LEGAL#', '#KZ_IP#'], $diff['ops'][0]['add']);
    assertSame(['Организация'], $diff['ops'][0]['deactivate']);
    assertSame('~ реквизиты CRM: страна KZ (было RU); + штатные шаблоны: 2; выключить: Организация', Diff::describe($diff['ops'][0]));
    assertTrue(str_contains(implode("\n", $diff['notes']), 'шаблон реквизитов «Свой» (RU): 2 реквизита — не выключаю'), implode("\n", $diff['notes']));

    $portal['requisites']['country'] = 'KZ';
    $portal['requisites']['presets'][0]['active'] = false;
    $portal['requisites']['presets'][] = ['xml_id' => '#KZ_LEGAL#', 'name' => 'Юр. лицо', 'country' => 'KZ', 'active' => true, 'used' => 0];
    $portal['requisites']['presets'][] = ['xml_id' => '#KZ_IP#', 'name' => 'ИП', 'country' => 'KZ', 'active' => true, 'used' => 0];
    assertSame([], Diff::compute($spec, $portal)['ops']);
});

test('Реквизиты: presets — поля штатного шаблона по порядку; ключ — хвост XML_ID', function () {
    $spec = specFromYaml("requisites: {country: KZ, presets: {LEGAL: [RQ_COMPANY_NAME, RQ_BIN]}}\n");
    assertSame(['country' => 'KZ', 'presets' => ['LEGAL' => ['RQ_COMPANY_NAME', 'RQ_BIN']]], $spec['requisites']);
    assertThrows(fn () => specFromYaml("requisites: {country: KZ, presets: {LEGAL: [BIN]}}\n"), 'requisites.presets.LEGAL', 'не поле реквизита');
    assertThrows(fn () => specFromYaml("requisites: {country: KZ, presets: {LEGAL: [RQ_BIN, RQ_BIN]}}\n"), 'requisites.presets.LEGAL', 'повтор');
    assertThrows(fn () => specFromYaml("requisites: {country: KZ, presets: {legal: [RQ_BIN]}}\n"), 'requisites.presets.legal', 'ключ заглавными');
});

test('План: поля шаблона реквизитов — сравниваются по порядку; нет шаблона — замечание', function () {
    $spec = specFromYaml("requisites: {country: KZ, presets: {LEGAL: [RQ_COMPANY_NAME, RQ_BIN], IP: [RQ_NAME, RQ_IIN]}}\n");
    $portal = requisitesPortal($spec);
    $portal['requisites']['country'] = 'KZ';
    $portal['requisites']['presets'] = [
        ['xml_id' => '#KZ_LEGAL#', 'name' => 'Юр. лицо', 'country' => 'KZ', 'active' => true, 'used' => 0,
            'fields' => ['RQ_COMPANY_FULL_NAME', 'RQ_COMPANY_NAME', 'RQ_BIN']],
        ['xml_id' => '#RU_LEGAL#', 'name' => 'Чужой', 'country' => 'RU', 'active' => false, 'used' => 0,
            'fields' => ['RQ_COMPANY_NAME', 'RQ_BIN']],
    ];
    $diff = Diff::compute($spec, $portal);
    $fields = array_values(array_filter($diff['ops'], fn ($op) => $op['op'] === 'requisites.fields'));
    assertSame(1, count($fields), 'только Юр. лицо KZ; шаблон другой страны с тем же хвостом не берётся');
    assertSame('#KZ_LEGAL#', $fields[0]['xml_id']);
    assertSame(['RQ_COMPANY_NAME', 'RQ_BIN'], $fields[0]['fields']);
    assertTrue(str_contains(Diff::describe($fields[0]), 'шаблон «Юр. лицо» — поля RQ_COMPANY_NAME, RQ_BIN (было 3'), Diff::describe($fields[0]));
    assertTrue(str_contains(implode("\n", $diff['notes']), 'шаблон реквизитов KZ IP: на портале нет'), implode("\n", $diff['notes']));

    $portal['requisites']['presets'][0]['fields'] = ['RQ_BIN', 'RQ_COMPANY_NAME'];
    assertSame(1, count(array_filter(Diff::compute($spec, $portal)['ops'], fn ($op) => $op['op'] === 'requisites.fields')), 'порядок важен');
    $portal['requisites']['presets'][0]['fields'] = ['RQ_COMPANY_NAME', 'RQ_BIN'];
    assertSame([], array_values(array_filter(Diff::compute($spec, $portal)['ops'], fn ($op) => $op['op'] === 'requisites.fields')));
});
