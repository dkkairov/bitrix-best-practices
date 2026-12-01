# portal.php — портал как код

Спецификация компании (смарт-процессы, стадии, поля, карточка, группы, роли CRM, валюты, опции
модулей `d16.*`) — в её репозитории, **по символьным кодам, без ID портала**. CLI сравнивает её с живым
порталом (коробка Битрикс24), показывает план и применяет его после явного «да» человека. Решения —
`d16-b24-modules/docs/decisions/0002-portal-as-code-cli-over-ssh.md` и `0004-payments-and-registry-domain.md`.

**Требования:** PHP ≥ 8.1 с `json`, `mbstring`; для YAML — расширение `yaml` (без него — JSON). На
сервере портала — PHP 8.2+ (что стоит у портала); ничего ставить не нужно: скрипт уходит в `php` через stdin.

## Команды

```bash
php tools/portal/portal.php check <spec>                     # проверить спецификацию, без портала
php tools/portal/portal.php plan  <spec> --transport=docker  # расхождения; ничего не меняет
php tools/portal/portal.php apply <spec> --transport=docker --confirm=<отпечаток>
php tools/portal/portal.php pull  [<spec>] --transport=docker [-o <файл>]
```

| Команда | Что делает |
|---|---|
| `check` | читает и проверяет спецификацию; все ошибки сразу, с путём (`smart_processes.X.stages[2].code: …`) |
| `plan` | читает портал, печатает операции, замечания и ошибки; в конце — отпечаток плана. `--json` — для машины |
| `apply` | заново строит план; без `--confirm` или при другом отпечатке **ничего не меняет**. Совпал — выполняет, затем снова читает портал: «изменений нет» или что осталось |
| `pull` | живое состояние → документ спецификации. Со спецификацией — только её коды; без — всё, у чего есть код |

**Порядок работы агента:** `check` → `plan` → показать план человеку → его «да» → `apply --confirm=<отпечаток
из этого плана>`. Отпечаток — хеш операций: если портал или спецификация изменились после показа, apply
откажет и покажет новый план. Второй `apply` того же — «изменений нет».

Коды выхода: `0` — успех, `1` — ошибки (спецификации, плана, портала), `2` — неверный вызов или нет `--confirm`.

## Куда подключается

Транспорт задаётся **явно** — `--transport` или `PORTAL_TRANSPORT` в `.env`: в `.env` компании лежит доступ
к проду, и молча уйти туда нельзя. `.env` ищется рядом со спецификацией и уровнем выше (корень
репозитория компании) или задаётся `--env=<файл>`. Ключи командной строки важнее `.env`.

| Транспорт | Как запускается PHP | Настройки |
|---|---|---|
| `docker` | `docker compose exec -T --user=bitrix php php` в папке стенда | `DOCKER_DIR` (`C:/docker/b24-test`), `DOCKER_SERVICE` (`php`), `DOCKER_USER` (`bitrix`), `DOCKER_PORTAL_ROOT` (`/opt/www`); ключи `--docker-dir`, `--root` |
| `ssh` | `ssh -p <порт> -o BatchMode=yes <user>@<host> php` | `SSH_HOST`, `SSH_USER`, `SSH_PORT` (22), `PORTAL_ROOT`, `SSH_SUDO_USER` (вход другим пользователем → `sudo -n -u bitrix php`); ключи `--ssh-host`, `--ssh-user`, `--ssh-port`, `--root`, `--sudo-user` |

**Не от root.** От root ядро создаёт файлы кэша, которые веб-сервер потом не сбросит
([antipattern-cli-php-as-root](../../wiki/development/server-admin/antipattern-cli-php-as-root.md)).
`SSH_USER=root` без `SSH_SUDO_USER` и `SSH_SUDO_USER=root` CLI отклоняет; на сервере скрипт ещё раз
проверяет `posix_geteuid()`. Вход по ключу (`BatchMode` — без запроса пароля).

## Спецификация

YAML или JSON. Пример — [tests/fixtures/sample.yaml](tests/fixtures/sample.yaml) (синтетика), боевой —
`bitrix-tasqaz/spec/portal.yaml`.

