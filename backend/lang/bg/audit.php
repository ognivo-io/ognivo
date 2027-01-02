<?php

declare(strict_types=1);

$actions = [
    'auth.login.success' => 'Успешен вход в системата',
    'auth.login.failed' => 'Неуспешен опит за вход',
    'auth.login.throttled' => 'Превишено ограничение за опити за вход',
    'auth.logout' => 'Изход от системата',
    'auth.register' => 'Регистрация на нов потребител',
    'auth.password.changed' => 'Сменена парола',
    'auth.email.changed' => 'Променен имейл адрес',
    'auth.tokens.revoked' => 'Анулирани API токени',
    'auth.two_factor.enabled' => 'Активирана двуфакторна защита',
    'auth.two_factor.disabled' => 'Деактивирана двуфакторна защита',
    'auth.two_factor.method.changed' => 'Променен метод за двуфакторна защита',
    'auth.two_factor.challenge.succeeded' => 'Успешно двуфакторно потвърждение',
    'auth.two_factor.challenge.failed' => 'Неуспешно двуфакторно потвърждение',
    'auth.two_factor.throttled' => 'Превишено ограничение за двуфакторни опити',
    'auth.two_factor.email_code.sent' => 'Изпратен код за двуфакторно потвърждение по имейл',
    'auth.two_factor.email_code.failed' => 'Неуспешно изпращане на код по имейл',
    'auth.two_factor.recovery_code.used' => 'Използван резервен код за двуфакторна защита',
    'auth.two_factor.recovery_codes.regenerated' => 'Прегенерирани резервни кодове',
    'auth.two_factor.admin_reset' => 'Нулирана двуфакторна защита от администратор',
    'auth.two_factor.artisan_reset' => 'Нулирана двуфакторна защита чрез CLI',
    'auth.two_factor.denied' => 'Отказано действие по двуфакторна защита',

    'user.created' => 'Създаден потребителски профил',
    'user.updated' => 'Редактиран потребителски профил',
    'user.role.changed' => 'Променена потребителска роля',
    'user.status.changed' => 'Променен потребителски статус',
    'user.deleted' => 'Изтрит потребителски профил',
    'user.quota.assigned' => 'Зададена индивидуална квота',
    'user.pseudonymised' => 'Псевдонимизирана самоличност на потребител',

    'vm.create.requested' => 'Заявено създаване на инстанция',
    'vm.state.changed' => 'Променено състояние на инстанция',
    'vm.action.requested' => 'Заявено действие върху инстанция',
    'vm.action.denied' => 'Отказано действие върху инстанция',
    'vm.delete.forced' => 'Принудително изтриване на инстанция',
    'vm.deletion.admin_confirmed' => 'Изтриването на инстанция е потвърдено от администратор',
    'vm.admin_suspended' => 'Инстанцията е административно спряна',
    'vm.admin_unsuspended' => 'Административното спиране на инстанцията е премахнато',
    'vm.snapshot.created' => 'Създадено моментно копие (snapshot)',
    'vm.snapshot.restored' => 'Възстановено моментно копие (snapshot)',
    'vm.snapshot.deleted' => 'Изтрито моментно копие (snapshot)',
    'vm.reinstall.requested' => 'Заявено преинсталиране на инстанция',
    'vm.metrics.viewed' => 'Прегледани метрики на чужда инстанция',

    'ip.allocated' => 'Заделен публичен IP адрес',
    'ip.released' => 'Освободен публичен IP адрес',
    'ip.reassigned' => 'Пренасочен IP адрес',
    'ip_pool.created' => 'Създаден IP пул',
    'ip_pool.updated' => 'Редактиран IP пул',
    'ip_pool.deleted' => 'Изтрит IP пул',
    'ip_pool.preflight.run' => 'Изпълнена мрежова диагностика (preflight)',

    'host.created' => 'Регистриран изчислителен възел (host)',
    'host.updated' => 'Редактиран изчислителен възел (host)',
    'host.deleted' => 'Премахнат изчислителен възел (host)',
    'host.retrusted' => 'Подновено доверие към възел (host)',
    'host.resources.synced' => 'Синхронизирани изчислителни ресурси на хост',
    'host.storage_pool.discovered' => 'Открит е нов пул за съхранение на хост',
    'host.storage_pool.updated' => 'Обновена политика на пул за съхранение',
    'host.storage_pool.default_changed' => 'Сменен пул за съхранение по подразбиране',

    'image.created' => 'Добавено OS изображение в каталога',
    'image.updated' => 'Обновено OS изображение',
    'image.deleted' => 'Премахнато OS изображение от каталога',
    'image.profile.saved' => 'Запазен профил за възможности на OS изображение',
    'image.profile.deleted' => 'Изтрит профил за възможности на OS изображение',

    'cert.generated' => 'Генериран клиентски сертификат',
    'cert.rotated' => 'Подменен клиентски сертификат',
    'cert.revoked' => 'Анулиран клиентски сертификат',
    'cert.downloaded' => 'Изтеглен клиентски сертификат',

    'settings.updated' => 'Обновени системни настройки',
    'quota.group.created' => 'Създадена квотна група',
    'quota.group.updated' => 'Редактирана квотна група',
    'quota.default.updated' => 'Обновена квота по подразбиране',

    'console.ticket.issued' => 'Издаден билет за уеб конзола',
    'terminal.session.opened' => 'Interactive terminal session opened',
    'terminal.session.closed' => 'Interactive terminal session closed',
    'impersonation.started' => 'Стартирано администраторско представяне (impersonation)',
    'impersonation.ended' => 'Прекратено администраторско представяне (impersonation)',
    'audit.exported' => 'Експортиран архив с одит лог',

    'vps.plan.created' => 'Създаден VPS план',
    'vps.plan.updated' => 'Обновен VPS план',
    'vps.plan.published' => 'Публикуван VPS план',
    'vps.plan.unpublished' => 'Скрит от каталога VPS план',
    'vps.plan.archived' => 'Архивиран VPS план',
    'vps.plan.unarchived' => 'Възстановен от архив VPS план',
    'vps.plan.version.created' => 'Създадена чернова на версия за VPS план',
    'vps.plan.version.published' => 'Публикувана версия на VPS план',
    'vps.plan.version.discarded' => 'Отхвърлена чернова на версия за VPS план',

    'vps.plan_change.requested' => 'Заявена промяна на VPS план',
    'vps.plan_change.denied' => 'Отказана промяна на VPS план',
    'vps.plan_change.completed' => 'Завършена промяна на VPS план',
    'vps.plan_change.failed' => 'Неуспешна промяна на VPS план',
    'vps.plan_change.cancelled' => 'Отменена промяна на VPS план',
    'vps.plan_change.resolved' => 'Ръчно разрешена промяна на VPS план',

    'ssh_key.created' => 'Добавен SSH публичен ключ',
    'ssh_key.deleted' => 'Изтрит SSH публичен ключ',

    'instance.access.provisioned' => 'Конфигуриран достъп до инстанция',
    'instance.access.failed' => 'Неуспешно конфигуриране на достъп до инстанция',
    'instance.access.sshd_installed' => 'Инсталиран OpenSSH сървър в инстанцията',
    'instance.access.password_reset' => 'Сменена парола на инстанция',
    'instance.access.ssh_keys_changed' => 'Обновени SSH ключове на инстанция',

    'service_token.created' => 'Създаден API сервизен токен',
    'service_token.updated' => 'Обновен API сервизен токен',
    'service_token.revoked' => 'Отнет API сервизен токен',
    'service_token.auth_failed' => 'Неуспешна автентикация с API сервизен токен',
    'service_token.ability_denied' => 'Отказано право на API сервизен токен',

    'webhook.created' => 'Създаден webhook endpoint',
    'webhook.updated' => 'Обновен webhook endpoint',
    'webhook.deleted' => 'Изтрит webhook endpoint',
    'webhook.secret_rotated' => 'Подменен секретен ключ на webhook',
    'webhook.test_dispatched' => 'Изпратена тестова webhook доставка',

    'drift.resolved' => 'Докладът за разминаване е ръчно отхвърлен',
    'drift.state_synced' => 'Състоянието на инстанцията е синхронизирано от хипервайзора',

    'setup.completed' => 'Началният помощник за настройка е завършен',
    'setup.dismissed' => 'Началният помощник за настройка е пропуснат',

    'storage.volume.created' => 'Създаден потребителски обем за съхранение',
    'storage.volume.attached' => 'Закачен потребителски обем към инстанция',
    'storage.volume.detached' => 'Откачен потребителски обем от инстанция',
    'storage.volume.resized' => 'Променен размер на потребителски обем',
    'storage.volume.deleted' => 'Изтрит потребителски обем за съхранение',
    'storage.volume.admin_confirmed_deletion' => 'Потвърдено изтриване на обем за съхранение от администратор',
];

$nested = [];
foreach ($actions as $key => $label) {
    data_set($nested, 'actions.'.$key, $label);
}

return array_merge($actions, $nested);
