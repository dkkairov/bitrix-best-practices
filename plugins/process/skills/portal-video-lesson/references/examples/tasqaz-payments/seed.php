<?php
// Сиды урока «Реестры платежей» — ТОЛЬКО dev-стенд. TAKE=N PW=… FILE=<pdf в контейнере>.
// Состав: 8 вымышленных сотрудников rN_*, 3 проекта, ~12 платежей во всех стадиях, 4 реестра.
// Главные платежи («ЖК «Северный»», ожидание включения) проходят настоящее согласование — с листом и комментариями.
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true); define('NOT_CHECK_PERMISSIONS', true);
require '/opt/www/bitrix/modules/main/include/prolog_before.php';
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Main\Type\Date;
\Bitrix\Main\Loader::includeModule('crm'); \Bitrix\Main\Loader::includeModule('bizproc');
global $USER_FIELD_MANAGER, $USER;
$take = (int) getenv('TAKE'); $pw = getenv('PW'); $pdf = getenv('FILE');
if ($take < 1 || !$pw || !is_file($pdf)) { exit("TAKE, PW, FILE обязательны\n"); }
$pfx = "r{$take}_";
$cast = [
    'fin' => ['Асель', 'Финдиректор', [12, 14]], 'gen' => ['Нурлан', 'Гендиректор', [12, 15]],
    'tre' => ['Сауле', 'Казначей', [12, 16]], 'pm' => ['Марат', 'Руководитель', [12]], 'acc' => ['Динара', 'Бухгалтер', [12]],
    'emp1' => ['Айдар', 'Сотрудник', [12]], 'emp2' => ['Ержан', 'Снабженец', [12]], 'emp3' => ['Мадина', 'Офис-менеджер', [12]],
];
// прошлые дубли — из списков
$rs = CUser::GetList('id', 'asc', ['ACTIVE' => 'Y']);
while ($u = $rs->Fetch()) {
    if (preg_match('/^[vr]\d*_/', $u['LOGIN']) && strpos($u['LOGIN'], $pfx) !== 0) { (new CUser)->Update($u['ID'], ['ACTIVE' => 'N']); }
}
$ids = [];
foreach ($cast as $role => [$n, $l, $g]) {
    $login = $pfx . $role; $ex = CUser::GetByLogin($login)->Fetch();
    if ($ex) { $ids[$role] = (int) $ex['ID']; continue; }
    $u = new CUser;
    $id = $u->Add(['LOGIN' => $login, 'NAME' => $n, 'LAST_NAME' => $l, 'EMAIL' => $login . '@example.com', 'PASSWORD' => $pw,
        'CONFIRM_PASSWORD' => $pw, 'ACTIVE' => 'Y', 'GROUP_ID' => $g, 'UF_DEPARTMENT' => [1], 'LID' => 's1']);
    if (!$id) { exit("fail $login: {$u->LAST_ERROR}\n"); }
    $ids[$role] = (int) $id;
}
foreach ($ids as $uid) { CUserOptions::SetOption('bizproc.user.processes', 'mobile_promotion_popup', ['shown_popup' => 'Y'], false, $uid); }

$c = Container::getInstance();
$fp = $c->getFactory(1042); $fpay = $c->getFactory(1040); $freg = $c->getFactory(1044);
$ctxOf = function (int $uid) { $x = new Context(); $x->setUserId($uid); return $x; };
// проекты: прошлые сиды с теми же названиями — переименовать в TEST
$projects = ['north' => 'ЖК «Северный»', 'orion' => 'Бизнес-центр «Орион»', 'east' => 'Склад «Восток»'];
$pid = [];
foreach ($projects as $k => $title) {
    foreach ($fp->getItems(['filter' => ['=TITLE' => $title]]) as $old) {
        $old->setTitle('TEST ' . $title . ' (дубль ' . $old->getId() . ')');
        $fp->getUpdateOperation($old)->disableCheckAccess()->disableAutomation()->disableBizProc()->launch();
    }
    $it = $fp->createItem(['TITLE' => $title, 'ASSIGNED_BY_ID' => $ids['fin']]);
    $it->set('UF_CRM_6_PM', $ids['pm']); $it->set('UF_CRM_6_ACCOUNTANT', $ids['acc']);
    $fp->getAddOperation($it)->disableCheckAccess()->launch();
    $pid[$k] = $it->getId();
}
$enum = []; $e = CUserFieldEnum::GetList([], ['USER_FIELD_NAME' => 'UF_CRM_5_PAYMENT_BASIS']);
while ($row = $e->Fetch()) { $enum[$row['XML_ID']] = (int) $row['ID']; }
$article = function (string $title) { global $DB; $r = $DB->Query("select ID from b_crm_dynamic_items_1046 where TITLE='" . $DB->ForSql($title) . "' limit 1")->Fetch(); return (int) ($r['ID'] ?? 0); };

