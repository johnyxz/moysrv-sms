<?php
/**
 * MOYSRV SMS read-only diagnostics dashboard.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
\\defined('_JEXEC') or die;

use Joomla\\CMS\\HTML\\HTMLHelper;

HTMLHelper::_('behavior.core');

$report = $this->report;
$state = static function (bool $ok): string {
    return $ok ? 'Состояние: OK' : 'Состояние: проблема';
};
?>
<div class="com-moysrv-sms">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <h1>MOYSRV SMS</h1>
            <p class="text-muted mb-0">Панель состояния и диагностики. На этом этапе все проверки только для чтения.</p>
        </div>
        <span class="badge bg-info text-dark">Диагностика</span>
    </div>

    <div class="row g-3">
        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header"><strong>Среда Joomla / PHP</strong></div>
                <div class="card-body">
                    <p><strong><?= $state((bool) $report['database']['ok']); ?></strong></p>
                    <p><?= htmlspecialchars($report['database']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <hr>
                    <p><strong><?= $state((bool) $report['php']['ok']); ?></strong></p>
                    <p>Версия: <?= htmlspecialchars($report['php']['version'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <ul>
                        <li>OpenSSL: <?= $report['php']['openssl'] ? 'доступен' : 'отсутствует'; ?></li>
                        <li>proc_open: <?= $report['php']['proc_open'] ? 'доступен' : 'отключён'; ?></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header"><strong>Huawei HiLink transport</strong></div>
                <div class="card-body">
                    <p><strong><?= $state((bool) $report['helper']['ok']); ?></strong></p>
                    <p><?= htmlspecialchars($report['helper']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <code><?= htmlspecialchars($report['helper']['path'], ENT_QUOTES, 'UTF-8'); ?></code>
                    <p class="text-muted mt-3 mb-0">Проверяется только наличие и право исполнения helper. Тестовое SMS не отправляется; доступность модема и доставку сообщения эта проверка не подтверждает.</p>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header"><strong>База данных MOYSRV SMS</strong></div>
                <div class="card-body">
                    <ul class="list-unstyled mb-0">
                        <?php foreach (['phones' => 'Телефоны', 'challenges' => 'OTP challenges', 'rate_limits' => 'Ограничения', 'audit' => 'Журнал'] as $key => $label) : ?>
                            <li class="d-flex justify-content-between border-bottom py-2">
                                <span><?= $label; ?></span>
                                <span>
                                    <?php if ($report['tables'][$key]['exists']) : ?>
                                        <span class="badge bg-success">таблица есть</span>
                                        <strong class="ms-2"><?= $report['tables'][$key]['count'] === null ? '—' : (int) $report['tables'][$key]['count']; ?></strong>
                                    <?php else : ?>
                                        <span class="badge bg-danger">нет таблицы</span>
                                    <?php endif; ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header"><strong>Криптографический секрет</strong></div>
                <div class="card-body">
                    <p><strong><?= $state((bool) $report['crypto']['ok']); ?></strong></p>
                    <p><?= htmlspecialchars($report['crypto']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php if (!empty($report['crypto']['ok'])) : ?>
                        <p>Формат: v<?= (int) $report['crypto']['version']; ?></p>
                        <p>Создан: <?= htmlspecialchars($report['crypto']['created_at'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                    <p class="text-muted mb-0">Само значение ключа никогда не выводится в панели.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="alert alert-secondary mt-3 mb-0" role="note">
        Пока это диагностическая панель: отправка SMS, изменение телефонов, блокировок и параметров входа здесь не выполняются.
    </div>
</div>
