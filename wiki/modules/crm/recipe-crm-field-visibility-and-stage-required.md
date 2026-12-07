---
title: "Видимость поля по группам и обязательность со стадии (смарт-процессы)"
type: recipe
module: crm
edition: box
status: verified
provenance: tested
verified: "2026-12-07 / коробка в Docker, crm 26.2000, лицензия «Бизнес»: CLI portal apply (required_from, visible_to), Operation от имени казначея — отказ «Поле … обязательно» без даты, с датой — переход; VisibilityManager::getNotAccessibleFields — скрыто от инициатора и казначея, видно финдиректору; отложенный робот смены стадии перевёл в «Успех» элемент без значения обязательного поля"
tags: [crm, смарт-процесс, пользовательские-поля, видимость, обязательность, стадии, лицензия]
sources: []
related: ["[[entity-crm-operation]]", "[[entity-crm-factory]]", "[[recipe-crm-permissions]]"]
aliases: ["скрыть поле от сотрудников", "обязательное начиная со стадии"]
updated: "2026-12-07"
---

# Видимость поля по группам и обязательность со стадии (смарт-процессы)

**Результат:** своё поле смарт-процесса видят только выбранные группы (карточка, список, канбан, фильтр), и/или
оно обязательно начиная с выбранной стадии — как настройки «Видимость поля» и «Обязательное начиная со стадии» в
интерфейсе, но кодом (CLI «портал как код»: `visible_to`, `required_from`).

## Лицензия — одна проверка на обе настройки
`RestrictionManager::getAttributeConfigRestriction()->hasPermission()`:
- `VisibilityManager::isEnabled()` — видимость;
- `FieldAttributeManager::isPhaseDependent()` — обязательность по стадиям; без права ядро проверяет только
  «обязательно всегда» (`extractNamesOfAlwaysRequiredFields`), стадийные атрибуты молча не действуют.

Перед выкладкой проверять на целевом портале: настройка без права записывается, но не работает.

## Видимость поля
```php
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Main\UserField\Access\Permission\PermissionDictionary;

VisibilityManager::saveEntityConfiguration(
    [['ID' => 'G15'], ['ID' => 'G16']],      // коды доступа; false — снять настройку (видят все)
    'UF_CRM_7_PAID_FLAG', $entityTypeId, PermissionDictionary::USER_FIELD_VIEW
);
```
- Хранение — `b_user_field_permission` (`UserFieldPermissionTable`): строка на код доступа, `VALUE = 1`.
  `getUserFieldsAccessCodes()` джойнит `b_user_access` (строки по пользователям) — для чтения настройки брать
  `getList` с `USER_FIELD.FIELD_NAME`, `ACCESS_CODE`.
- Применяется в `Service\Factory`, `Operation` (обязательные недоступные поля не требуются), списке
  (`crm.item.list`), канбане. **Администратор видит всё** (`isAdminByAccessCodes`).
- Робот/БП пишет скрытое поле как обычно: видимость — про показ человеку, не про запись.

## Обязательность со стадии
```php
use Bitrix\Crm\Attribute\{FieldAttributeManager, FieldAttributeType, FieldAttributePhaseGroupType};

$scope = FieldAttributeManager::getEntityScopeByCategory($categoryId);
FieldAttributeManager::saveEntityConfiguration(['typeId' => FieldAttributeType::REQUIRED, 'groups' => [[
    'phaseGroupTypeId' => FieldAttributePhaseGroupType::PIPELINE,
    'items' => [['startPhaseId' => 'DT1040_9:PAID', 'finishPhaseId' => 'DT1040_9:SUCCESS']],
]]], 'UF_CRM_7_ACTUAL_PAY_DATE', $entityTypeId, $scope);
FieldAttributeManager::invalidateRuntimeCache($entityTypeId, $scope);
```
- Для смарт-процессов проверка — `Operation::getStageDependantRequiredFields` →
  `FieldAttributeManager::processFieldsForStages`: стадия элемента входит, если её **сортировка** между сортировками
  `START_PHASE` и `FINISH_PHASE`. Стадии провала идут после успеха, поэтому диапазон «стадия → успех» их не захватывает;
  группа `JUNK` — отдельные диапазоны для стадий отказа.
- `checkPhaseCondition` (старый путь) для динамических типов возвращает `false` — не ориентироваться на него.
- Карточка и канбан при переходе на стадию с незаполненным обязательным полем показывают окно с полем.

## Проверено на стенде
- Переход без значения от имени пользователя (`getUpdateOperation($item, $context)`) — отказ «Поле "…" обязательно
  для заполнения»; со значением — переход, роботы стадии отработали.
- **Робот смены стадии обязательность не проверяет:** отложенный «через 3 дня — Успех» перевёл элемент без значения
  обязательного поля. Старые элементы без значения не застревают, но и не получают его — заполнять отдельно.
- Видимость: `VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId)` содержит поле у пользователя
  вне групп, не содержит у участника группы.