/** Платёж в стадии (без роботов и БП); approved — флаги и роли «согласовано». */
$pay = function (array $d) use ($fpay, $ids, $pid, $enum, $article, $pdf) {
    global $USER_FIELD_MANAGER;
    $it = $fpay->createItem(['TITLE' => $d['title'], 'ASSIGNED_BY_ID' => $ids[$d['who']], 'OPPORTUNITY' => $d['sum'],
        'CURRENCY_ID' => $d['cur'] ?? 'KZT', 'IS_MANUAL_OPPORTUNITY' => 'Y', 'STAGE_ID' => 'DT1040_9:' . ($d['stage'] ?? 'NEW')]);
    $set = ['UF_CRM_5_PROJECT' => $pid[$d['project']], 'UF_CRM_5_PAYMENT_BASIS' => $enum[$d['basis'] ?? 'INVOICE'],
        'UF_CRM_5_COUNTERPARTY' => $d['cp'], 'UF_CRM_5_COUNTERPARTY_BIN' => $d['bin'], 'UF_CRM_5_CONTRACT_NO' => $d['contract'],
        'UF_CRM_5_CONTRACT_DATE' => new Date('01.11.2026', 'd.m.Y'), 'UF_CRM_5_DESIRED_PAY_DATE' => new Date($d['date'], 'd.m.Y'),
        'UF_CRM_5_DDS_ARTICLE' => $article($d['article'])];
    if (!empty($d['approved'])) {
        $set += ['UF_CRM_5_PM' => $ids['pm'], 'UF_CRM_5_ACCOUNTANT' => $ids['acc'], 'UF_CRM_5_FIN_DIRECTOR' => $ids['fin'],
            'UF_CRM_5_APPROVED_PM' => 1, 'UF_CRM_5_APPROVED_ACCOUNTANT' => 1, 'UF_CRM_5_APPROVED_FIN' => 1];
    }
    if (!empty($d['registry'])) { $set['UF_CRM_5_REGISTRY'] = $d['registry']; }
    if (!empty($d['paid'])) { $set['UF_CRM_5_ACTUAL_PAY_DATE'] = new Date($d['paid'], 'd.m.Y'); }
    foreach ($set as $k => $v) { $it->set($k, $v); }
    $r = $fpay->getAddOperation($it)->disableCheckAccess()->disableCheckFields()->disableAutomation()->disableBizProc()->launch();
    if (!$r->isSuccess()) { exit("pay {$d['title']}: " . implode(';', $r->getErrorMessages()) . "\n"); }
    $USER_FIELD_MANAGER->Update('CRM_5', $it->getId(), ['UF_CRM_5_INVOICE_FILE' => CFile::MakeFileArray($pdf)]);
    if (!empty($d['paid'])) { $USER_FIELD_MANAGER->Update('CRM_5', $it->getId(), ['UF_CRM_5_PAYMENT_ORDER' => CFile::MakeFileArray($pdf)]); }
    return $it->getId();
};
$reg = function (string $title, string $project, string $date, string $stage, float $sum, string $cur = 'KZT') use ($freg, $ids, $pid) {
    $it = $freg->createItem(['TITLE' => $title, 'ASSIGNED_BY_ID' => $ids['fin'], 'STAGE_ID' => 'DT1044_11:' . $stage,
        'OPPORTUNITY' => $sum, 'CURRENCY_ID' => $cur, 'IS_MANUAL_OPPORTUNITY' => 'Y']);
    $it->set('UF_CRM_7_PROJECT', $pid[$project]); $it->set('UF_CRM_7_PLANNED_PAY_DATE', new Date($date, 'd.m.Y'));
    $it->setObservers([$ids['pm']]);
    $r = $freg->getAddOperation($it)->disableCheckAccess()->disableAutomation()->disableBizProc()->launch();
    if (!$r->isSuccess()) { exit("reg $title: " . implode(';', $r->getErrorMessages()) . "\n"); }
    return $it->getId();
};

