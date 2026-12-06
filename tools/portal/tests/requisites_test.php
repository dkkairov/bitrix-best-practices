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
