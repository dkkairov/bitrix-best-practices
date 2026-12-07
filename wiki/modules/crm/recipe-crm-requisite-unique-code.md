---
title: "Уникальный БИН/ИНН в реквизитах компаний"
type: recipe
module: crm
edition: box
status: verified
provenance: tested
verified: "2026-12-07 / коробка в Docker, crm 26.2000: форма реквизита из поля «Клиент» смарт-процесса под сотрудником (ошибка в форме, форма не закрылась; новый код — сохранился), EntityRequisite::add/update скриптом. Модуль d16.requisites 0.1.0"
tags: [crm, реквизиты, requisite, дубли, бин, инн, валидатор, orm]
sources: []
related: ["[[entity-crm-legacy-events]]", "[[pattern-events-over-core-modification]]", "[[recipe-crm-legacy-entity-crud]]"]
aliases: []
updated: "2026-12-07"
---

# Уникальный БИН/ИНН в реквизитах компаний

**Результат:** реквизит компании с кодом (БИН, ИИН, ИНН), который уже есть у другой компании, не сохраняется,
а пользователь видит ошибку в той же форме, где ввёл код.

Штатного запрета нет. Контроль дублей при создании компании (карточка, поле «Клиент») ищет только по названию,
телефону и e-mail; форма реквизита лишь подсказывает «1 совпадение „БИН“» и сохраняет.

## Ловушка: запрет только на записи
Создание компании из поля «Клиент» (`BaseComponent::createClient`) и из карточки компании (`crm.company.details`)
сначала создаёт компанию, потом пишет реквизиты через `EntityRequisite::saveFormData`, а ошибку записи реквизита
**отбрасывает** (в коде ядра — «error from requisites processing are not passed further»). Отказ в событии записи
даст молча созданную компанию без кода: пользователь думает, что ввёл БИН.

Запись реквизита (crm 26.x) идёт через `RequisiteWriteService` → `RequisiteTable::add/update`; собственных событий
«до записи» у `EntityRequisite` нет (только `OnAfterRequisiteAdd/Update/Delete`).

## Шаги
1. **Проверка в форме.** Форма реквизита — слайдер `/bitrix/components/bitrix/crm.requisite.details/slider.ajax.php`
   (и `ajax.php` рядом). По «Сохранить» для новой компании (`eid=0`) она валидирует через
   `EntityRequisite::checkBeforeAdd` → `RequisiteTable::checkFields` — это **валидаторы полей ORM**, событий нет.
   Ошибки валидатора форма показывает внизу и не закрывается. Добавить валидатор к полю на этих страницах —
   обработчик `main:OnBeforeProlog`:

   ```php
   $page = Application::getInstance()->getContext()->getRequest()->getRequestedPage();
   if (str_starts_with($page, '/bitrix/components/bitrix/crm.requisite.details/') && Loader::includeModule('crm')) {
       RequisiteTable::getEntity()->getField('RQ_BIN')->addValidator([Handler::class, 'validate']);
   }
   // validate($value, $primary, array $row, $field): true|string — в $row есть ENTITY_TYPE_ID, ENTITY_ID
   // (у новой компании ENTITY_ID = 0); при правке ($primary) владельца может не быть — прочитать по ID
   ```
2. **Запись любым путём** (REST, импорт, код) — события ORM с пространством имён, модуль `crm`:
   `\Bitrix\Crm\Requisite::OnBeforeAdd` и `::OnBeforeUpdate` (имя = `getNamespace() . getName() . '::' . тип`).
   Отказ — `ORM\EventResult` с `addError(new ORM\EntityError($text))`; `EntityRequisite::add` вернёт эту ошибку.
3. Поиск конфликта: `RequisiteTable::getList` с `=ENTITY_TYPE_ID` 4, `!=ENTITY_ID` своей компании и кодом;
   свою компанию исключать — второй реквизит с тем же кодом законен. Название чужой компании в тексте — только
   если пользователь её видит (`Container::getUserPermissions()->checkReadPermissions(4, $id)`), иначе номер.

## Проверка результата
- Сущность → «Клиент» → новая компания → Реквизиты → шаблон → код существующей компании → «Сохранить»: ошибка внизу
  формы, форма открыта. Новый код — форма закрылась, реквизит в блоке.
- Скриптом: `EntityRequisite::getSingleInstance()->add([... 'RQ_BIN' => <чужой>])` — `isSuccess()` false.

## Откат и проблемы
- Снять обработчики (удаление модуля). Данные не меняются.
- Битрикс перенесёт форму на другой адрес — шаг 1 перестанет срабатывать, шаг 2 останется: проверять после
  обновления CRM.
- Отменив ошибку в форме, пользователь может сохранить элемент с новой компанией без реквизита — это штатное
  поведение (компания без реквизитов допустима).
- Длину кода не проверять самим: лимит (БИН РК — 12) задаёт шаблон реквизитов страны.

## Источники и связанное
- Реализация: `d16-b24-modules/d16.requisites` (`Domain/Guard`, `Handler/Requisite`).
- `[[entity-crm-legacy-events]]`, `[[pattern-events-over-core-modification]]`