// реестры-фон
$rPaid = $reg('Бизнес-центр «Орион» — 5 декабря', 'orion', '05.12.2026', 'PAID', 8370000);
$rPay = $reg('Склад «Восток» — 12 декабря', 'east', '12.12.2026', 'ON_PAYMENT', 9800000);
$rConf = $reg('Склад «Восток» — 18 декабря', 'east', '18.12.2026', 'CONFIRMATION', 7200, 'EUR');
$rNew = $reg('Бизнес-центр «Орион» — 15 декабря', 'orion', '15.12.2026', 'NEW', 3000000);
$common = ['bin' => '123456789012', 'contract' => '7'];
$pay($common + ['title' => 'Электромонтаж — 1 этап', 'who' => 'emp2', 'sum' => 6500000, 'project' => 'orion', 'stage' => 'PAID', 'approved' => 1,
    'registry' => $rPaid, 'paid' => '04.12.2026', 'cp' => 'ТОО «Учебный электромонтаж»', 'date' => '05.12.2026', 'article' => 'Строительно-монтажные работы', 'basis' => 'ACT']);
$pay($common + ['title' => 'Кабель ВВГнг — 2 км', 'who' => 'emp2', 'sum' => 1870000, 'project' => 'orion', 'stage' => 'PAID', 'approved' => 1,
    'registry' => $rPaid, 'paid' => '04.12.2026', 'cp' => 'ТОО «Учебный кабель»', 'date' => '05.12.2026', 'article' => 'Основные сырье и материалы']);
$pay($common + ['title' => 'Металлоконструкции — аванс', 'who' => 'emp2', 'sum' => 9800000, 'project' => 'east', 'stage' => 'ON_PAYMENT', 'approved' => 1,
    'registry' => $rPay, 'cp' => 'ТОО «Учебный металлоторг»', 'date' => '12.12.2026', 'article' => 'Основные сырье и материалы', 'basis' => 'CONTRACT_ADVANCE']);
$pay($common + ['title' => 'Ворота секционные', 'who' => 'emp2', 'sum' => 7200, 'cur' => 'EUR', 'project' => 'east', 'stage' => 'CONFIRMATION', 'approved' => 1,
    'registry' => $rConf, 'cp' => 'ТОО «Учебные ворота»', 'date' => '18.12.2026', 'article' => 'Основные сырье и материалы']);
$pay($common + ['title' => 'Проектирование ОВ', 'who' => 'emp1', 'sum' => 3000000, 'project' => 'orion', 'stage' => 'AWAITING_REGISTRY', 'approved' => 1,
    'registry' => $rNew, 'cp' => 'ТОО «Учебное проектное бюро»', 'date' => '15.12.2026', 'article' => 'Выбытие денежных средств для проектирования']);
$pay($common + ['title' => 'Технадзор — декабрь', 'who' => 'emp1', 'sum' => 950000, 'project' => 'orion', 'stage' => 'AWAITING_REGISTRY', 'approved' => 1,
    'cp' => 'ТОО «Учебный технадзор»', 'date' => '20.12.2026', 'article' => 'Услуги технического надзора и мониторинга строительства']);
$pay($common + ['title' => 'Спецодежда — декабрь', 'who' => 'emp3', 'sum' => 380000, 'project' => 'north', 'stage' => 'NEW',
    'cp' => 'ТОО «Учебная спецодежда»', 'date' => '14.12.2026', 'article' => 'Прочие расходы по охране труда']);
