<?php
/**
 * Словарь модели портала: что спецификация называет словами, а портал — флагами и буквами.
 * Файл уходит и на сервер портала (склеивается со скриптами remote/), поэтому — без namespace и use,
 * совместим с PHP 8.2.
 */

declare(strict_types=1);

final class PortalModel
{
    /** Возможности смарт-процесса: ключ спецификации → столбец TypeTable. */
    public const FEATURES = [
        'stages' => 'IS_STAGES_ENABLED',
        'categories' => 'IS_CATEGORIES_ENABLED',
        'begin_close_dates' => 'IS_BEGIN_CLOSE_DATES_ENABLED',
        'client' => 'IS_CLIENT_ENABLED',
        'use_in_userfield' => 'IS_USE_IN_USERFIELD_ENABLED',
        'products' => 'IS_LINK_WITH_PRODUCTS_ENABLED',
        'crm_tracking' => 'IS_CRM_TRACKING_ENABLED',
        'mycompany' => 'IS_MYCOMPANY_ENABLED',
        'documents' => 'IS_DOCUMENTS_ENABLED',
        'source' => 'IS_SOURCE_ENABLED',
        'observers' => 'IS_OBSERVERS_ENABLED',
        'recurring' => 'IS_RECURRING_ENABLED',
        'recyclebin' => 'IS_RECYCLEBIN_ENABLED',
        'automation' => 'IS_AUTOMATION_ENABLED',
        'bizproc' => 'IS_BIZ_PROC_ENABLED',
        'open_permissions' => 'IS_SET_OPEN_PERMISSIONS',
        'payments' => 'IS_PAYMENTS_ENABLED',
        'counters' => 'IS_COUNTERS_ENABLED',
    ];

    /** Стадии, которые создаёт сам портал вместе с типом (crm, Scenario\DefaultStages). */
    public const DEFAULT_STAGES = ['NEW', 'PREPARATION', 'CLIENT', 'SUCCESS', 'FAIL'];

    /** Системные стадии: их нельзя удалить, в спецификации они обязательны. */
    public const SYSTEM_STAGES = ['NEW', 'SUCCESS', 'FAIL'];

    public const SEMANTICS = ['process', 'success', 'fail'];

    /**
     * Тип стадии → цвет (wiki: стадии-цвета). Цвет — смысл стадии, одинаковый во всех процессах; HEX руками не пишут.
     * success и fail — только у стадий с той же семантикой, остальные — у рабочих.
     */
    public const STAGE_KINDS = [
        'start' => '#FFE066',     // начальная: Новые, Черновик, Инициация
        'wait' => '#DFE3E8',      // ожидание: ждём документ, очередь, пауза
        'work' => '#47E4C2',      // работа исполнителя: подбор, подготовка, анализ
        'approval' => '#7FD3F7',  // согласование
        'confirm' => '#2F80ED',   // утверждение
        'action' => '#9B7BF7',    // действие после решения: на оплате, оформление, приём
        'rework' => '#FF5752',    // доработка, возврат — красный только здесь
        'done' => '#B5E36A',      // промежуточный успех перед финальным: Оплачено
        'success' => '#7BD500',   // финальная успешная
        'fail' => '#6E7681',      // отказ, провал, отмена — тупик, не сигнал к действию
    ];

    /** Типы пользовательских полей, которые CLI создаёт (USER_TYPE_ID). */
    public const FIELD_TYPES = ['string', 'integer', 'double', 'boolean', 'date', 'datetime', 'file',
        'employee', 'url', 'money', 'crm', 'enumeration'];

    /** Значение поля в спецификации, которое значит «удалить поле с портала» (поле без данных). */
    public const FIELD_DELETE = 'delete';

    /**
     * Режим поля «Клиент» в карточке (client_layout) → \Bitrix\Crm\Layout\ClientLayoutType: опция client_layout
     * общей настройки редактора (crm.entity.editor, <configId>_common_opts, пользователь 0).
     */
    public const CLIENT_LAYOUTS = ['company_contact', 'contact_company', 'company', 'contact'];
    public const CLIENT_LAYOUT_IDS = ['contact_company' => 1, 'company_contact' => 2, 'contact' => 3, 'company' => 4];
    public const CLIENT_LAYOUT_TITLES = ['company_contact' => 'компания и контакт', 'contact_company' => 'контакт и компания',
        'company' => 'только компания', 'contact' => 'только контакт'];

