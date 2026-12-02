---
title: "\\Bitrix\\Crm\\Entity\\EntityEditorConfig — настройка карточки CRM"
type: entity
module: crm
edition: box
status: verified
provenance: empirical
verified: "2026-12-01 / коробка в Docker: crm 26.2000.0, ui 26.794.0; флаги прочитаны из b_user_option после правки карточки в интерфейсе и записаны tools/portal"
tags: [crm, smart-process, карточка, entity-editor, класс]
sources: []
related: ["[[recipe-crm-card-editor-js-access]]", "[[recipe-crm-hide-card-block-js]]", "[[entity-crm-factory]]", "[[concept-smart-process-portal-as-code]]"]
aliases: []
updated: "2026-12-02"
---

# `\Bitrix\Crm\Entity\EntityEditorConfig`

**Что это:** серверная настройка карточки (редактора) элемента CRM: какие блоки, какие поля в них
и по порядку, как показывать поле. Общая (scope `C`) или личная (scope `P`) — на тип и воронку.

## Ключевые факты
| Поле | Значение |
|------|----------|
| Тип | класс модуля `crm` |
| Создание | `new EntityEditorConfig($entityTypeId, $userId, EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => $categoryId])` |
| Хранение | `b_user_option`, `CATEGORY = 'crm.entity.editor'`, `NAME = dynamic_<entityTypeId>_details_c<categoryId>_common` (общая: `COMMON = Y`, `USER_ID = 0`) |
| Запись | `check($data, $errors)` → `set($data)`; `forceCommonScopeForAll()` — сбросить личные у всех |
| Edition | box |

## Детали
Структура: колонка `default_column` → блоки `{type: section, name, title, elements}` → поля
`{name, optionFlags, options}`. `get()` отдаёт блоки без колонки; `set()` со списком блоков сам
оборачивает их в колонку. `sanitize()` сохраняет у поля только числовой `optionFlags` и массив `options`.

**`optionFlags`** — битовая маска `BX.UI.EntityEditorControlOptions` (`none: 0`, `showAlways: 1`):

| Значение | В интерфейсе | Поведение в режиме просмотра |
|---|---|---|
| `"1"` | «Показывать всегда» | поле видно, даже пустое |
| `"0"` или флага нет | — (по умолчанию) | пустое поле скрыто (`EntityEditorVisibilityPolicy`); в режиме правки видно |

`options` — настройки поля из интерфейса, например у «Суммы и валюты»
(`OPPORTUNITY_WITH_CURRENCY`): `isPayButtonVisible`, `isPaymentDocumentsVisible`.

## Пример
```php
$config = new \Bitrix\Crm\Entity\EntityEditorConfig($factory->getEntityTypeId(), $adminId,
    \Bitrix\Crm\Entity\EntityEditorConfigScope::COMMON, ['CATEGORY_ID' => $category->getId()]);
$sections = [['name' => 'treasurer', 'title' => 'Казначей', 'type' => 'section', 'elements' => [
    ['name' => 'UF_CRM_5_ACTUAL_PAY_DATE', 'optionFlags' => '1'],   // «показывать всегда»
]]];
$errors = [];
if ($config->check($sections, $errors)) {
    $config->forceCommonScopeForAll();   // иначе личная настройка сотрудника перекроет общую
    $config->set($sections);
}
```

## Подводные камни
- Карточка, записанная кодом без `optionFlags`, скрывает пустые поля в просмотре. Поля, которые
  заполняют позже (дата оплаты, платёжное поручение), пользователь «не находит». Пишите `"1"`, если
  поле не должно пропадать.
- `set()` переписывает настройку целиком: `options`, выставленные в интерфейсе, теряются, если их
  не перенести из текущей `get()`.
- Личная настройка (scope `P`) перекрывает общую. Без `forceCommonScopeForAll()` сотрудник со своей
  раскладкой новую общую карточку не увидит.
- В `tools/portal` флаг ведёт спецификация: по умолчанию `"1"` у всех полей блока, исключения —
  `hidden_when_empty` у блока.

## Связанное
- [[recipe-crm-card-editor-js-access]] — тот же редактор со стороны JS
- [[recipe-crm-hide-card-block-js]] — скрыть блок карточки на клиенте
- [[entity-crm-factory]] — тип и воронка, для которых строится настройка
- [[concept-smart-process-portal-as-code]] — карточка в спецификации смарт-процесса (`card`, `hidden_when_empty`)