$pay($common + ['title' => 'Вывоз грунта — декабрь', 'who' => 'emp1', 'sum' => 2100000, 'project' => 'north', 'stage' => 'APPROVAL',
    'cp' => 'ТОО «Учебный автопарк»', 'date' => '16.12.2026', 'article' => 'Вывоз строительного мусора']);
$pay($common + ['title' => 'Аренда бытовок', 'who' => 'emp3', 'sum' => 450000, 'project' => 'orion', 'stage' => 'REWORK',
    'cp' => 'ТОО «Учебная аренда»', 'date' => '11.12.2026', 'article' => 'Аренда оборудования и прочих ОС']);
$pay($common + ['title' => 'Охрана объекта — декабрь', 'who' => 'emp3', 'sum' => 600000, 'project' => 'east', 'stage' => 'NEW',
    'cp' => 'ТОО «Учебная охрана»', 'date' => '15.12.2026', 'article' => 'Прочие расходы по охране труда', 'basis' => 'CONTRACT_ADVANCE']);

// главные платежи урока — через настоящее согласование
$hero = [
    ['title' => 'Бетон М300 — 2 партия', 'who' => 'emp2', 'sum' => 4800000, 'cp' => 'ТОО «Учебный бетонный завод»', 'article' => 'Основные сырье и материалы',
        'comments' => ['pm' => 'Объём сверен с журналом бетонных работ', 'acc' => 'Счёт и договор в порядке', 'fin' => '']],
    ['title' => 'Аренда автокрана — ноябрь', 'who' => 'emp1', 'sum' => 1250000, 'cp' => 'ТОО «Учебная крановая служба»', 'article' => 'Аренда оборудования и прочих ОС',
        'comments' => ['pm' => 'Смены подтверждены прорабом', 'acc' => '', 'fin' => '']],
    ['title' => 'Арматура А500 — поставка 12', 'who' => 'emp2', 'sum' => 12400, 'cur' => 'USD', 'cp' => 'ТОО «Учебный металлоторг»', 'article' => 'Основные сырье и материалы',
        'comments' => ['pm' => '', 'acc' => 'Оплата по курсу на дату платежа', 'fin' => 'Согласовано, в декабрьский реестр']],
];
foreach ($hero as $h) {
    $id = $pay($common + $h + ['project' => 'north', 'stage' => 'NEW', 'date' => '10.12.2026']);
    $it = $fpay->getItem($id); $it->setStageId('DT1040_9:APPROVAL');
    $USER->Authorize($ids[$h['who']]);
    $fpay->getUpdateOperation($it, $ctxOf($ids[$h['who']]))->disableCheckAccess()->launch();   // робот запускает «Согласование платежа»
    foreach (['pm', 'acc', 'fin'] as $role) {
        $task = null;
        for ($try = 0; $try < 10 && !$task; $try++) {
            $q = CBPTaskService::GetList(['ID' => 'DESC'], ['USER_ID' => $ids[$role], 'USER_STATUS' => CBPTaskUserStatus::Waiting], false, false,
                ['ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'NAME', 'DESCRIPTION', 'PARAMETERS', 'DOCUMENT_NAME', 'STATUS']);
            while ($t = $q->Fetch()) { if (mb_strpos($t['NAME'], $h['title']) !== false) { $task = $t; break; } }
            if (!$task) { usleep(300000); }
        }
        if (!$task) { exit("нет задания {$role} по «{$h['title']}»\n"); }
        if (is_string($task['PARAMETERS'])) { $task['PARAMETERS'] = unserialize($task['PARAMETERS'], ['allowed_classes' => false]); }
        $USER->Authorize($ids[$role]); $err = [];
        CBPDocument::PostTaskForm($task, $ids[$role], ['approve' => 'Y', 'task_comment' => $h['comments'][$role]], $err, $cast[$role][0] . ' ' . $cast[$role][1]);
        if ($err) { exit("task {$role}: " . json_encode($err, JSON_UNESCAPED_UNICODE) . "\n"); }
    }
    echo "hero $id → " . $fpay->getItem($id)->getStageId() . "\n";
}
echo json_encode(['take' => $take, 'users' => $ids, 'projects' => $pid, 'registries' => [$rPaid, $rPay, $rConf, $rNew]], JSON_UNESCAPED_UNICODE), "\n";