    /** Поле связи с родителем («Связи → Привязка к элементам CRM»): PARENT_ID_<КОД родителя>, на портале — PARENT_ID_<entityTypeId>. */
    public const PARENT_FIELD_PREFIX = 'PARENT_ID_';

    /** Уровни доступа роли CRM по возрастанию; на портале — константы BX_CRM_PERM_*. */
    public const LEVELS = ['none', 'self', 'department', 'subdepartments', 'open', 'all'];

    /**
     * Права с уровнем доступа (ATTR). HIDE_SUM — «Просмотр суммы на стадиях канбана»: вопреки имени, «all» (X) —
     * показывать итог стадии, «none» (пусто) — звёздочки (crm: Permissions\HideSum, Service\UserPermissions\Kanban).
     */
    public const ATTR_PERMS = ['READ', 'ADD', 'WRITE', 'DELETE', 'EXPORT', 'IMPORT', 'AUTOMATION', 'HIDE_SUM'];

    /** Права, у которых не все уровни: HIDE_SUM — да/нет (crm: PermissionAttrPresets::hideSum, варианты «» и X). */
    public const PERM_LEVELS = ['HIDE_SUM' => ['none', 'all']];

    /** Право «переход на стадию»: значение — слово или список стадий (SETTINGS). */
    public const TRANSITION = 'TRANSITION';
    public const TRANSITION_WORDS = ['any' => 'ANY', 'blocked' => 'BLOCKED', 'inherit' => 'INHERIT'];

    /** Код смарт-процесса, группы, роли, стадии: латиница в верхнем регистре. */
    public const CODE_PATTERN = '/^[A-Z][A-Z0-9_]{0,49}$/';

    /** Код поля: суффикс UF_CRM_<ID типа>_; у полей, заведённых мастером, — цифры. */
    /** Символьный код группы портала в участниках роли: свои D16_* и штатные вроде EMPLOYEES_s1 («Сотрудники»). */
    public const GROUP_REF_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,49}$/';

    public const FIELD_CODE_PATTERN = '/^[A-Z0-9][A-Z0-9_]{0,29}$/';

    /**
     * Код цифрового рабочего места — адрес раздела /page/<код>/ (intranet: CustomSection\Manager::VALID_CODE_REGEX).
     * Ядро пересоздаёт код из названия при переименовании — apply возвращает код из спецификации.
     */
    public const SECTION_CODE_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,49}$/';

    /** Группа ролей CRM для типов цифрового рабочего места (crm: Security\Role\GroupCodeGenerator). */
    public const SECTION_ROLE_GROUP_PREFIX = 'AUTOMATED_SOLUTION_';

    /**
     * Где живут права каждого типа: код рабочего места или null (CRM). Места типов спецификации задаёт её
     * раздел sections; без него, как и для типов не из спецификации, — как на портале.
     *
     * @return array<string, ?string> код типа → код рабочего места
     */
    public static function placement(array $desired, array $live): array
    {
        $out = [];
        foreach ($live['smart_processes'] ?? [] as $code => $type) {
            $out[$code] = $type['section'] ?? null;
        }
        if (($desired['sections'] ?? null) !== null) {
            foreach (array_keys($desired['smart_processes'] ?? []) as $code) {
                $out[$code] = null;
            }
            foreach ($desired['sections'] as $section => $info) {
                foreach ($info['types'] as $type) {
                    $out[$type] = $section;
                }
            }
        }
        return $out;
    }

    public static function ufName(int $typeId, string $code): string
    {
        return 'UF_CRM_' . $typeId . '_' . $code;
    }

    /**
     * Формат суммы валюты для хранения (CCurrencyLang): классификатор (CurrencyClassifier) отдаёт шаблон
     * с «#VALUE#», а хранимый формат ждёт «#» — иначе в суммах «1 000VALUE1 000 тенге».
     */
    public static function currencyFormat(string $format): string
    {
        return str_replace('#VALUE#', '#', $format);
    }
}