```yaml
version: 1
currencies:                       # штатный модуль currency
  base: KZT                       # базовая (и учётная валюта CRM)
  list: [KZT, USD, EUR]           # недостающие создаются из классификатора модуля, курс 1:1
groups:                           # группы пользователей по символьному коду (STRING_ID)
  D16_TREASURER: {name: Казначей, description: Оплата реестров}
smart_processes:                  # по символьному коду типа (CODE)
  D16_PAYMENTS:
    title: Платежи
    features: {bizproc: true, automation: true, products: true}   # флаги IS_*; сравниваются только названные
    stages:                       # воронка по умолчанию, целиком и по порядку
      - {code: NEW, name: Новые}
      - {code: PAID, name: Оплачено, color: "#00AA00"}
      - {code: SUCCESS, name: Успех, semantics: success}
      - {code: FAIL, name: Провал, semantics: fail}
    fields:                       # код → UF_CRM_<ID типа>_<код>
      PROJECT: {label: Проект, type: crm, required: true, link: [D16_PROJECTS]}
      INVOICE: {label: Счёт, type: file, required: true}
    card:                         # общая карточка (scope C): блоки и поля по порядку
      - {block: initiator, title: Инициатор, fields: [TITLE, PROJECT, OPPORTUNITY_WITH_CURRENCY, INVOICE]}
crm_roles:                        # роли CRM по символьному коду (CODE)
  D16_TREASURER:
    name: Казначей (D16)
    members: [group:D16_TREASURER]
    permissions:
      D16_PAYMENTS:
        READ: all
        WRITE: {default: none, stages: {PAID: all}}
        TRANSITION: {default: blocked, stages: {ON_PAYMENT: [PAID]}}
modules:                          # только d16.*; значения хранятся строками (true → Y, список → JSON)
  d16.registry: {enabled: true}
```

**Стадии.** Список — вся воронка по умолчанию: лишняя пустая стадия удаляется, лишняя с элементами — ошибка
плана. Системные `NEW` (первая), `SUCCESS` (единственная успешная), `FAIL` обязательны — их можно только
переименовать. Порядок: рабочие → `SUCCESS` → провальные. Код стадии на портале — `DT<тип>_<воронка>:<код>`.
Новому типу портал сам создаёт `NEW, PREPARATION, CLIENT, SUCCESS, FAIL` — план это учитывает.
Цвет сравнивается, только если задан. Воронки (`features.categories`) пока не поддерживаются.

**Поля.** Типы: `string, integer, double, boolean, date, datetime, file, employee, url, money, crm`
(`crm` — с `link`: коды смарт-процессов или `CONTACT, COMPANY, DEAL, LEAD`). Меняются подпись, обязательность,
`link` и ключи `settings`, названные в спецификации. Тип и множественность существующего поля **не меняются**
(ошибка плана: заведите новое поле). Поля портала не из спецификации не удаляются — замечание.

**Карточка.** Поле — свой код из `fields` или штатное имя редактора (`TITLE`, `ASSIGNED_BY_ID`,
`OPPORTUNITY_WITH_CURRENCY`…). Задана — переписывается целиком, личные настройки карточки у сотрудников
сбрасываются (иначе они перекрыли бы общую). Не задана — не трогается.

**Роли CRM.** Роль — целиком: участники и права ровно как в спецификации (права вне `READ…TRANSITION`,
например скрытие суммы, сохраняются). Уровни: `none, self, department, subdepartments, open, all`.
Права: `READ, ADD, WRITE, DELETE, EXPORT, IMPORT, AUTOMATION` — уровнем; `TRANSITION` (переход на стадию) —
`any`, `blocked`, `inherit` или список стадий. Короткая форма `READ: all` = `{default: all}`;
`stages` — переопределение на стадии (для `TRANSITION` — из какой стадии куда можно). Незаданное право —
`none`; **незаданный `TRANSITION` портал трактует по-своему — задавайте явно**. Сущность прав — код
смарт-процесса (воронка по умолчанию) или `LEAD, DEAL, CONTACT, COMPANY, QUOTE, SMART_INVOICE, CONFIG`.
Участники — только группы по коду (`group:<STRING_ID>`).

