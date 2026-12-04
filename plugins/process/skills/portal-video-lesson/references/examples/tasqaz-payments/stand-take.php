<?php
// Учебный «дубль» для записи видео — ТОЛЬКО dev-стенд (контейнер dev_php).
// TAKE=N: пользователи vN_* и проект «Учебный объект»; пользователи прошлых дублей деактивируются,
// их проект переименовывается в «TEST Учебный объект (дубль …)» — в кадре его скрывает скрипт записи.
// Запуск: docker exec -e TAKE=2 -e PW=… dev_php php /opt/www/upload/q_tmp.php
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true); define('NOT_CHECK_PERMISSIONS', true);
require '/opt/www/bitrix/modules/main/include/prolog_before.php';
\Bitrix\Main\Loader::includeModule('crm');
$take = (int) getenv('TAKE'); $pw = getenv('PW');
if ($take < 1 || !$pw) { exit("TAKE и PW обязательны\n"); }
$pfx = "v{$take}_";
$cast = [
    'initiator' => ['Айдар', 'Сотрудник', [12]],
    'pm' => ['Марат', 'Руководитель', [12]],
    'acc' => ['Динара', 'Бухгалтер', [12]],
    'fin' => ['Асель', 'Финдиректор', [12, 14]],
];
// прошлые дубли — из списков
$rs = CUser::GetList('id', 'asc', ['LOGIN' => 'v%', 'ACTIVE' => 'Y']);
while ($u = $rs->Fetch()) {
    if (preg_match('/^v\d*_/', $u['LOGIN']) && strpos($u['LOGIN'], $pfx) !== 0) {
        (new CUser)->Update($u['ID'], ['ACTIVE' => 'N']); echo "deactivated {$u['LOGIN']}\n";
    }
}
$f = \Bitrix\Crm\Service\Container::getInstance()->getFactory(1042);
foreach ($f->getItems(['filter' => ['=TITLE' => 'Учебный объект']]) as $old) {
    $old->setTitle('TEST Учебный объект (дубль ' . $old->getId() . ')');
    $f->getUpdateOperation($old)->disableCheckAccess()->disableAutomation()->disableBizProc()->launch();
    echo "renamed project {$old->getId()}\n";
}
$ids = [];
foreach ($cast as $role => [$n, $l, $g]) {
    $login = $pfx . $role;
    $ex = CUser::GetByLogin($login)->Fetch();
    if ($ex) { $ids[$role] = $ex['ID']; continue; }
    $u = new CUser;
    $id = $u->Add(['LOGIN' => $login, 'NAME' => $n, 'LAST_NAME' => $l, 'EMAIL' => $login . '@example.com',
        'PASSWORD' => $pw, 'CONFIRM_PASSWORD' => $pw, 'ACTIVE' => 'Y', 'GROUP_ID' => $g, 'UF_DEPARTMENT' => [1], 'LID' => 's1']);
    if (!$id) { exit("fail $login: {$u->LAST_ERROR}\n"); }
    $ids[$role] = $id;
}
// реклама мобильного приложения после первого задания — не для этого видео (опция та же, что ставит сам портал)
foreach ($ids as $uid) { CUserOptions::SetOption('bizproc.user.processes', 'mobile_promotion_popup', ['shown_popup' => 'Y'], false, (int) $uid); }
$it = $f->createItem(['TITLE' => 'Учебный объект', 'ASSIGNED_BY_ID' => $ids['fin']]);
$it->set('UF_CRM_6_PM', $ids['pm']); $it->set('UF_CRM_6_ACCOUNTANT', $ids['acc']);
$r = $f->getAddOperation($it)->disableCheckAccess()->launch();
if (!$r->isSuccess()) { exit(implode(';', $r->getErrorMessages()) . "\n"); }
echo json_encode(['take' => $take, 'users' => $ids, 'project' => $it->getId()]), "\n";
