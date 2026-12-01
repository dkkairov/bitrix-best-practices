---
title: "Роботы и триггеры"
type: entity
module: bizproc
edition: both
status: verified
provenance: mixed
verified: "2026-06-19 / Bitrix24 cloud + box; автозапуск и запуск из кода — 2026-09-22 / курс 57 dev.1c-bitrix.ru (уроки 20686, 3122, 7399, 8445) и код стенда (коробка, bizproc 26.1075.0, crm 26.800.0); REST-методы сверены через MCP (apidocs.bitrix24.ru) 2026-09-23; сохранение роботов из PHP — стенд 2026-12-01 (коробка, bizproc 26.1800.0)"
tags: [роботы, триггеры, автоматизация, crm, автозапуск]
sources: ["[[source-course57-developer]]", "[[source-course57-templates-designer]]", "[[source-course57-actions-crm-disk]]"]
related: ["[[pattern-robots-vs-bizproc-decision]]", "[[pattern-rest-webhooks-and-events]]", "[[entity-bizproc-template-rest-methods]]", "[[antipattern-bizproc-hardcoded-portal-ids]]", "[[entity-bizproc-activity-description]]", "[[concept-bizproc-engine]]"]
aliases: ["robots-triggers"]
updated: "2026-12-01"
---

# Роботы и триггеры

**Что это:** no-code инструменты автоматизации CRM, привязанные к стадиям воронки.

## Ключевые факты
| Поле | Значение |
|------|----------|
| Робот | автоматическое действие при достижении стадии (задача, письмо, смена поля/ответственного) |
| Триггер | переводит сделку на стадию в ответ на событие (заявка с формы, звонок, письмо, входящее сообщение) |
| Где работают | лиды, сделки, смарт-процессы ([[entity-smart-process|Смарт-процесс (СПА)]]) |
| Edition | cloud и box |

## Как соотносятся
Триггер **запускает** движение по воронке, робот **выполняет** действие на стадии. Вместе образуют
стадийную автоматизацию.

**Свой робот в коробке** — то же действие бизнес-процесса, только с `TYPE` `robot_activity` в
`.description.php`; группу и порядок в списке роботов задаёт `ROBOT_SETTINGS`
([[entity-bizproc-activity-description|паспорт действия]], по «Книге разработчика», 2026-09-21).
Классы у роботов и действий БП общие, но поведение может различаться: часть действий настраивается
только в роботах (рекламные аудитории), а идентификатор, заданный в действии БП «Создать QR-код»,
триггер «Сканирование QR-кода» не видит — курс советует робот
([урок 12605](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=12605)).

## Автозапуск бизнес-процессов
- Шаблон БП запускается «при создании» и/или «при изменении» документа
  ([урок 3816](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=3816)).
- **Каждая правка пользователя или API запускает новый экземпляр**, даже если прежний не закончен: на
  стенде создание и две правки дали три параллельных согласования (2026-09-22). Ограничитель —
  лимит одновременных процессов на документ: в облаке 2, в коробке — настройка модуля; сверх лимита
  новый процесс не стартует ([[concept-bizproc-engine|лимиты модуля]]).
- **Изменения, которые делает сам процесс,** в смарт-процессах автозапуск БП не вызывают, пока не
  включена опция CRM `start_bp_within_bp`, а роботов не запускают вовсе (код ядра crm 26.800.0:
  операция из БП идёт с `runAutomation: false`). Для инфоблоков курс предупреждает об обратном:
  процесс «при изменении», который меняет свой документ, зациклится
  ([урок 3122](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=3122)) — там на стенде
  не проверяли.
- Своя бизнес-логика, которая меняет сущность CRM старым API, сама запускает автоматизацию:
  `\CCrmBizProcHelper::AutoStartWorkflows(...)` и `\Bitrix\Crm\Automation\Starter` с `runOnAdd()` /
  `runOnUpdate()` ([урок 20686](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=20686)).
  Операции `\Bitrix\Crm\Service\Operation` в CRM 26.x делают это сами (отключение —
  `disableAutomation()`, `disableBizProc()`).

## Подводные камни
- **Порядок роботов** на стадии важен — выполняются последовательно.
- **Зацикливание:** триггер двигает стадию → робот возвращает → снова триггер. Избегать.
- Условия запуска проверять явно, чтобы робот не срабатывал «вхолостую».
- Для сложных маршрутов/согласований — бизнес-процессы ([[pattern-robots-vs-bizproc-decision|Роботы vs бизнес-процессы]]).
- **В шаблонах «при изменении» — никаких ожиданий.** «Ожидание стадии сделки» и «Ожидание статуса
  лида» срока не имеют: при запуске на изменение копятся экземпляры, которые срабатывают разом;
  курс советует ставить их только в шаблоны «при создании»
  ([урок 7399](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=7399),
  [урок 8445](https://dev.1c-bitrix.ru/learning/course/?COURSE_ID=57&LESSON_ID=8445)).
- **Шаблоны роботов недоступны в REST:** их нельзя получить, изменить или удалить, а
  [`bizproc.workflow.template.add`](https://apidocs.bitrix24.ru/api-reference/bizproc/template/bizproc-workflow-template-add.html) привязывает шаблон к
  типу документа, но не к стадии. [`bizproc.robot.add`](https://apidocs.bitrix24.ru/api-reference/bizproc/bizproc-robot/bizproc-robot-add.html) лишь
  регистрирует робота приложения (нужны права администратора и контекст приложения). Через REST перенос роботов между порталами — вручную
  ([[entity-bizproc-template-rest-methods|REST-методы шаблонов БП]], сверено 2026-09-16).
- **В коробке роботов можно записать из PHP:** `new \Bitrix\Bizproc\Automation\Engine\Template($documentType, $stageId)`
  и `->save($robots, $userId)`, где робот — массив `Name`, `Type` (класс действия без `CBP`),
  `Activated`, `Properties`, `Delay` (`type`/`value`/`valueType`/`basis`). Стенд 2026-12-01 (коробка,
  bizproc 26.1800.0, crm 26.2000.0): робот «Сменить стадию» с задержкой «через 3 дня» сохранён на стадию
  смарт-процесса и прочитан обратно `getRobots()`; срабатывание по таймеру не проверялось. Шаблон роботов
  стадии — строка `b_bp_workflow_template` с `DOCUMENT_STATUS`.
- В роботах выбирают конкретных людей и поля — при переносе это
  [[antipattern-bizproc-hardcoded-portal-ids|зашитые ID портала]].

## Связанное
- [[pattern-robots-vs-bizproc-decision|Роботы vs бизнес-процессы]] — когда роботов недостаточно
- [[pattern-rest-webhooks-and-events|Вебхуки и события]] — внешняя реакция на те же события
- [[entity-bizproc-template-rest-methods|REST-методы шаблонов БП]] — что можно развернуть программно
- [[concept-bizproc-engine|Устройство движка БП]] — автозапуск и лимиты модуля

[← Глоссарий](_index-glossary.md)