**YAML и булевы.** YAML 1.1 читает `ON, OFF, YES, NO, Y, N` как булевы: такой код в ключе берите в кавычки
(`"ON": …`) — иначе `check` сообщит об ошибке.

## Чего CLI не делает

- Не удаляет смарт-процессы, поля, группы, роли, валюты, которых нет в спецификации (только замечание).
- Не ведёт состав групп — его заводит человек; пустая группа — замечание («шаг БП остановится»).
- Не ведёт курсы валют (решение 0004: суммы без пересчёта) и `SETTINGS` полей в `pull`.
- Не ставит модули: `d16.*` из спецификации должен быть установлен, иначе — ошибка плана.
- Шаблоны БП и роботы — следующий шаг (Phase 1 плана MVP, после проверок стенда).

## Устройство

```
portal.php            команды и вывод
src/Model.php         словарь: возможности типа, уровни прав, системные стадии (уходит и на сервер)
src/Spec.php          чтение, проверка, канонический вид; обратно — документ для pull
src/Diff.php          спецификация ↔ портал → операции, ошибки, замечания; отпечаток; текст плана
src/Transport.php     docker / ssh, сборка потока PHP, разбор ответа, .env
remote/_bootstrap.php на сервере: проверка пользователя, ядро (prolog_before), помощники
remote/state.php      на сервере: живое состояние в каноническом виде — только чтение
remote/apply.php      на сервере: операции по порядку, ID — по кодам в момент выполнения
tests/                тесты без портала
```

Спецификация и живое состояние приводятся к **одному каноническому виду** — сравнение двух массивов одной
формы; поэтому `Diff` проверяется тестами без портала, а `pull` → `check` → `plan` по снимку даёт «изменений нет».
Операции адресуют всё кодами: тип, созданный первой операцией, виден следующим; повтор операции безопасен
(создать существующее — обновить, удалить отсутствующее — пропустить). На первой ошибке apply останавливается.

## Тесты

```bash
php tools/portal/tests/run.php                 # всё
php tools/portal/tests/run.php --filter=План   # часть
```

Тесты не ходят в Битрикс24: они проверяют спецификацию, план, транспорт и синтаксис скриптов для сервера
(`php -l` собранного потока — версией PHP, которой запущены тесты; прогоняйте и PHP 8.2, как у портала).

## Проверено и что проверить на стенде

Сверено с исходниками ядра стенда (crm 26.100.200, 2026-12-01): `TypeTable` и флаги `IS_*`,
стадии по умолчанию (`Scenario\DefaultStages`), `StatusTable` и цвета, `EntityEditorConfig`
(`check`, `set`, `forceCommonScopeForAll`), роли (`RoleTable.CODE`, `CCrmRole::Update` с `PERMISSIONS` —
права роли заменяются целиком, `RoleRelationTable::updateForRole`), `Transition` (`ANY`, `BLOCKED`,
`INHERIT`), `CurrencyClassifier`, `CCrmCurrency::SetBaseCurrencyID`.

**На портале ещё не запускался** — стенд был занят. Проверить первым прогоном: `plan` на пустом стенде —
«создать всё»; `apply`; второй `apply` — «изменений нет»; в Chrome — карточки, стадии, роли. Отдельно:
поле стадий в правах (`STAGE_ID`), формат `SETTINGS` у `TRANSITION` на стадии, видна ли «Сумма и валюта»
без `features.products`, что даёт роль без `TRANSITION`.

## Безопасность и конфиденциальность

- Доступы — только в `.env` компании (в git не попадает). Снимки `pull` содержат данные клиента: в этот
  репозиторий не коммитим (пишите в репозиторий компании или в `work/`).
- Вход на сервер передаётся в base64 внутри потока PHP; ответ — JSON между маркерами, шум ядра вокруг
  не мешает разбору.
